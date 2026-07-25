<?php

namespace App\Services\Knowledge;

use App\Contracts\Knowledge\KnowledgeRetrievalContract;
use App\Enums\Conversations\MessageRole;
use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgeItemType;
use App\Models\Conversation;
use App\Models\Course;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Ranked, multi-intent published knowledge retrieval (P4B).
 *
 * Scoring is documented in documents/architecture/P4B_CONTEXTUAL_KNOWLEDGE_RETRIEVAL.md.
 * Candidates are fetched with OR token matching; weak matches are filtered by min_score
 * and entity/intent coverage — not by AND-of-all-query-tokens.
 */
class PublishedKnowledgeSearchService implements KnowledgeRetrievalContract
{
    public function __construct(
        private readonly QueryUnderstandingService $queryUnderstanding,
        private readonly KnowledgeAliasResolver $aliasResolver,
        private readonly ConversationKnowledgeContextService $knowledgeContext,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function searchPublished(
        Tenant $tenant,
        string $query,
        int $limit = 10,
        ?int $tenantSiteId = null,
        ?Conversation $conversation = null,
    ): array {
        $bundle = $this->searchWithUnderstanding($tenant, $query, $limit, $tenantSiteId, $conversation);

        return $bundle['items'];
    }

    /**
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     understanding: KnowledgeQueryUnderstanding,
     *     by_intent: array<string, array<int, array<string, mixed>>>,
     *     missing_intents: list<string>
     * }
     */
    public function searchWithUnderstanding(
        Tenant $tenant,
        string $query,
        int $limit = 10,
        ?int $tenantSiteId = null,
        ?Conversation $conversation = null,
    ): array {
        $query = trim($query);
        $maxQuery = (int) config('knowledge.max_search_query_length', 2000);
        if (mb_strlen($query) > $maxQuery) {
            $query = mb_substr($query, 0, $maxQuery);
        }

        if ($query === '') {
            $empty = $this->queryUnderstanding->understand('');

            return ['items' => [], 'understanding' => $empty, 'by_intent' => [], 'missing_intents' => []];
        }

        // Affirmation follow-ups ("yes", "yes, duration?") reuse topics offered by the last assistant prompt.
        if ($conversation !== null && $this->isAffirmationOnly($query)) {
            $topics = $this->affirmationTopicsFromConversation($conversation, $query);
            if ($topics !== []) {
                return $this->searchMergedTopicQueries($tenant, $topics, $limit, $tenantSiteId, $conversation);
            }
        }

        $context = $conversation !== null ? $this->knowledgeContext->get($conversation) : [];
        $aliasResult = $this->aliasResolver->resolve($tenant, $query, $tenantSiteId);
        $understanding = $this->queryUnderstanding->understand($query, $context, $aliasResult['hits']);

        if ($aliasResult['status'] === 'ambiguous') {
            $understanding = new KnowledgeQueryUnderstanding(
                originalMessage: $understanding->originalMessage,
                normalisedMessage: $understanding->normalisedMessage,
                languageStyle: $understanding->languageStyle,
                meaningfulTokens: $understanding->meaningfulTokens,
                intents: $understanding->intents,
                resolvedEntity: null,
                resolvedKnowledgeItemId: null,
                detectedLocation: $understanding->detectedLocation,
                isContextualFollowUp: $understanding->isContextualFollowUp,
                ambiguityStatus: 'ambiguous',
                missingClarification: 'course',
                entityCandidates: $understanding->entityCandidates,
                entityConfidence: 0.0,
                resolvedCourseId: null,
                entityResolvedFromMessage: false,
            );
        }

        $intents = $understanding->intents !== [] ? $understanding->intents : ['overview'];
        $byIntent = [];
        $merged = [];

        foreach ($intents as $intent) {
            $hits = $this->searchForIntent(
                $tenant,
                $understanding,
                $intent,
                max(2, (int) ceil($limit / max(1, count($intents)))),
                $tenantSiteId,
            );
            $byIntent[$intent] = $hits;
            foreach ($hits as $hit) {
                $merged[$hit['uuid']] = $hit;
            }
        }

        $ranked = collect(array_values($merged))
            ->sortByDesc(fn (array $item): float => (float) ($item['score'] ?? 0))
            ->take($limit)
            ->values()
            ->all();

        $missing = [];
        foreach ($intents as $intent) {
            if (($byIntent[$intent] ?? []) === []) {
                $missing[] = $intent;
            }
        }

        return [
            'items' => $ranked,
            'understanding' => $understanding,
            'by_intent' => $byIntent,
            'missing_intents' => $missing,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function searchForIntent(
        Tenant $tenant,
        KnowledgeQueryUnderstanding $understanding,
        string $intent,
        int $limit,
        ?int $tenantSiteId,
    ): array {
        $entityTokens = $this->entityTokensForIntent($tenant, $understanding, $intent);
        $intentTokens = $this->intentTokens($intent);
        $searchTokens = array_values(array_unique(array_merge(
            $entityTokens,
            $intentTokens,
            array_slice($understanding->meaningfulTokens, 0, 8),
        )));

        if ($understanding->detectedLocation !== null
            && in_array($intent, ['location', 'centre', 'address', 'delivery_mode', 'online'], true)) {
            $searchTokens[] = mb_strtolower($understanding->detectedLocation);
            $searchTokens = array_values(array_unique($searchTokens));
        }

        if ($searchTokens === []) {
            return [];
        }

        $rows = $this->fetchCandidates($tenant, $searchTokens, $tenantSiteId);

        if ($rows->isEmpty()) {
            $rows = $this->fetchPublishedRows($tenant, $tenantSiteId);
        }

        $scored = [];

        foreach ($rows as $row) {
            $title = (string) ($row->version_title ?? $row->title ?? '');
            $body = (string) ($row->version_body ?? $row->body ?? '');
            $score = $this->scoreRow(
                title: $title,
                body: $body,
                understanding: $understanding,
                intent: $intent,
                searchTokens: $searchTokens,
                entityTokens: $entityTokens,
                intentTokens: $intentTokens,
            );

            $minScore = (float) config('knowledge.retrieval.min_score', 35);
            $tokenCount = count(array_filter($searchTokens, fn ($t) => mb_strlen((string) $t) >= 2));
            if ($tokenCount <= 2 && $entityTokens === []) {
                // Short / numeric / single-token queries (e.g. "passport", "21500") need a lower bar.
                $minScore = min($minScore, 5.0);
            }

            if ($score < $minScore) {
                continue;
            }

            if ($entityTokens !== [] && ! $this->containsAllTokens(mb_strtolower($title.' '.$body), $entityTokens)) {
                continue;
            }

            $typeValue = $row->type instanceof KnowledgeItemType
                ? $row->type->value
                : (string) $row->type;
            $type = KnowledgeItemType::tryFrom($typeValue);

            $scored[] = [
                'uuid' => $row->uuid,
                'type' => $typeValue,
                'locale' => $row->locale,
                'title' => $title,
                'excerpt' => $this->cleanExcerpt($body),
                'version_number' => $row->version_number,
                'source_label' => $type?->label() ?? 'Knowledge',
                'score' => $score,
                'matched_intent' => $intent,
            ];
        }

        usort($scored, fn (array $a, array $b): int => ($b['score'] <=> $a['score']));

        return array_slice($scored, 0, $limit);
    }

    /**
     * @param  list<string>  $tokens
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function fetchCandidates(Tenant $tenant, array $tokens, ?int $tenantSiteId)
    {
        $candidateLimit = (int) config('knowledge.retrieval.candidate_limit', 40);

        $query = DB::table('knowledge_items')
            ->join('knowledge_versions', 'knowledge_items.current_version_id', '=', 'knowledge_versions.id')
            ->where('knowledge_items.tenant_id', $tenant->id)
            ->where('knowledge_items.status', KnowledgeItemStatus::Published->value)
            ->whereNotNull('knowledge_items.current_version_id');

        if ($tenantSiteId !== null) {
            $query->where(function ($builder) use ($tenantSiteId): void {
                $builder->whereNull('knowledge_items.tenant_site_id')
                    ->orWhere('knowledge_items.tenant_site_id', $tenantSiteId);
            });
        }

        return $query
            ->where(function ($builder) use ($tokens): void {
                $added = false;
                foreach ($tokens as $token) {
                    $token = trim($token);
                    if ($token === '' || mb_strlen($token) < 2) {
                        continue;
                    }
                    $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $token).'%';
                    $builder->orWhere('knowledge_versions.title', 'like', $like)
                        ->orWhere('knowledge_versions.body', 'like', $like);
                    $added = true;
                }
                if (! $added) {
                    $builder->whereRaw('1 = 0');
                }
            })
            ->orderByDesc('knowledge_items.published_at')
            ->limit($candidateLimit)
            ->selectRaw(
                'knowledge_items.uuid as uuid, knowledge_items.type as type, knowledge_items.locale as locale, '
                .'knowledge_versions.title as version_title, knowledge_versions.body as version_body, '
                .'knowledge_versions.version_number as version_number'
            )
            ->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function fetchPublishedRows(Tenant $tenant, ?int $tenantSiteId)
    {
        $candidateLimit = (int) config('knowledge.retrieval.candidate_limit', 40);

        $query = DB::table('knowledge_items')
            ->join('knowledge_versions', 'knowledge_items.current_version_id', '=', 'knowledge_versions.id')
            ->where('knowledge_items.tenant_id', $tenant->id)
            ->where('knowledge_items.status', KnowledgeItemStatus::Published->value)
            ->whereNotNull('knowledge_items.current_version_id');

        if ($tenantSiteId !== null) {
            $query->where(function ($builder) use ($tenantSiteId): void {
                $builder->whereNull('knowledge_items.tenant_site_id')
                    ->orWhere('knowledge_items.tenant_site_id', $tenantSiteId);
            });
        }

        return $query
            ->orderByDesc('knowledge_items.published_at')
            ->limit($candidateLimit)
            ->selectRaw(
                'knowledge_items.uuid as uuid, knowledge_items.type as type, knowledge_items.locale as locale, '
                .'knowledge_versions.title as version_title, knowledge_versions.body as version_body, '
                .'knowledge_versions.version_number as version_number'
            )
            ->get();
    }

    /**
     * @param  list<string>  $searchTokens
     * @param  list<string>  $entityTokens
     * @param  list<string>  $intentTokens
     */
    private function scoreRow(
        string $title,
        string $body,
        KnowledgeQueryUnderstanding $understanding,
        string $intent,
        array $searchTokens,
        array $entityTokens,
        array $intentTokens,
    ): float {
        $titleLower = mb_strtolower($title);
        $bodyLower = mb_strtolower($body);
        $haystack = $titleLower.' '.$bodyLower;
        $score = 0.0;

        if ($entityTokens !== [] && $this->containsAllTokens($titleLower, $entityTokens)) {
            $score += (float) config('knowledge.retrieval.entity_title_boost', 100);
        } elseif ($entityTokens !== [] && $this->containsAllTokens($haystack, $entityTokens)) {
            $score += (float) config('knowledge.retrieval.entity_body_boost', 60);
        }

        if ($intentTokens !== [] && $this->containsAnyToken($titleLower, $intentTokens)) {
            $score += (float) config('knowledge.retrieval.intent_title_boost', 50);
        } elseif ($intentTokens !== [] && $this->containsAnyToken($bodyLower, $intentTokens)) {
            $score += (float) config('knowledge.retrieval.intent_title_boost', 50) * 0.5;
        }

        $phrase = mb_strtolower(trim($understanding->normalisedMessage));
        if ($phrase !== '' && (str_contains($titleLower, $phrase) || str_contains($bodyLower, $phrase))) {
            $score += (float) config('knowledge.retrieval.phrase_boost', 40);
        }

        // Coverage is measured against visitor/entity tokens only — intent synonym
        // expansions boost ranking but must not zero out a solid body match (e.g. "passport").
        $coverageTokens = array_values(array_unique(array_filter(
            array_merge($entityTokens, $understanding->meaningfulTokens),
            static fn (string $t): bool => mb_strlen($t) >= 2,
        )));
        if ($coverageTokens === []) {
            $coverageTokens = array_values(array_filter(
                $searchTokens,
                static fn (string $t): bool => mb_strlen($t) >= 2,
            ));
        }

        $matched = 0;
        foreach ($coverageTokens as $token) {
            if (str_contains($titleLower, $token)) {
                $score += (float) config('knowledge.retrieval.token_title_boost', 12);
                $matched++;
            } elseif (str_contains($bodyLower, $token)) {
                $boost = (float) config('knowledge.retrieval.token_body_boost', 5);
                if (is_numeric($token)) {
                    $boost = max($boost, 40.0);
                }
                $score += $boost;
                $matched++;
            }
        }

        // Still award weak intent/search token hits that are not already in coverage tokens.
        foreach ($searchTokens as $token) {
            if (mb_strlen($token) < 2 || in_array($token, $coverageTokens, true)) {
                continue;
            }
            if (str_contains($titleLower, $token)) {
                $score += (float) config('knowledge.retrieval.token_title_boost', 12) * 0.5;
            } elseif (str_contains($bodyLower, $token)) {
                $score += (float) config('knowledge.retrieval.token_body_boost', 5) * 0.5;
            }
        }

        $coverageBase = max(1, count($coverageTokens));
        $coverage = $matched / $coverageBase;
        if ($coverage >= 0.99) {
            $score += 25.0;
        }
        if ($coverage < (float) config('knowledge.retrieval.min_token_coverage', 0.34)
            && $entityTokens === []) {
            return 0.0;
        }

        return $score;
    }

    /**
     * @return list<string>
     */
    private function entityTokens(?string $entity): array
    {
        if ($entity === null || trim($entity) === '') {
            return [];
        }

        $normalized = $this->aliasResolver->normalizeAlias($entity);
        $parts = preg_split('/\s+/', $normalized) ?: [];
        $tokens = array_values(array_filter($parts, fn (string $p): bool => mb_strlen($p) >= 2));

        if ($tokens === [] && $normalized !== '') {
            $tokens = [$normalized];
        }

        return $tokens;
    }

    /**
     * Prefer compact course identifiers for book/product intents so long canonical
     * labels (e.g. "Primary Health Care (CMS ED)") do not over-filter book FAQs.
     *
     * @return list<string>
     */
    private function entityTokensForIntent(
        Tenant $tenant,
        KnowledgeQueryUnderstanding $understanding,
        string $intent,
    ): array {
        if (in_array($intent, ['book_purchase', 'book_price'], true) && $understanding->resolvedCourseId !== null) {
            $course = Course::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($understanding->resolvedCourseId)
                ->first();

            if ($course !== null) {
                foreach ([$course->short_name ?? null, $course->course_code ?? null] as $label) {
                    $tokens = $this->entityTokens($label !== null ? str_replace(['-', '_'], ' ', (string) $label) : null);
                    if ($tokens !== []) {
                        return $tokens;
                    }
                }
            }
        }

        $tokens = $this->entityTokens($understanding->resolvedEntity);

        // Soften long descriptive labels: keep abbreviation-like / trailing course tokens.
        if (in_array($intent, ['book_purchase', 'book_price'], true) && count($tokens) > 3) {
            $compact = array_values(array_filter(
                $tokens,
                static fn (string $token): bool => mb_strlen($token) <= 4 || preg_match('/^[a-z]{1,5}\d*$/u', $token) === 1,
            ));
            if ($compact !== []) {
                return $compact;
            }

            return array_slice($tokens, -2);
        }

        return $tokens;
    }

    /**
     * @return list<string>
     */
    private function intentTokens(string $intent): array
    {
        return match ($intent) {
            'fee' => ['fee', 'fees', 'cost', 'price', 'charge', 'inr'],
            'book_purchase' => ['book', 'handbook', 'manual', 'buy', 'order', 'purchase', 'shop', 'store'],
            'book_price' => ['book', 'handbook', 'manual', 'price', 'cost', 'inr', 'shop', 'store'],
            'eligibility' => ['eligibility', 'eligible', 'qualify', 'criteria'],
            'duration' => ['duration', 'months', 'years', 'semester', 'semesters'],
            'admission' => ['admission', 'apply', 'application', 'registration', 'enrol', 'enroll'],
            'documents' => ['document', 'documents', 'aadhaar', 'marksheet', 'papers'],
            'location', 'centre', 'address' => ['location', 'address', 'centre', 'center', 'campus', 'branch', 'college'],
            'delivery_mode', 'online' => ['online', 'offline', 'hybrid', 'delivery', 'mode', 'distance'],
            'exam' => ['exam', 'examination', 'assessment'],
            'certification' => ['certificate', 'certification', 'diploma'],
            'intake' => ['intake', 'batch', 'commencement'],
            default => [],
        };
    }

    /**
     * @param  list<string>  $tokens
     */
    private function containsAllTokens(string $haystack, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (! str_contains($haystack, $token)) {
                return false;
            }
        }

        return $tokens !== [];
    }

    /**
     * @param  list<string>  $tokens
     */
    private function containsAnyToken(string $haystack, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (str_contains($haystack, $token)) {
                return true;
            }
        }

        return false;
    }

    private function cleanExcerpt(string $body): string
    {
        $body = preg_replace('/\n\nCategory: .+$/su', '', trim($body)) ?? trim($body);
        $body = preg_replace('/\n\nTags: .+$/su', '', $body) ?? $body;

        return mb_substr(trim($body), 0, (int) config('ai.knowledge_excerpt_chars', 480));
    }

    private function isAffirmationOnly(string $query): bool
    {
        return (bool) preg_match(
            '/^\s*(yes|yeah|yep|yup|ok|okay|sure|please|go\s+ahead|tell\s+me|continue)(?:\s*[,:]?\s*(.+))?\s*$/i',
            trim($query),
        );
    }

    /**
     * @return list<string>
     */
    private function affirmationTopicsFromConversation(Conversation $conversation, string $query): array
    {
        $suffix = null;
        if (preg_match(
            '/^\s*(?:yes|yeah|yep|yup|ok|okay|sure|please|go\s+ahead|tell\s+me|continue)\s*[,:]?\s*(.+)\s*$/i',
            trim($query),
            $matches,
        )) {
            $suffix = trim((string) ($matches[1] ?? ''));
        }

        $topicQuery = $this->topicSearchQueryFromAssistantPrompt($conversation);
        $topics = $topicQuery !== null ? $this->splitTopicAlternatives($topicQuery) : [];

        if ($suffix !== null && $suffix !== '') {
            array_unshift($topics, $suffix);
        }

        return array_values(array_unique(array_filter(array_map('trim', $topics))));
    }

    /**
     * @return list<string>
     */
    private function splitTopicAlternatives(string $topic): array
    {
        $topic = trim($topic);

        if ($topic === '') {
            return [];
        }

        if (! preg_match('/\s+or\s+/iu', $topic)) {
            return [$this->expandTopicSynonyms($this->normalizeAffirmationTopic($topic) ?? $topic)];
        }

        $parts = preg_split('/\s+or\s+/iu', $topic) ?: [];
        $parts = array_values(array_filter(array_map(
            fn (string $part): string => $this->expandTopicSynonyms($this->normalizeAffirmationTopic(trim($part)) ?? trim($part)),
            $parts,
        )));

        return $parts !== [] ? $parts : [$this->expandTopicSynonyms($topic)];
    }

    private function expandTopicSynonyms(string $topic): string
    {
        $normalized = mb_strtolower($topic);

        if (str_contains($normalized, 'registration') && str_contains($normalized, 'document')) {
            return $topic.' admission documents required';
        }

        if (str_contains($normalized, 'document') && str_contains($normalized, 'admission')) {
            return $topic.' required';
        }

        if (str_contains($normalized, 'document') && str_contains($normalized, 'required')) {
            return $topic.' admission documents required';
        }

        if (preg_match('/\b(fee|fees)\b/iu', $topic) && preg_match('/\b(course|structure)\b/iu', $topic)) {
            return $topic.' course fee';
        }

        if (str_contains($normalized, 'payment') && str_contains($normalized, 'fee')) {
            return $topic.' registration payment';
        }

        if (str_contains($normalized, 'syllabus')) {
            return $topic.' pdf download syllabus';
        }

        return $topic;
    }

    private function topicSearchQueryFromAssistantPrompt(Conversation $conversation): ?string
    {
        $lastAssistant = $conversation->messages()
            ->where('role', MessageRole::Assistant->value)
            ->latest('id')
            ->value('body');

        if (! is_string($lastAssistant) || trim($lastAssistant) === '') {
            return null;
        }

        $questionText = $this->lastAssistantQuestionText($lastAssistant);

        $patterns = [
            '/\bwould you like me to (?:also )?(?:share|send|provide|give)(?: you)?(?: the)?(.+?)\?\s*$/iu',
            '/\bwould you like (?:me to )?(?:also )?(?:share|send|provide|give)(?: you)?(?: the)?(.+?)\?\s*$/iu',
            '/\bwould you like to return to (.+?)\?\s*$/iu',
            '/\bwould you like information on (?:the )?(.+?)\?\s*$/iu',
            '/\bwould you like to know (?:about )?(?:the )?(.+?)\?\s*$/iu',
            '/\bwould you like (?:to know |details on )(?:the )?(.+?)\?\s*$/iu',
            '/\bsuch as (.+?)[.?!\s]*$/iu',
            '/\b(?:about|on|regarding) (?:the )?(.+?)\?\s*$/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $questionText, $matches)) {
                return $this->normalizeAffirmationTopic(
                    trim(preg_replace('/\s+instead\s*$/iu', '', trim($matches[1])) ?? trim($matches[1])),
                );
            }
        }

        if (preg_match('/([^\n.?!]*\?)\s*$/u', $questionText, $matches)) {
            return $this->normalizeAffirmationTopic(trim($matches[1], " \t\n\r\0\x0B?"));
        }

        return null;
    }

