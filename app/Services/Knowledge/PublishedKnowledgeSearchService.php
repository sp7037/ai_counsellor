<?php

namespace App\Services\Knowledge;

use App\Contracts\Knowledge\KnowledgeRetrievalContract;
use App\Enums\Conversations\MessageRole;
use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgeItemType;
use App\Models\Conversation;
use App\Models\KnowledgeItem;
use App\Models\Tenant;

class PublishedKnowledgeSearchService implements KnowledgeRetrievalContract
{
    /** @var array<int, string> */
    private const TOPIC_FILLER_WORDS = [
        'full', 'list', 'complete', 'detailed', 'information', 'info',
        'structure', 'criteria', 'needed', 'specific', 'exact', 'overall',
        'know', 'tell', 'share', 'provide', 'give',
    ];

    /** @var array<int, string> */
    private const STOP_WORDS = [
        'a', 'an', 'the', 'is', 'are', 'was', 'were', 'be', 'been', 'being',
        'what', 'which', 'who', 'whom', 'how', 'when', 'where', 'why',
        'do', 'does', 'did', 'can', 'could', 'would', 'should', 'will',
        'i', 'me', 'my', 'you', 'your', 'we', 'our', 'they', 'their',
        'or', 'and', 'for', 'in', 'on', 'at', 'to', 'of', 'from', 'with', 'about',
        'if', 'it', 'its', 'this', 'that', 'have', 'has', 'had',
        'yes', 'yeah', 'yep', 'yup', 'ok', 'okay', 'sure', 'please', 'thanks', 'thank',
        'hi', 'hello', 'hey', 'tell', 'know', 'like', 'need',
        'instead', 'also', 'just', 'well', 'as',
        'download', 'link', 'links', 'url', 'urls', 'file', 'files', 'send', 'share',
        'get', 'want', 'need', 'give', 'provided', 'provide', 'available',
    ];

