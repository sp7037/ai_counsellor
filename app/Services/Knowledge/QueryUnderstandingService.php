<?php

namespace App\Services\Knowledge;

/**
 * Interprets a visitor knowledge question into structured intents, entities, and clarification needs.
 * Does not mutate the stored visitor message body.
 */
class QueryUnderstandingService
{
    /** @var list<string> */
    private const HINGLISH_FUNCTION_WORDS = [
        'mujhe', 'muje', 'kya', 'kitna', 'kitni', 'krna', 'karna', 'hai', 'h',
        'ye', 'yeh', 'mai', 'mein', 'me', 'ka', 'ki', 'ke', 'batao', 'chahiye', 'lena',
        'nahi', 'nhi', 'ho', 'tha', 'thi', 'the', 'aur', 'toh', 'to', 'bhi', 'se',
        'ko', 'par', 'pe', 'haan', 'han', 'ji', 'pls', 'plz',
    ];

    /** @var list<string> */
    private const REMOVABLE_HINGLISH_WRAPPERS = [
        'mujhe', 'muje', 'kya', 'kitna', 'kitni', 'krna', 'karna', 'hai', 'h',
        'ye', 'yeh', 'mai', 'mein', 'me', 'ka', 'ki', 'ke', 'batao', 'chahiye', 'lena',
    ];

    /** @var list<string> */
    private const ENGLISH_STOP_WORDS = [
        'a', 'an', 'the', 'is', 'are', 'was', 'were', 'be', 'been', 'being',
        'what', 'which', 'who', 'whom', 'how', 'when', 'where', 'why',
        'do', 'does', 'did', 'can', 'could', 'would', 'should', 'will',
        'i', 'me', 'my', 'you', 'your', 'we', 'our', 'they', 'their',
        'or', 'and', 'for', 'in', 'on', 'at', 'to', 'of', 'from', 'with', 'about',
        'if', 'it', 'its', 'this', 'that', 'have', 'has', 'had',
        'yes', 'yeah', 'yep', 'yup', 'ok', 'okay', 'sure', 'please', 'thanks', 'thank',
        'hi', 'hello', 'hey', 'tell', 'know', 'like', 'need', 'want', 'get', 'give',
        'also', 'just', 'well', 'as', 'any', 'some', 'more', 'only',
    ];

    /** @var array<string, list<string>> */
    private const INTENT_PHRASES = [
        'book_purchase' => [
            'buy book', 'order book', 'purchase book', 'get the book', 'where can i buy',
            'where can i order', 'buy handbook', 'order handbook', 'purchase handbook',
            'buy manual', 'order manual',
        ],
        'book_price' => [
            'book price', 'book cost', 'handbook price', 'handbook cost', 'cost of book',
            'price of book', 'cost of the book', 'price of the book', 'cost of handbook',
            'price of handbook', 'essential drugs book price', 'medicine book price',
        ],
        'fee' => ['fee', 'fees', 'cost', 'price', 'charges', 'tuition', 'kitna fee', 'kitni fee'],
        'eligibility' => ['eligibility', 'eligible', 'qualify', 'qualification', 'criteria'],
        'duration' => ['duration', 'how long', 'length', 'months', 'years', 'kitne time'],
        'admission' => ['admission', 'admit', 'enrol', 'enroll', 'enrolment', 'enrollment', 'registration', 'apply', 'application'],
        'documents' => ['document', 'documents', 'docs', 'paperwork', 'certificate required'],
        'overview' => ['overview', 'about', 'what is', 'details', 'information', 'info', 'syllabus'],
        'location' => ['location', 'where', 'city', 'place', 'available'],
        'centre' => ['centre', 'center', 'campus', 'branch', 'college'],
        'address' => ['address', 'located', 'map'],
        'delivery_mode' => ['delivery', 'mode', 'offline', 'classroom', 'hybrid', 'distance'],
        'online' => ['online', 'virtual', 'live class', 'live classes'],
        'exam' => ['exam', 'exams', 'examination', 'test', 'assessment'],
        'certification' => ['certification', 'certificate', 'diploma', 'degree', 'recognised', 'recognized'],
        'intake' => ['intake', 'batch', 'batches', 'start date', 'commencement', 'session starts'],
    ];

