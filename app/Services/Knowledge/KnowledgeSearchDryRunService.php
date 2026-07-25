<?php

namespace App\Services\Knowledge;

use App\Models\Tenant;
use App\Models\TenantSite;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic dry-run search diagnostics for tenant admins (P4D).
 * Creates no leads, conversations, messages, AI runs, or usage reservations.
 */
class KnowledgeSearchDryRunService
{
    public function __construct(
        private readonly QueryUnderstandingService $queryUnderstanding,
        private readonly KnowledgeAliasResolver $aliasResolver,
        private readonly PublishedKnowledgeSearchService $search,
        private readonly CounsellorSettingsService $counsellorSettings,
        private readonly StructuredFeeResolver $structuredFees,
        private readonly StructuredDocumentResolver $structuredDocuments,
        private readonly KnowledgeEvidenceComposer $evidenceComposer,
    ) {}

    /**
     * @param  array{
     *     tenant_site_id?: int|null,
     *     previous_entity?: ?string,
     *     previous_location?: ?string,
     *     language_style?: ?string
     * }  $options
     * @return array<string, mixed>
     */
    public function dryRun(Tenant $tenant, string $question, array $options = []): array
    {
        $beforeCounts = $this->mutationCounts($tenant);

        $siteId = isset($options['tenant_site_id']) && $options['tenant_site_id'] !== '' && $options['tenant_site_id'] !== null
            ? (int) $options['tenant_site_id']
            : null;
        if ($siteId !== null && ! $tenant->sites()->where('id', $siteId)->exists()) {
            $siteId = null;
        }

        $context = array_filter([
            'resolved_entity' => $options['previous_entity'] ?? null,
            'resolved_location' => $options['previous_location'] ?? null,
            'language_style' => $options['language_style'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        $aliasResult = $this->aliasResolver->resolve($tenant, $question, $siteId);
        $understanding = $this->queryUnderstanding->understand($question, $context, $aliasResult['hits']);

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

        $bundle = $this->search->searchWithUnderstanding($tenant, $question, 8, $siteId, null);
        $items = $bundle['items'];
        $byIntent = $bundle['by_intent'];
        $missing = $bundle['missing_intents'];
        $understanding = $bundle['understanding'];

        $structuredFeeSkipReason = null;
        $structuredFees = ['course' => null, 'fees' => [], 'course_id' => null, 'source' => 'none'];
        if ($this->queryUnderstanding->hasCourseFeeIntent($understanding->intents) && $understanding->resolvedEntity !== null) {
            $structuredFees = $this->structuredFees->resolveForUnderstanding($tenant, $understanding, $siteId);
            if (($structuredFees['fees'] ?? []) === []) {
                $structuredFeeSkipReason = 'no_published_fees';
            }
        } elseif ($this->queryUnderstanding->hasBookProductIntent($understanding->intents)) {
            $structuredFeeSkipReason = 'book_product_intent_override';
        } elseif (! in_array('fee', $understanding->intents, true)) {
            $structuredFeeSkipReason = 'no_fee_intent';
        } elseif ($understanding->resolvedEntity === null) {
            $structuredFeeSkipReason = 'no_resolved_entity';
        }

        $structuredDocuments = ['course' => null, 'documents' => [], 'store_link' => null, 'course_id' => null, 'source' => 'none'];
        $bookKnowledge = [];
        if ($this->queryUnderstanding->hasBookProductIntent($understanding->intents) && $understanding->resolvedEntity !== null) {
            $structuredDocuments = $this->structuredDocuments->resolveForUnderstanding($tenant, $understanding, $siteId);
            $bookKnowledge = array_values(array_filter(
                array_merge(
                    $byIntent['book_purchase'] ?? [],
                    $byIntent['book_price'] ?? [],
                    $items,
                ),
                static function (array $hit): bool {
                    $blob = mb_strtolower(trim(((string) ($hit['title'] ?? '')).' '.((string) ($hit['excerpt'] ?? ''))));

                    return (bool) preg_match('/\b(book|handbook|manual|shop|store|buy|order|essential drugs)\b/u', $blob);
                },
            ));
        }

        $candidates = [];
        foreach ($items as $item) {
            $candidates[] = [
                'uuid' => $item['uuid'] ?? null,
                'title' => $item['title'] ?? null,
                'score' => $item['score'] ?? 0,
                'matched_intent' => $item['matched_intent'] ?? null,
                'score_reasons' => $this->scoreReasons($item, $understanding),
                'accepted' => true,
                'rejection_reason' => null,
            ];
        }

        $evidence = [];
        foreach (($understanding->intents !== [] ? $understanding->intents : ['overview']) as $intent) {
            $evidence[$intent] = array_map(
                static fn (array $hit): array => [
                    'uuid' => $hit['uuid'] ?? null,
                    'title' => $hit['title'] ?? null,
                    'score' => $hit['score'] ?? 0,
                ],
                $byIntent[$intent] ?? [],
            );
        }

        $hasBookAnswer = ($structuredDocuments['store_link'] ?? null) !== null || $bookKnowledge !== [];
        $hasFeeAnswer = ($structuredFees['fees'] ?? []) !== [];
        $structuredResolverSelected = $hasBookAnswer
            ? 'structured_document'
            : ($hasFeeAnswer ? 'structured_fee' : 'none');

        $responseType = $hasBookAnswer || $hasFeeAnswer
            ? 'knowledge_answer'
            : $this->proposeResponseType($understanding, $aliasResult, $items, $missing);

        if ($hasBookAnswer) {
            $bookIntent = in_array('book_price', $understanding->intents, true) ? 'book_price' : 'book_purchase';
            $answerPreview = $this->evidenceComposer->composeBookAnswer(
                $bookIntent,
                (string) ($structuredDocuments['course']?->short_name
                    ?: $structuredDocuments['course']?->name
                    ?: $understanding->resolvedEntity),
                is_array($structuredDocuments['store_link'] ?? null) ? $structuredDocuments['store_link'] : null,
                $bookKnowledge,
                $understanding->languageStyle,
            );
        } elseif ($hasFeeAnswer) {
            $answerPreview = $this->evidenceComposer->composeFeeAnswer(
                (string) ($structuredFees['course']?->short_name
                    ?: $structuredFees['course']?->name
                    ?: $understanding->resolvedEntity),
                $structuredFees['fees'],
                $understanding->languageStyle,
            );
        } else {
            $answerPreview = $this->previewAnswer($responseType, $items, $understanding, $tenant, $siteId);
        }

        $site = $siteId !== null ? TenantSite::query()->where('tenant_id', $tenant->id)->where('id', $siteId)->first() : null;
        $settings = $this->counsellorSettings->effective($tenant, $site);
        $progressiveEnabled = (bool) ($settings['progressive_qualification']['enabled'] ?? true);
        $wouldActivate = $progressiveEnabled && in_array($responseType, ['knowledge_answer', 'partial_answer'], true);
        $required = array_values(array_map(
            'strval',
            (array) ($settings['progressive_qualification']['required_fields'] ?? ['full_name', 'mobile']),
        ));
        $nextField = $wouldActivate ? ($required[0] ?? 'full_name') : null;

        $afterCounts = $this->mutationCounts($tenant);
        $writes = [];
        foreach ($beforeCounts as $table => $count) {
            if (($afterCounts[$table] ?? 0) !== $count) {
                $writes[$table] = [$count, $afterCounts[$table]];
            }
        }

        $canonicalCourse = $structuredDocuments['course']?->name
            ?? $structuredFees['course']?->name
            ?? $understanding->resolvedEntity;

        return [
            'original_query' => $question,
            'normalised_query' => $understanding->normalisedMessage,
            'meaningful_tokens' => $understanding->meaningfulTokens,
            'language_style' => $understanding->languageStyle,
            'detected_intents' => $understanding->intents,
            'detected_intent' => $understanding->intents[0] ?? null,
            'alias_resolution' => [
                'status' => $aliasResult['status'],
                'hits' => $aliasResult['hits'],
            ],
            'resolved_entity' => $understanding->resolvedEntity,
            'explicit_course' => $understanding->entityResolvedFromMessage,
            'canonical_course' => $canonicalCourse,
            'resolved_course_id' => $understanding->resolvedCourseId
                ?? $structuredDocuments['course_id']
                ?? $structuredFees['course_id'],
            'alias_used' => $aliasResult['hits'][0]['alias'] ?? null,
            'structured_resolver_selected' => $structuredResolverSelected,
            'structured_fee_resolver_skipped_reason' => $structuredFeeSkipReason,
            'structured_fees' => $structuredFees['fees'],
            'fee_source' => $structuredFees['source'],
            'document_store_link_result' => $structuredDocuments['store_link'],
            'book_knowledge_result' => array_map(
                static fn (array $hit): array => [
                    'uuid' => $hit['uuid'] ?? null,
                    'title' => $hit['title'] ?? null,
                    'score' => $hit['score'] ?? 0,
                ],
                array_slice($bookKnowledge, 0, 5),
            ),
            'publication_status' => collect($structuredFees['fees'])->pluck('status')->unique()->values()->all(),
            'tenant' => ['id' => $tenant->id, 'uuid' => $tenant->uuid, 'name' => $tenant->name, 'external_code' => $tenant->external_code ?? null],
            'site' => $site ? ['id' => $site->id, 'uuid' => $site->uuid, 'name' => $site->name] : null,
            'ambiguity_state' => $understanding->ambiguityStatus ?? $aliasResult['status'],
            'resolved_location' => $understanding->detectedLocation,
            'active_conversation_context' => $context,
            'intent_subqueries' => $this->intentSubqueries($understanding),
            'candidates' => $candidates,
            'rejected' => [],
            'evidence_by_intent' => $evidence,
            'missing_requested_intents' => $missing,
            'proposed_response_type' => $responseType,
            'answer_preview' => $answerPreview,
            'fallback_counter_effect' => in_array($responseType, ['fallback', 'clarification', 'handoff_offer'], true),
            'progressive_lead_would_activate' => $wouldActivate,
            'next_lead_field' => $nextField,
            'next_missing_lead_field' => $nextField,
            'location_already_present' => false,
            'location_source' => null,
            'lead_complete' => false,
            'resolved_visitor_name' => null,
            'name_source' => null,
            'resolved_mobile' => null,
            'mobile_source' => null,
            'resolved_city' => null,
            'city_source' => null,
            'handoff_eligible' => false,
            'handoff_requested' => false,
            'restored_session' => false,
            'conversation_restarted' => false,
            'database_writes_detected' => $writes,
            'secrets_redacted' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private function scoreReasons(array $item, KnowledgeQueryUnderstanding $understanding): array
    {
        $reasons = [];
        $title = mb_strtolower((string) ($item['title'] ?? ''));
        $excerpt = mb_strtolower((string) ($item['excerpt'] ?? ''));
        $entity = mb_strtolower((string) ($understanding->resolvedEntity ?? ''));

        if ($entity !== '' && (str_contains($title, $entity) || str_contains($excerpt, $entity))) {
            $reasons[] = 'entity_match';
        }
        if (! empty($item['matched_intent'])) {
            $reasons[] = 'intent:'.$item['matched_intent'];
        }
        foreach ($understanding->meaningfulTokens as $token) {
            $token = mb_strtolower((string) $token);
            if ($token !== '' && (str_contains($title, $token) || str_contains($excerpt, $token))) {
                $reasons[] = 'token:'.$token;
            }
        }
        $reasons[] = 'score:'.(string) ($item['score'] ?? 0);

        return array_values(array_unique($reasons));
    }

    /**
     * @return list<array{intent: string, subquery: string}>
     */
    private function intentSubqueries(KnowledgeQueryUnderstanding $understanding): array
    {
        $entity = trim((string) ($understanding->resolvedEntity ?? ''));
        $out = [];
        foreach ($understanding->intents !== [] ? $understanding->intents : ['overview'] as $intent) {
            $out[] = [
                'intent' => $intent,
                'subquery' => trim($entity.' '.$intent.' '.$understanding->normalisedMessage),
            ];
        }

        return $out;
    }

    /**
     * @param  array{status: string, hits: list<array<string, mixed>>}  $aliasResult
     * @param  array<int, array<string, mixed>>  $items
     * @param  list<string>  $missing
     */
    private function proposeResponseType(
        KnowledgeQueryUnderstanding $understanding,
        array $aliasResult,
        array $items,
        array $missing,
    ): string {
        if (($understanding->ambiguityStatus ?? null) === 'ambiguous' || $aliasResult['status'] === 'ambiguous') {
            return 'clarification';
        }
        if ($items === []) {
            return 'fallback';
        }
        if ($missing !== [] && $items !== []) {
            return 'partial_answer';
        }
        if ($understanding->missingClarification === 'location' || $understanding->missingClarification === 'course') {
            return 'clarification';
        }

        return 'knowledge_answer';
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function previewAnswer(
        string $responseType,
        array $items,
        KnowledgeQueryUnderstanding $understanding,
        Tenant $tenant,
        ?int $siteId,
    ): string {
        if ($responseType === 'clarification') {
            return 'Clarification would be asked (ambiguous course/entity or missing context).';
        }
        if ($responseType === 'fallback') {
            $site = $siteId !== null
                ? TenantSite::query()->where('tenant_id', $tenant->id)->where('id', $siteId)->first()
                : null;
            $contact = $this->counsellorSettings->publicContactPayload($tenant, $site);

            return 'Fallback / contact offer would be used'
                .(filled($contact['email'] ?? null) ? ' (email channel available)' : '')
                .'.';
        }
        if ($responseType === 'handoff_offer') {
            return 'Handoff / human help would be offered.';
        }

        $parts = [];
        foreach (array_slice($items, 0, 3) as $item) {
            $parts[] = trim((string) ($item['title'] ?? '')).': '.trim((string) ($item['excerpt'] ?? ''));
        }

        $preview = implode("\n\n", array_filter($parts));
        if ($responseType === 'partial_answer') {
            $preview = "Partial answer based on available evidence:\n".$preview;
        }

        return mb_substr($preview, 0, 1200);
    }

    /**
     * @return array<string, int>
     */
    private function mutationCounts(Tenant $tenant): array
    {
        return [
            'leads' => (int) DB::table('leads')->where('tenant_id', $tenant->id)->count(),
            'conversations' => (int) DB::table('conversations')->where('tenant_id', $tenant->id)->count(),
            'messages' => (int) DB::table('messages')
                ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
                ->where('conversations.tenant_id', $tenant->id)
                ->count(),
            'ai_runs' => (int) (DB::getSchemaBuilder()->hasTable('ai_runs')
                ? DB::table('ai_runs')->where('tenant_id', $tenant->id)->count()
                : 0),
            'knowledge_aliases' => (int) DB::table('knowledge_aliases')->where('tenant_id', $tenant->id)->count(),
            'knowledge_items' => (int) DB::table('knowledge_items')->where('tenant_id', $tenant->id)->count(),
        ];
    }
}