    private function lastAssistantQuestionText(string $lastAssistant): string
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($lastAssistant)) ?: [];

        for ($index = count($lines) - 1; $index >= 0; $index--) {
            $line = trim((string) ($lines[$index] ?? ''));

            if ($line !== '' && str_ends_with($line, '?')) {
                return $line;
            }
        }

        return trim($lastAssistant);
    }

    private function normalizeAffirmationTopic(string $topic): ?string
    {
        $topic = trim($topic);

        if ($topic === '') {
            return null;
        }

        $topic = preg_replace('/\s+(?:link|pdf|download|file)(?:\s+as well)?\.?$/iu', '', $topic) ?? $topic;
        $topic = preg_replace('/\s+as well\.?$/iu', '', $topic) ?? $topic;
        $topic = preg_replace('/^the\s+/iu', '', $topic) ?? $topic;
        $topic = trim($topic);

        return $topic !== '' ? $topic : null;
    }

    /**
     * @param  list<string>  $topics
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     understanding: KnowledgeQueryUnderstanding,
     *     by_intent: array<string, array<int, array<string, mixed>>>,
     *     missing_intents: list<string>
     * }
     */
    private function searchMergedTopicQueries(
        Tenant $tenant,
        array $topics,
        int $limit,
        ?int $tenantSiteId,
        Conversation $conversation,
    ): array {
        $merged = [];
        $byIntent = ['overview' => []];

        foreach ($topics as $topic) {
            $topic = trim($topic);
            if ($topic === '') {
                continue;
            }
            $bundle = $this->searchWithUnderstanding($tenant, $topic, max(2, $limit), $tenantSiteId, null);
            foreach ($bundle['items'] as $item) {
                $merged[$item['uuid']] = $item;
                $byIntent['overview'][] = $item;
            }
        }

        $items = collect(array_values($merged))
            ->sortByDesc(fn (array $item): float => (float) ($item['score'] ?? 0))
            ->take($limit)
            ->values()
            ->all();

        $understanding = $this->queryUnderstanding->understand(implode(' ', $topics), $this->knowledgeContext->get($conversation));

        return [
            'items' => $items,
            'understanding' => $understanding,
            'by_intent' => $byIntent,
            'missing_intents' => $items === [] ? ['overview'] : [],
        ];
    }
}
