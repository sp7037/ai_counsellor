<?php

namespace App\Contracts\Knowledge;

use App\Models\Conversation;
use App\Models\Tenant;

interface KnowledgeRetrievalContract
{
    /**
     * Retrieve published knowledge for a tenant. Module 5 may extend with AI ranking.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchPublished(
        Tenant $tenant,
        string $query,
        int $limit = 10,
        ?int $tenantSiteId = null,
        ?Conversation $conversation = null,
    ): array;

    /**
     * Ranked multi-intent retrieval with query understanding metadata.
     *
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     understanding: \App\Services\Knowledge\KnowledgeQueryUnderstanding,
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
    ): array;
}