    public function searchPublished(
        Tenant $tenant,
        string $query,
        int $limit = 10,
        ?int $tenantSiteId = null,
        ?Conversation $conversation = null,
    ): array {
        $query = trim($query);
        $maxQuery = config('knowledge.max_search_query_length', 120);
        $query = mb_substr($query, 0, $maxQuery);

        if ($query === '') {
            return [];
        }

        if ($this->isAffirmationOnly($query) && $conversation !== null) {
            $topics = $this->affirmationTopicsFromConversation($conversation);

            if (count($topics) > 1) {
                return $this->searchMergedTopicQueries($tenant, $topics, $limit, $tenantSiteId, $conversation);
            }

            if ($topics !== []) {
                $query = mb_substr($topics[0], 0, $maxQuery);

                return $this->searchPublishedQuery($tenant, $query, $limit, $tenantSiteId, $conversation, true);
            }
        }

        return $this->searchPublishedQuery($tenant, $query, $limit, $tenantSiteId, $conversation);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function searchPublishedQuery(
        Tenant $tenant,
        string $query,
        int $limit,
        ?int $tenantSiteId,
        ?Conversation $conversation,
        bool $fromAffirmationTopic = false,
    ): array {
        $limit = min($limit, config('knowledge.max_search_results', 20));
        $messageTokens = $this->searchTokens($query);
        $matchAnyToken = false;
        $requiredTokens = $this->expandTokensWithSynonyms(
            $this->stripTopicFillerTokens(
                $this->refineSearchTokens($query, $messageTokens),
            ),
        );

        if ($fromAffirmationTopic && count($requiredTokens) > 2) {
            $matchAnyToken = true;
        }

        if ($this->isAffirmationOnly($query) && $conversation !== null) {
            $topicQuery = $this->topicSearchQueryFromAssistantPrompt($conversation);

            if ($topicQuery !== null) {
                $query = $topicQuery;
                $messageTokens = $this->searchTokens($query);
                $requiredTokens = $this->expandTokensWithSynonyms($messageTokens);
                $matchAnyToken = count($requiredTokens) > 2;
            } elseif ($requiredTokens === []) {
                $requiredTokens = $this->topicTokensFromAssistantPrompt($conversation);
                $matchAnyToken = count($requiredTokens) > 1;
            }
        } elseif ($requiredTokens === [] && $conversation !== null) {
            $requiredTokens = $this->contextTokensFromConversation($conversation, 4);
        }

        if ($requiredTokens === []) {
            return [];
        }

        $contextTokens = ($conversation !== null && $this->isShortFollowUp($query, $messageTokens))
            ? $this->contextTokensFromConversation($conversation)
            : [];

        $escapedPhrase = str_replace(['%', '_'], ['\\%', '\\_'], $query);
        $phraseLike = '%'.$escapedPhrase.'%';

        $rows = KnowledgeItem::query()
            ->where('knowledge_items.tenant_id', $tenant->id)
            ->where(function ($builder) use ($tenantSiteId): void {
                $builder->whereNull('knowledge_items.tenant_site_id');

                if ($tenantSiteId !== null) {
                    $builder->orWhere('knowledge_items.tenant_site_id', $tenantSiteId);
                }
            })
            ->where('status', KnowledgeItemStatus::Published->value)
            ->whereNotNull('current_version_id')
            ->join('knowledge_versions', 'knowledge_items.current_version_id', '=', 'knowledge_versions.id')
            ->where(function ($builder) use ($phraseLike, $requiredTokens, $contextTokens, $matchAnyToken): void {
                $builder->where(function ($phrase) use ($phraseLike): void {
                    $phrase->where('knowledge_versions.title', 'like', $phraseLike)
                        ->orWhere('knowledge_versions.body', 'like', $phraseLike);
                });

                $builder->orWhere(function ($tokenMatch) use ($requiredTokens, $contextTokens, $matchAnyToken): void {
                    if ($matchAnyToken) {
                        $tokenMatch->where(function ($any) use ($requiredTokens): void {
                            foreach ($requiredTokens as $token) {
                                $tokenLike = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $token).'%';

                                $any->orWhere('knowledge_versions.title', 'like', $tokenLike)
                                    ->orWhere('knowledge_versions.body', 'like', $tokenLike);
                            }
                        });
                    } else {
                        foreach ($requiredTokens as $token) {
                            $tokenLike = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $token).'%';

                            $tokenMatch->where(function ($inner) use ($tokenLike): void {
                                $inner->where('knowledge_versions.title', 'like', $tokenLike)
                                    ->orWhere('knowledge_versions.body', 'like', $tokenLike);
                            });
                        }
                    }

                    if ($contextTokens !== []) {
                        $tokenMatch->where(function ($contextMatch) use ($contextTokens): void {
                            foreach ($contextTokens as $token) {
                                $tokenLike = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $token).'%';

                                $contextMatch->orWhere('knowledge_versions.title', 'like', $tokenLike)
                                    ->orWhere('knowledge_versions.body', 'like', $tokenLike);
                            }
                        });
                    }
                });
            })
            ->orderByDesc('knowledge_items.published_at')
            ->limit(min($limit * 3, 30))
            ->get([
                'knowledge_items.uuid',
                'knowledge_items.type',
                'knowledge_items.locale',
                'knowledge_versions.title',
                'knowledge_versions.body',
                'knowledge_versions.version_number',
            ]);

        return $this->rankResults($rows, $query, $requiredTokens)
            ->take($limit)
            ->map(function ($row): array {
                $typeValue = $row->type instanceof KnowledgeItemType
                    ? $row->type->value
                    : (string) $row->type;
                $type = KnowledgeItemType::tryFrom($typeValue);

                return [
                    'uuid' => $row->uuid,
                    'type' => $typeValue,
                    'locale' => $row->locale,
                    'title' => $row->title,
                    'excerpt' => $this->cleanExcerpt((string) $row->body),
                    'version_number' => $row->version_number,
                    'source_label' => $type?->label() ?? 'Knowledge',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $topics
     * @return array<int, array<string, mixed>>
     */
    private function searchMergedTopicQueries(
        Tenant $tenant,
        array $topics,
        int $limit,
        ?int $tenantSiteId,
        Conversation $conversation,
    ): array {
        $merged = [];
        $perTopic = 1;

        foreach ($topics as $topic) {
            $topic = trim($topic);

            if ($topic === '') {
                continue;
            }

            foreach ($this->searchPublishedQuery($tenant, $topic, $perTopic, $tenantSiteId, $conversation, true) as $item) {
                $merged[$item['uuid']] = $item;
            }
        }

        return array_slice(array_values($merged), 0, $limit);
    }

    /**
     * @return array<int, string>
     */
    private function affirmationTopicsFromConversation(Conversation $conversation): array
    {
        $topicQuery = $this->topicSearchQueryFromAssistantPrompt($conversation);

        if ($topicQuery === null) {
            return [];
        }

        return $this->splitTopicAlternatives($topicQuery);
    }

    /**
     * @return array<int, string>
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

    /**
     * @param  array<int, string>  $tokens
     * @return array<int, string>
     */
    private function expandTokensWithSynonyms(array $tokens): array
    {
        $expanded = $tokens;

        if (in_array('registration', $tokens, true) && ! in_array('admission', $expanded, true)) {
            $expanded[] = 'admission';
        }

        if (in_array('admission', $tokens, true) && ! in_array('registration', $expanded, true)) {
            $expanded[] = 'registration';
        }

        return array_values(array_unique($expanded));
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @param  array<int, string>  $tokens
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function rankResults($rows, string $query, array $tokens)
    {
        $queryLower = mb_strtolower($query);

        return $rows->sortByDesc(function ($row) use ($queryLower, $tokens): int {
            $title = mb_strtolower((string) $row->title);
            $body = mb_strtolower((string) $row->body);
            $score = 0;

            if (str_contains($title, $queryLower) || str_contains($body, $queryLower)) {
                $score += 100;
            }

            foreach ($tokens as $token) {
                if (str_contains($title, $token)) {
                    $score += 12;
                }

                if (str_contains($body, $token)) {
                    $score += 4;
                }

                if ($token === 'course' && str_contains($title, 'coure')) {
                    $score += 8;
                }
            }

            if (str_contains($queryLower, 'syllabus') && str_contains($title, 'syllabus')) {
                $score += 45;
            }

            if (str_contains($queryLower, 'detail') && str_contains($title, 'detail')) {
                $score += 30;
            }

            if (str_contains($queryLower, 'detail') && str_contains($title, 'completion')) {
                $score -= 25;
            }

            if (str_contains($queryLower, 'document') && str_contains($title, 'document')) {
                $score += 30;
            }

            if ((str_contains($queryLower, 'required') || str_contains($queryLower, 'registration'))
                && (str_contains($title, 'required') || str_contains($title, 'admission'))) {
                $score += 35;
            }

            if ((str_contains($queryLower, 'required') || str_contains($queryLower, 'registration'))
                && (str_contains($title, 'completion') || str_contains($body, 'upon course completion'))) {
                $score -= 45;
            }

            if (str_contains($queryLower, 'payment') && (str_contains($title, 'payment') || str_contains($body, 'payment'))) {
                $score += 40;
            }

            if (str_contains($queryLower, 'valid') && str_contains($title, 'valid')) {
                $score += 30;
            }

            if ((str_contains($queryLower, 'where') || str_contains($queryLower, 'location'))
                && (str_contains($title, 'location') || str_contains($title, 'where'))) {
                $score += 30;
            }

            if (str_contains($body, 'http://') || str_contains($body, 'https://')) {
                if (str_contains($queryLower, 'detail')
                    || str_contains($queryLower, 'pdf')
                    || str_contains($queryLower, 'syllabus')
                    || preg_match('/\b(broucher|brochure|brochur|borchure)\b/u', $queryLower)) {
                    $score += 20;
                }
            }

            if (preg_match('/\b(broucher|brochure|brochur|borchure)\b/u', $queryLower)) {
                if (str_contains($title, 'brochure') || str_contains($body, '.pdf')) {
                    $score += 40;
                }

                if (str_contains($title, 'completion') && ! str_contains($queryLower, 'document')) {
                    $score -= 25;
                }
            }

            if (preg_match('/\b(fee|fees|cost|price)\b/u', $queryLower) && str_contains($title, 'fee')) {
                $score += 50;
            }

            return $score;
        })->values();
    }

    private function cleanExcerpt(string $body): string
    {
        $body = preg_replace('/\n\nCategory: .+$/su', '', trim($body)) ?? trim($body);
        $body = preg_replace('/\n\nTags: .+$/su', '', $body) ?? $body;

        return mb_substr(trim($body), 0, (int) config('ai.knowledge_excerpt_chars', 480));
    }

    /**
     * @param  array<int, string>  $messageTokens
     */
    private function isShortFollowUp(string $query, array $messageTokens): bool
    {
        if (mb_strlen($query) <= 40) {
            return true;
        }

        return count($messageTokens) <= 2;
    }

    private function isAffirmationOnly(string $query): bool
    {
        return (bool) preg_match(
            '/^\s*(yes|yeah|yep|yup|ok|okay|sure|please|go\s+ahead|tell\s+me|continue)\s*[.!]?\s*$/i',
            trim($query),
        );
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
     * @return array<int, string>
     */
    private function topicTokensFromAssistantPrompt(Conversation $conversation): array
    {
        $topicQuery = $this->topicSearchQueryFromAssistantPrompt($conversation);

        if ($topicQuery !== null) {
            return $this->searchTokens($topicQuery);
        }

        $lastAssistant = $conversation->messages()
            ->where('role', MessageRole::Assistant->value)
            ->latest('id')
            ->value('body');

        if (! is_string($lastAssistant) || trim($lastAssistant) === '') {
            return [];
        }

        return $this->searchTokens($lastAssistant);
    }

    /**
     * @return array<int, string>
     */
    private function contextTokensFromConversation(Conversation $conversation, int $limit = 6): array
    {
        $recentText = $conversation->messages()
            ->whereIn('role', [MessageRole::Visitor->value, MessageRole::Assistant->value])
            ->orderByDesc('id')
            ->limit(6)
            ->pluck('body')
            ->filter(fn ($body) => is_string($body) && trim($body) !== '')
            ->implode(' ');

        if ($recentText === '') {
            return [];
        }

        return array_slice($this->searchTokens($recentText), 0, $limit);
    }

    /**
     * @return array<int, string>
     */
    private function searchTokens(string $query): array
    {
        $normalized = mb_strtolower($query);
        $parts = preg_split('/[\s,;|\/]+/', $normalized) ?: [];
        $tokens = [];

        foreach ($parts as $part) {
            $part = trim($part, "?.!\"'");

            if ($part === '' || mb_strlen($part) < 2) {
                continue;
            }

            if (in_array($part, self::STOP_WORDS, true)) {
                continue;
            }

            if (is_numeric($part)) {
                $tokens[$part] = $part;

                continue;
            }

            $tokens[$part] = $this->normalizeSearchToken($part);
        }

        return array_values($tokens);
    }

    private function normalizeSearchToken(string $token): string
    {
        return match ($token) {
            'broucher', 'brochur', 'brochure', 'borchure', 'brochuer' => 'brochure',
            'coure' => 'course',
            'doceuments', 'documets', 'docments' => 'documents',
            'eligibilty', 'eligiblity' => 'eligibility',
            'duraton', 'duartion' => 'duration',
            default => $token,
        };
    }

    /**
     * @param  array<int, string>  $tokens
     * @return array<int, string>
     */
    private function refineSearchTokens(string $query, array $tokens): array
    {
        $queryLower = mb_strtolower($query);

        if (preg_match('/\b(syllabus|brochure|prospectus|pdf)\b/u', $queryLower)) {
            $core = array_values(array_filter(
                $tokens,
                fn (string $token): bool => ! in_array($token, ['fee', 'fees', 'cost', 'price', 'eligibility'], true),
            ));

            if ($core !== []) {
                return $core;
            }
        }

        return $tokens;
    }

    /**
     * @param  array<int, string>  $tokens
     * @return array<int, string>
     */
    private function stripTopicFillerTokens(array $tokens): array
    {
        $semantic = array_values(array_filter(
            $tokens,
            fn (string $token): bool => ! in_array($token, self::TOPIC_FILLER_WORDS, true),
        ));

        return $semantic !== [] ? $semantic : $tokens;
    }

}