    /** Product/document phrases — never used as course aliases. */
    private const BOOK_PRODUCT_PHRASES = [
        'book', 'handbook', 'manual', 'essential drugs book', 'medicine book', 'essential drug book',
    ];

    private const BOOK_PURCHASE_PHRASES = [
        'buy', 'order', 'purchase', 'get the book', 'where can i buy', 'where can i order',
    ];

    private const BOOK_PRICE_PHRASES = [
        'price', 'cost', 'kitna', 'kitni',
    ];

    /** @var list<string> */
    private const LOCATION_PREPOSITIONS = ['in', 'at', 'mai', 'mein', 'near', 'from'];

    /**
     * @param  array<string, mixed>|null  $conversationContext
     * @param  list<array{id?: int, canonical_label?: string, knowledge_item_id?: ?int, course_id?: ?int, alias?: string, confidence?: float}>  $aliasHits
     */
    public function understand(
        string $message,
        ?array $conversationContext = null,
        array $aliasHits = [],
    ): KnowledgeQueryUnderstanding {
        $original = $message;
        $normalised = $this->normaliseMessage($message);
        $rawTokens = $this->tokenize($normalised);
        $languageStyle = $this->detectLanguageStyle($message, $rawTokens);
        $meaningfulTokens = $this->extractMeaningfulTokens($rawTokens);
        $intents = $this->detectIntents($normalised, $meaningfulTokens);
        $detectedLocation = $this->detectLocation($message, $normalised, $meaningfulTokens);

        if ($detectedLocation !== null && $intents === []) {
            $intents = ['location'];
        }

        $entityFromMessage = $this->resolveEntityFromAliasHits($aliasHits);
        $entityResolvedFromMessage = $entityFromMessage['entity'] !== null
            && $entityFromMessage['ambiguity'] !== 'ambiguous';

        $isContextualFollowUp = $this->isContextualFollowUp(
            $original,
            $meaningfulTokens,
            $intents,
            $entityResolvedFromMessage,
        );

        // Precedence: explicit message course/alias always overrides conversation or page context.
        $resolvedEntity = $entityFromMessage['entity'];
        $resolvedKnowledgeItemId = $entityFromMessage['knowledge_item_id'];
        $resolvedCourseId = $entityFromMessage['course_id'];
        $entityConfidence = $entityFromMessage['confidence'];
        $entityCandidates = $entityFromMessage['candidates'];
        $aliasAmbiguous = $entityFromMessage['ambiguity'] === 'ambiguous';

        $shouldReuseContextEntity = ! $entityResolvedFromMessage
            && is_array($conversationContext)
            && trim((string) ($conversationContext['active_entity'] ?? '')) !== ''
            && (
                $isContextualFollowUp
                || $this->shouldReuseContextForLocationFollowUp(
                    $meaningfulTokens,
                    $intents,
                    $detectedLocation,
                )
            );

        if ($shouldReuseContextEntity) {
            $contextEntity = trim((string) ($conversationContext['active_entity'] ?? ''));
            $resolvedEntity = $contextEntity;
            $contextItemId = $conversationContext['active_entity_knowledge_item_id'] ?? null;
            $resolvedKnowledgeItemId = is_numeric($contextItemId) ? (int) $contextItemId : null;
            $contextCourseId = $conversationContext['active_course_id'] ?? null;
            $resolvedCourseId = is_numeric($contextCourseId) ? (int) $contextCourseId : null;
            $entityConfidence = max($entityConfidence, 0.7);
            $isContextualFollowUp = true;

            if ($detectedLocation === null) {
                $contextLocation = trim((string) ($conversationContext['active_location'] ?? ''));
                if ($contextLocation !== '') {
                    $detectedLocation = $contextLocation;
                }
            }
        }

        [$ambiguityStatus, $missingClarification] = $this->resolveAmbiguity(
            $intents,
            $resolvedEntity,
            $detectedLocation,
            $aliasAmbiguous,
            $entityResolvedFromMessage,
            $isContextualFollowUp,
            $meaningfulTokens,
            $conversationContext,
        );

        return new KnowledgeQueryUnderstanding(
            originalMessage: $original,
            normalisedMessage: $normalised,
            languageStyle: $languageStyle,
            meaningfulTokens: $meaningfulTokens,
            intents: $intents,
            resolvedEntity: $resolvedEntity,
            resolvedKnowledgeItemId: $resolvedKnowledgeItemId,
            detectedLocation: $detectedLocation,
            isContextualFollowUp: $isContextualFollowUp,
            ambiguityStatus: $ambiguityStatus,
            missingClarification: $missingClarification,
            entityCandidates: $entityCandidates,
            entityConfidence: $entityConfidence,
            resolvedCourseId: $resolvedCourseId,
            entityResolvedFromMessage: $entityResolvedFromMessage,
        );
    }

    public function normaliseMessage(string $message): string
    {
        $text = mb_strtolower(trim($message));
        $text = str_replace(['&', '+'], ' ', $text);
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = trim($text);

        foreach ([
            'broucher' => 'brochure',
            'brochur' => 'brochure',
            'borchure' => 'brochure',
            'brochuer' => 'brochure',
            'coure' => 'course',
            'eligibilty' => 'eligibility',
            'eligiblity' => 'eligibility',
            'duraton' => 'duration',
            'duartion' => 'duration',
            'doceuments' => 'documents',
            'documets' => 'documents',
        ] as $typo => $canonical) {
            $text = preg_replace('/\b'.preg_quote($typo, '/').'\b/u', $canonical, $text) ?? $text;
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    private function tokenize(string $normalised): array
    {
        if ($normalised === '') {
            return [];
        }

        return array_values(array_filter(explode(' ', $normalised), static fn (string $t): bool => $t !== ''));
    }

    /**
     * @param  list<string>  $tokens
     */
    private function detectLanguageStyle(string $original, array $tokens): string
    {
        if ($tokens === []) {
            return 'undetermined';
        }

        $compact = preg_replace('/\s+/u', '', $this->normaliseMessage($original)) ?? '';
        $isAbbrevOnly = $compact !== ''
            && mb_strlen($compact) <= 6
            && count($tokens) <= 2
            && ! preg_match('/[aeiou]{2,}/i', $compact);

        if ($isAbbrevOnly || (count($tokens) === 1 && mb_strlen($tokens[0]) <= 4)) {
            $hinglishHits = count(array_intersect($tokens, self::HINGLISH_FUNCTION_WORDS));
            if ($hinglishHits === 0 && count($tokens) === 1) {
                return 'undetermined';
            }
        }

        $hinglishHits = 0;
        foreach ($tokens as $token) {
            if (in_array($token, self::HINGLISH_FUNCTION_WORDS, true)) {
                $hinglishHits++;
            }
        }

        $ratio = $hinglishHits / max(count($tokens), 1);
        if ($hinglishHits >= 2 || $ratio >= 0.35) {
            return 'roman_hindi';
        }

        if (count($tokens) <= 1 && mb_strlen($original) <= 4) {
            return 'undetermined';
        }

        return 'english';
    }

    /**
     * @param  list<string>  $rawTokens
     * @return list<string>
     */
    private function extractMeaningfulTokens(array $rawTokens): array
    {
        if ($rawTokens === []) {
            return [];
        }

        $removable = array_fill_keys(
            array_merge(self::REMOVABLE_HINGLISH_WRAPPERS, self::ENGLISH_STOP_WORDS),
            true,
        );

        $kept = [];
        foreach ($rawTokens as $token) {
            if (! isset($removable[$token])) {
                $kept[] = $token;
            }
        }

        // Never strip the sole remaining content token (e.g. "cch" or a city name).
        if ($kept === [] && count($rawTokens) === 1) {
            return $rawTokens;
        }

        if ($kept === []) {
            // All tokens were wrappers/stops — keep the last non-empty raw token if any content-like token exists.
            foreach (array_reverse($rawTokens) as $token) {
                if (! isset($removable[$token]) || ! in_array($token, self::REMOVABLE_HINGLISH_WRAPPERS, true)) {
                    return [$token];
                }
            }

            return $rawTokens;
        }

        return array_values($kept);
    }

    /**
     * @param  list<string>  $meaningfulTokens
     * @return list<string>
     */
    private function detectIntents(string $normalised, array $meaningfulTokens): array
    {
        $haystack = ' '.$normalised.' ';
        $tokenSet = array_fill_keys($meaningfulTokens, true);
        $found = [];

        foreach (self::INTENT_PHRASES as $intent => $phrases) {
            // Book intents are applied via explicit product precedence below.
            if (in_array($intent, ['book_purchase', 'book_price'], true)) {
                continue;
            }

            foreach ($phrases as $phrase) {
                $phrase = mb_strtolower($phrase);
                if (str_contains($phrase, ' ')) {
                    if (str_contains($haystack, ' '.$phrase.' ')) {
                        $found[$intent] = true;
                        break;
                    }
                } elseif (isset($tokenSet[$phrase]) || preg_match('/\b'.preg_quote($phrase, '/').'\b/u', $normalised)) {
                    $found[$intent] = true;
                    break;
                }
            }
        }

        return $this->applyBookIntentPrecedence($normalised, $meaningfulTokens, $found);
    }

    /**
     * Latest-message product/document intent overrides course-fee and generic location intents.
     *
     * Precedence: book_purchase → book_price → fee → general course info.
     *
     * @param  list<string>  $meaningfulTokens
     * @param  array<string, true>  $found
     * @return list<string>
     */
    private function applyBookIntentPrecedence(string $normalised, array $meaningfulTokens, array $found): array
    {
        $hasBookProduct = $this->matchesAnyPhrase($normalised, $meaningfulTokens, self::BOOK_PRODUCT_PHRASES);
        if (! $hasBookProduct) {
            return array_keys($found);
        }

        $hasPurchase = $this->matchesAnyPhrase($normalised, $meaningfulTokens, self::BOOK_PURCHASE_PHRASES);
        $hasPriceCue = $this->matchesAnyPhrase($normalised, $meaningfulTokens, self::BOOK_PRICE_PHRASES)
            || isset($found['fee']);

        // Explicit course-fee wording without treating product "cost/price" as fee.
        $hasExplicitCourseFee = (bool) preg_match(
            '/\b(course\s+fee|programme\s+fee|program\s+fee|tuition|fees?\b)/u',
            $normalised,
        );

        if ($hasPurchase) {
            unset($found['fee'], $found['location'], $found['documents'], $found['overview']);
            $ordered = ['book_purchase' => true];
            foreach ($found as $intent => $_) {
                $ordered[$intent] = true;
            }

            return array_keys($ordered);
        }

        if ($hasPriceCue && ! $hasExplicitCourseFee) {
            unset($found['fee'], $found['location'], $found['documents']);
            $ordered = ['book_price' => true];
            foreach ($found as $intent => $_) {
                $ordered[$intent] = true;
            }

            return array_keys($ordered);
        }

        // Bare product mention ("cms ed book", "handbook") still means purchase/store intent.
        unset($found['fee'], $found['location'], $found['documents'], $found['overview']);
        $ordered = ['book_purchase' => true];
        foreach ($found as $intent => $_) {
            $ordered[$intent] = true;
        }

        return array_keys($ordered);
    }

    /**
     * @param  list<string>  $meaningfulTokens
     * @param  list<string>  $phrases
     */
    private function matchesAnyPhrase(string $normalised, array $meaningfulTokens, array $phrases): bool
    {
        $haystack = ' '.$normalised.' ';
        $tokenSet = array_fill_keys($meaningfulTokens, true);

        foreach ($phrases as $phrase) {
            $phrase = mb_strtolower(trim($phrase));
            if ($phrase === '') {
                continue;
            }
            if (str_contains($phrase, ' ')) {
                if (str_contains($haystack, ' '.$phrase.' ')) {
                    return true;
                }
            } elseif (isset($tokenSet[$phrase]) || preg_match('/\b'.preg_quote($phrase, '/').'\b/u', $normalised)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the latest message has genuine course-fee intent (not book/product).
     *
     * @param  list<string>  $intents
     */
    public function hasCourseFeeIntent(array $intents): bool
    {
        if (in_array('book_purchase', $intents, true) || in_array('book_price', $intents, true)) {
            return false;
        }

        return in_array('fee', $intents, true);
    }

    /**
     * @param  list<string>  $intents
     */
    public function hasBookProductIntent(array $intents): bool
    {
        return in_array('book_purchase', $intents, true) || in_array('book_price', $intents, true);
    }

    /**
     * @param  list<string>  $meaningfulTokens
     */
    private function detectLocation(string $original, string $normalised, array $meaningfulTokens): ?string
    {
        // Tokens after location prepositions that are not stop/wrapper words.
        $tokens = $this->tokenize($normalised);
        $stop = array_fill_keys(
            array_merge(
                self::REMOVABLE_HINGLISH_WRAPPERS,
                self::ENGLISH_STOP_WORDS,
                self::LOCATION_PREPOSITIONS,
                array_merge(...array_values(self::INTENT_PHRASES)),
            ),
            true,
        );

        foreach ($tokens as $index => $token) {
            if (! in_array($token, self::LOCATION_PREPOSITIONS, true)) {
                continue;
            }

            $candidateParts = [];
            for ($i = $index + 1; $i < count($tokens); $i++) {
                $next = $tokens[$i];
                if (isset($stop[$next])) {
                    break;
                }
                $candidateParts[] = $next;
                if (count($candidateParts) >= 3) {
                    break;
                }
            }

            if ($candidateParts !== []) {
                return implode(' ', $candidateParts);
            }

            // Hinglish / English: city often precedes the preposition ("Dhanbad mai available").
            if ($index > 0) {
                $prev = $tokens[$index - 1];
                if (! isset($stop[$prev]) && mb_strlen($prev) >= 3) {
                    return $prev;
                }
            }
        }

        // Bare place-like token only when the utterance looks like a place question
        // (e.g. "Dibrugarh hai"), not ordinary English words ("once", "repeat").
        if (count($meaningfulTokens) === 1) {
            $only = $meaningfulTokens[0];
            $hasPlaceCue = (bool) preg_match(
                '/\b(hai|h|available|centre|center|campus|location|place|city|mai|mein|near|from|in|at)\b/iu',
                $original,
            );
            if (! isset($stop[$only]) && mb_strlen($only) >= 4 && $hasPlaceCue) {
                return $only;
            }
        }

        return null;
    }

    /**
     * @param  list<array{id?: int, canonical_label?: string, knowledge_item_id?: ?int, course_id?: ?int, alias?: string, confidence?: float}>  $aliasHits
     * @return array{
     *     entity: ?string,
     *     knowledge_item_id: ?int,
     *     course_id: ?int,
     *     confidence: float,
     *     ambiguity: ?string,
     *     candidates: list<array{canonical: string, alias: string, knowledge_item_id: ?int, course_id: ?int, confidence: float}>
     * }
     */
    private function resolveEntityFromAliasHits(array $aliasHits): array
    {
        $candidates = [];
        foreach ($aliasHits as $hit) {
            $canonical = trim((string) ($hit['canonical_label'] ?? ''));
            if ($canonical === '') {
                continue;
            }
            $candidates[] = [
                'canonical' => $canonical,
                'alias' => (string) ($hit['alias'] ?? ''),
                'knowledge_item_id' => isset($hit['knowledge_item_id']) && $hit['knowledge_item_id'] !== null
                    ? (int) $hit['knowledge_item_id']
                    : null,
                'course_id' => isset($hit['course_id']) && $hit['course_id'] !== null
                    ? (int) $hit['course_id']
                    : null,
                'confidence' => (float) ($hit['confidence'] ?? 0.0),
            ];
        }

        if ($candidates === []) {
            return [
                'entity' => null,
                'knowledge_item_id' => null,
                'course_id' => null,
                'confidence' => 0.0,
                'ambiguity' => null,
                'candidates' => [],
            ];
        }

        usort($candidates, static fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence']);
        $topConfidence = $candidates[0]['confidence'];
        $topCanonicals = [];
        foreach ($candidates as $candidate) {
            if (abs($candidate['confidence'] - $topConfidence) > 0.0001) {
                break;
            }
            $topCanonicals[$candidate['canonical']] = $candidate;
        }

        if (count($topCanonicals) > 1) {
            return [
                'entity' => null,
                'knowledge_item_id' => null,
                'course_id' => null,
                'confidence' => $topConfidence,
                'ambiguity' => 'ambiguous',
                'candidates' => $candidates,
            ];
        }

        $winner = $candidates[0];

        return [
            'entity' => $winner['canonical'],
            'knowledge_item_id' => $winner['knowledge_item_id'],
            'course_id' => $winner['course_id'],
            'confidence' => $winner['confidence'],
            'ambiguity' => null,
            'candidates' => $candidates,
        ];
    }

    /**
     * @param  list<string>  $meaningfulTokens
     * @param  list<string>  $intents
     */
    private function isContextualFollowUp(
        string $original,
        array $meaningfulTokens,
        array $intents,
        bool $entityResolvedFromMessage,
    ): bool {
        if ($entityResolvedFromMessage || $intents === []) {
            return false;
        }

        $intentTokenSet = $this->intentTokenSet($intents);
        $nonIntentTokens = array_values(array_filter(
            $meaningfulTokens,
            static fn (string $token): bool => ! isset($intentTokenSet[$token]),
        ));

        // Messages that still carry an unresolved entity-like token are primary questions,
        // not pure follow-ups ("Hi, what is the BNYS fee?").
        if ($nonIntentTokens !== []) {
            return false;
        }

        $trimmed = trim($original);
        $shortByChars = mb_strlen($trimmed) <= 40;
        $shortByTokens = count($meaningfulTokens) <= 3;

        return $shortByChars || $shortByTokens;
    }

    /**
     * @param  list<string>  $intents
     * @return array<string, true>
     */
    private function intentTokenSet(array $intents): array
    {
        $set = [];
        foreach ($intents as $intent) {
            foreach (self::INTENT_PHRASES[$intent] ?? [] as $phrase) {
                foreach (explode(' ', mb_strtolower($phrase)) as $part) {
                    if ($part !== '') {
                        $set[$part] = true;
                    }
                }
            }
        }

        return $set;
    }

    /**
     * @param  list<string>  $intents
     * @param  list<string>  $meaningfulTokens
     * @param  array<string, mixed>|null  $conversationContext
     * @return array{0: string, 1: ?string}
     */
    private function resolveAmbiguity(
        array $intents,
        ?string $resolvedEntity,
        ?string $detectedLocation,
        bool $aliasAmbiguous,
        bool $entityResolvedFromMessage,
        bool $isContextualFollowUp,
        array $meaningfulTokens,
        ?array $conversationContext,
    ): array {
        if ($aliasAmbiguous) {
            return ['ambiguous', 'course'];
        }

        $hasContextEntity = is_array($conversationContext)
            && trim((string) ($conversationContext['active_entity'] ?? '')) !== '';

        $locationIntents = array_intersect($intents, ['location', 'centre', 'address', 'delivery_mode', 'online']);
        $wantsLocation = $locationIntents !== [];

        // Only mark unresolved_entity for pure intent follow-ups lacking course context.
        if ($resolvedEntity === null && ! $entityResolvedFromMessage && ! $hasContextEntity) {
            if ($isContextualFollowUp) {
                return ['unresolved_entity', 'course'];
            }
        }

        if ($detectedLocation !== null && $resolvedEntity === null && ! $hasContextEntity) {
            return ['needs_location_course', 'course'];
        }

        if ($wantsLocation && $resolvedEntity !== null && $detectedLocation === null) {
            return ['needs_location_course', 'location'];
        }

        return ['clear', null];
    }

    /**
     * @param  list<string>  $meaningfulTokens
     * @param  list<string>  $intents
     */
    private function shouldReuseContextForLocationFollowUp(
        array $meaningfulTokens,
        array $intents,
        ?string $detectedLocation,
    ): bool {
        if ($detectedLocation === null) {
            return false;
        }

        $locationIntents = array_intersect($intents, ['location', 'centre', 'address', 'delivery_mode', 'online']);
        if ($locationIntents === [] && $intents !== []) {
            return false;
        }

        $intentTokenSet = $this->intentTokenSet($intents !== [] ? $intents : ['location']);
        $locationNorm = mb_strtolower($detectedLocation);
        $extras = array_values(array_filter(
            $meaningfulTokens,
            static function (string $token) use ($intentTokenSet, $locationNorm): bool {
                if (isset($intentTokenSet[$token])) {
                    return false;
                }

                return $token !== $locationNorm && ! str_contains($locationNorm, $token);
            },
        ));

        // Reuse active course when the only new substance is the city / location ask.
        return $extras === [];
    }
}
