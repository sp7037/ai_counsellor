<?php

namespace App\Services\Knowledge;

use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Models\KnowledgeAlias;
use App\Models\KnowledgeItem;
use App\Models\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only knowledge diagnostics shared by admin UI, export, and ai:knowledge-audit.
 */
class KnowledgeDiagnosticsService
{
    public const FALLBACK_TYPES = [
        'knowledge_fallback',
        'clarification',
        'provider_unavailable',
        'handoff_offer',
    ];

    public const SHORT_ANSWER_CHARS = 40;

    public const STALE_DAYS = 180;

    /**
     * @param  array{
     *     keyword?: string,
     *     type?: string,
     *     status?: string,
     *     tenant_site_id?: int|null,
     *     locale?: string,
     *     category?: string,
     *     has_aliases?: string,
     *     has_health_issues?: bool|string,
     *     updated_from?: string,
     *     updated_to?: string,
     *     unanswered_relevant?: bool|string,
     *     per_page?: int
     * }  $filters
     */
    public function inventory(Tenant $tenant, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(5, min(100, (int) ($filters['per_page'] ?? 20)));

        $query = KnowledgeItem::query()
            ->where('knowledge_items.tenant_id', $tenant->id)
            ->with(['site:id,uuid,name', 'currentVersion:id,version_number,title,body,created_at'])
            ->withCount(['aliases as aliases_count'])
            ->leftJoin('knowledge_versions as kv', 'kv.id', '=', 'knowledge_items.current_version_id')
            ->select('knowledge_items.*');

        $this->applyInventoryFilters($query, $tenant, $filters);

        return $query
            ->orderByDesc('knowledge_items.updated_at')
            ->paginate($perPage)
            ->through(function (KnowledgeItem $item) use ($tenant): array {
                $warnings = $this->itemHealthWarnings($item, $tenant);

                return [
                    'uuid' => $item->uuid,
                    'title' => $item->currentVersion?->title ?: ($item->draft_title ?: $item->title),
                    'type' => $item->type?->value ?? (string) $item->type,
                    'category' => $item->type?->label() ?? (string) $item->type,
                    'tenant_site_id' => $item->tenant_site_id,
                    'site_name' => $item->site?->name,
                    'status' => $item->status?->value ?? (string) $item->status,
                    'locale' => $item->locale,
                    'published_version' => $item->currentVersion?->version_number,
                    'aliases_count' => (int) ($item->aliases_count ?? 0),
                    'updated_at' => optional($item->updated_at)?->toIso8601String(),
                    'published_at' => optional($item->published_at)?->toIso8601String(),
                    'source' => $item->course_id || $item->service_id || $item->institution_id || $item->location_id
                        ? 'catalogue'
                        : 'manual',
                    'health_warnings' => $warnings,
                    'has_health_issues' => $warnings !== [],
                ];
            });
    }

    /**
     * @return array<string, mixed>
     */
    public function healthReport(Tenant $tenant, ?int $tenantSiteId = null): array
    {
        $items = KnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->when($tenantSiteId !== null, function (Builder $q) use ($tenantSiteId): void {
                $q->where(function (Builder $inner) use ($tenantSiteId): void {
                    $inner->whereNull('tenant_site_id')->orWhere('tenant_site_id', $tenantSiteId);
                });
            })
            ->with(['currentVersion', 'aliases'])
            ->withCount('aliases')
            ->get();

        $published = $items->filter(fn (KnowledgeItem $i) => ($i->status?->value ?? $i->status) === KnowledgeItemStatus::Published->value);
        $draft = $items->filter(fn (KnowledgeItem $i) => ($i->status?->value ?? $i->status) === KnowledgeItemStatus::Draft->value);
        $archived = $items->filter(fn (KnowledgeItem $i) => ($i->status?->value ?? $i->status) === KnowledgeItemStatus::Archived->value);

        $withoutAliases = $published->filter(fn (KnowledgeItem $i) => (int) $i->aliases_count === 0);
        $thinAnswers = $published->filter(function (KnowledgeItem $i): bool {
            $body = trim((string) ($i->currentVersion?->body ?? $i->draft_body ?? ''));

            return $body === '' || mb_strlen($body) < self::SHORT_ANSWER_CHARS;
        });
        $missingVersion = $published->filter(fn (KnowledgeItem $i) => $i->current_version_id === null);
        $stale = $published->filter(function (KnowledgeItem $i): bool {
            $at = $i->updated_at ?? $i->published_at;

            return $at !== null && $at->lt(now()->subDays(self::STALE_DAYS));
        });

        $duplicateQuestions = $this->duplicateCanonicalQuestions($published);
        $aliasIssues = $this->aliasHealth($tenant, $tenantSiteId);
        $conflicts = $this->detectConflicts($published);
        $unanswered = $this->unansweredMetrics($tenant, $tenantSiteId);
        $fallback = $this->fallbackMetrics($tenant, $tenantSiteId);
        $requested = $this->mostRequestedSignals($tenant, $tenantSiteId);

        return [
            'total_published' => $published->count(),
            'draft_records' => $draft->count(),
            'archived_records' => $archived->count(),
            'without_aliases' => $withoutAliases->count(),
            'thin_or_empty_answers' => $thinAnswers->count(),
            'duplicate_canonical_questions' => count($duplicateQuestions),
            'duplicate_normalised_aliases' => $aliasIssues['duplicate_normalised'],
            'ambiguous_aliases' => $aliasIssues['ambiguous'],
            'missing_published_version' => $missingVersion->count(),
            'stale_records' => $stale->count(),
            'missing_source_reference' => $published->filter(fn (KnowledgeItem $i) => $i->course_id === null
                && $i->service_id === null
                && $i->institution_id === null
                && $i->location_id === null)->count(),
            'conflicts' => $conflicts,
            'unanswered_question_count' => $unanswered['count'],
            'fallback_frequency' => $fallback,
            'fallback_despite_possible_matches' => $unanswered['despite_possible_matches'],
            'most_requested_entities' => $requested['entities'],
            'most_requested_intents' => $requested['intents'],
            'most_requested_locations' => $requested['locations'],
            'severity' => [
                'without_aliases' => $withoutAliases->take(25)->map(fn (KnowledgeItem $i) => [
                    'uuid' => $i->uuid,
                    'title' => $i->currentVersion?->title ?: $i->title,
                    'severity' => 'warning',
                ])->values()->all(),
                'thin_answers' => $thinAnswers->take(25)->map(fn (KnowledgeItem $i) => [
                    'uuid' => $i->uuid,
                    'title' => $i->currentVersion?->title ?: $i->title,
                    'severity' => 'warning',
                ])->values()->all(),
                'duplicate_questions' => $duplicateQuestions,
                'alias_issues' => $aliasIssues['samples'],
                'conflicts' => $conflicts['samples'],
            ],
        ];
    }

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function unansweredQuestions(Tenant $tenant, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(5, min(100, (int) ($filters['per_page'] ?? 20)));
        $siteId = isset($filters['tenant_site_id']) && $filters['tenant_site_id'] !== ''
            ? (int) $filters['tenant_site_id']
            : null;
        $reviewStatus = (string) ($filters['review_status'] ?? '');

        $typeExpr = $this->jsonTypeExpression('assistant.metadata');

        $query = DB::table('messages as assistant')
            ->join('conversations as c', 'c.id', '=', 'assistant.conversation_id')
            ->join('messages as visitor', function ($join): void {
                $join->on('visitor.conversation_id', '=', 'assistant.conversation_id')
                    ->where('visitor.role', '=', 'visitor')
                    ->whereColumn('visitor.id', '<', 'assistant.id');
            })
            ->where('c.tenant_id', $tenant->id)
            ->where('assistant.role', 'assistant')
            ->whereIn(DB::raw($typeExpr), self::FALLBACK_TYPES)
            ->when($siteId !== null, fn ($q) => $q->where('c.tenant_site_id', $siteId))
            ->select([
                'assistant.id as assistant_message_id',
                'assistant.uuid as assistant_uuid',
                'assistant.metadata as assistant_metadata',
                'assistant.created_at as answered_at',
                'visitor.id as visitor_message_id',
                'visitor.uuid as visitor_uuid',
                'visitor.body as visitor_body',
                'visitor.metadata as visitor_metadata',
                'c.uuid as conversation_uuid',
                'c.tenant_site_id',
            ])
            ->orderByDesc('assistant.created_at');

        // Deduplicate to latest visitor message before each assistant fallback via subquery grouping in PHP after page.
        $rows = $query->paginate($perPage * 3);

        $seen = [];
        $mapped = [];
        foreach ($rows->items() as $row) {
            $key = (string) $row->assistant_message_id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $assistantMeta = $this->decodeJson($row->assistant_metadata);
            $visitorMeta = $this->decodeJson($row->visitor_metadata);
            $review = is_array($assistantMeta['knowledge_review'] ?? null) ? $assistantMeta['knowledge_review'] : [];
            $status = (string) ($review['status'] ?? 'pending');

            if ($reviewStatus !== '' && $status !== $reviewStatus) {
                continue;
            }

            $question = (string) ($row->visitor_body ?? '');
            $normalised = app(KnowledgeAliasResolver::class)->normalizeAlias($question);
            $possibleMatches = $this->possibleKnowledgeMatches($tenant, $question, $siteId);

            $mapped[] = [
                'assistant_message_uuid' => $row->assistant_uuid,
                'conversation_ref' => $this->maskConversationRef((string) $row->conversation_uuid),
                'conversation_uuid' => $row->conversation_uuid,
                'answered_at' => $row->answered_at,
                'tenant_site_id' => $row->tenant_site_id,
                'original_question' => $question,
                'normalised_question' => $normalised,
                'language_style' => $visitorMeta['language_style'] ?? $assistantMeta['language_style'] ?? null,
                'detected_intents' => $assistantMeta['intents'] ?? $visitorMeta['intents'] ?? [],
                'resolved_entity' => $assistantMeta['resolved_entity'] ?? null,
                'resolved_location' => $assistantMeta['resolved_location'] ?? null,
                'assistant_response_type' => $assistantMeta['type'] ?? null,
                'fallback_stage' => $assistantMeta['fallback_stage'] ?? $assistantMeta['type'] ?? null,
                'similar_question_count' => $this->similarQuestionCount($tenant, $normalised, $siteId),
                'possible_knowledge_matches' => $possibleMatches,
                'review_status' => $status,
            ];

            if (count($mapped) >= $perPage) {
                break;
            }
        }

        return new \Illuminate\Pagination\LengthAwarePaginator(
            $mapped,
            $rows->total(),
            $perPage,
            $rows->currentPage(),
            ['path' => request()->url(), 'query' => request()->query()],
        );
    }

    /**
     * Dataset rows for export (tenant-scoped, no secrets).
     *
     * @return array{
     *     knowledge_records: list<array<string, mixed>>,
     *     knowledge_aliases: list<array<string, mixed>>,
     *     knowledge_sources: list<array<string, mixed>>,
     *     knowledge_quality_issues: list<array<string, mixed>>,
     *     unanswered_questions: list<array<string, mixed>>,
     *     fallback_summary: list<array<string, mixed>>
     * }
     */
    public function exportDatasets(Tenant $tenant, ?int $tenantSiteId = null): array
    {
        $records = DB::table('knowledge_items as ki')
            ->leftJoin('knowledge_versions as kv', 'kv.id', '=', 'ki.current_version_id')
            ->leftJoin('tenant_sites as ts', 'ts.id', '=', 'ki.tenant_site_id')
            ->where('ki.tenant_id', $tenant->id)
            ->when($tenantSiteId !== null, function ($q) use ($tenantSiteId): void {
                $q->where(function ($w) use ($tenantSiteId): void {
                    $w->whereNull('ki.tenant_site_id')->orWhere('ki.tenant_site_id', $tenantSiteId);
                });
            })
            ->orderBy('ki.type')
            ->orderBy('kv.title')
            ->get([
                'ki.id', 'ki.uuid', 'ki.tenant_site_id', 'ts.name as site_name', 'ki.type', 'ki.status', 'ki.locale',
                'kv.title', 'kv.body', 'kv.version_number', 'ki.published_at', 'ki.updated_at',
                'ki.course_id', 'ki.service_id', 'ki.institution_id', 'ki.location_id',
            ]);

        $aliases = KnowledgeAlias::query()
            ->where('tenant_id', $tenant->id)
            ->when($tenantSiteId !== null, function (Builder $q) use ($tenantSiteId): void {
                $q->where(function (Builder $inner) use ($tenantSiteId): void {
                    $inner->whereNull('tenant_site_id')->orWhere('tenant_site_id', $tenantSiteId);
                });
            })
            ->with('knowledgeItem:id,uuid')
            ->orderBy('alias')
            ->get();

        $aliasesByItemId = $aliases->groupBy('knowledge_item_id');

        $knowledgeRows = [];
        foreach ($records as $row) {
            $linkedAliases = ($aliasesByItemId->get($row->id) ?? collect())->pluck('alias')->implode(' | ');

            $knowledgeRows[] = [
                'uuid' => $row->uuid,
                'site' => $row->site_name,
                'tenant_site_id' => $row->tenant_site_id,
                'type' => $row->type,
                'category' => $row->type,
                'status' => $row->status,
                'locale' => $row->locale,
                'title' => $row->title,
                'body' => $row->body,
                'aliases' => $linkedAliases,
                'current_version' => $row->version_number,
                'source' => $row->course_id || $row->service_id || $row->institution_id || $row->location_id ? 'catalogue' : 'manual',
                'published_at' => $row->published_at,
                'updated_at' => $row->updated_at,
            ];
        }

        $aliasRows = $aliases->map(fn (KnowledgeAlias $a) => [
            'uuid' => $a->uuid,
            'tenant_site_id' => $a->tenant_site_id,
            'knowledge_item_uuid' => $a->knowledgeItem?->uuid,
            'canonical_label' => $a->canonical_label,
            'alias' => $a->alias,
            'alias_normalized' => $a->alias_normalized,
            'locale' => $a->locale,
            'status' => $a->status,
            'priority' => $a->priority,
        ])->values()->all();

        $sources = [];
        if (DB::getSchemaBuilder()->hasTable('documents')) {
            $sources = DB::table('documents as d')
                ->leftJoin('knowledge_items as ki', 'ki.id', '=', 'd.knowledge_item_id')
                ->where('d.tenant_id', $tenant->id)
                ->get(['d.uuid', 'd.display_name', 'd.mime_type', 'd.status', 'ki.uuid as knowledge_item_uuid', 'd.created_at'])
                ->map(fn ($d) => [
                    'uuid' => $d->uuid,
                    'display_name' => $d->display_name,
                    'mime_type' => $d->mime_type,
                    'status' => $d->status,
                    'knowledge_item_uuid' => $d->knowledge_item_uuid,
                    'created_at' => $d->created_at,
                ])->all();
        }

        $health = $this->healthReport($tenant, $tenantSiteId);
        $quality = [];
        foreach ($health['severity']['without_aliases'] as $issue) {
            $quality[] = ['kind' => 'missing_aliases', 'severity' => 'warning', 'uuid' => $issue['uuid'], 'title' => $issue['title']];
        }
        foreach ($health['severity']['thin_answers'] as $issue) {
            $quality[] = ['kind' => 'thin_answer', 'severity' => 'warning', 'uuid' => $issue['uuid'], 'title' => $issue['title']];
        }
        foreach ($health['severity']['duplicate_questions'] as $issue) {
            $quality[] = ['kind' => 'likely_duplicate', 'severity' => $issue['severity'], 'uuid' => null, 'title' => $issue['title']];
        }
        foreach ($health['severity']['conflicts'] as $issue) {
            $quality[] = [
                'kind' => 'possible_conflict',
                'severity' => $issue['severity'],
                'uuid' => null,
                'title' => $issue['summary'] ?? '',
            ];
        }

        $unansweredPage = $this->unansweredQuestions($tenant, [
            'tenant_site_id' => $tenantSiteId,
            'per_page' => 500,
        ]);
        $unansweredRows = collect($unansweredPage->items())->map(fn (array $row) => [
            'conversation_ref' => $row['conversation_ref'],
            'answered_at' => $row['answered_at'],
            'tenant_site_id' => $row['tenant_site_id'],
            'original_question' => $row['original_question'],
            'normalised_question' => $row['normalised_question'],
            'assistant_response_type' => $row['assistant_response_type'],
            'review_status' => $row['review_status'],
        ])->all();

        $fallbackRows = [];
        foreach ($health['fallback_frequency'] as $type => $count) {
            $fallbackRows[] = ['response_type' => $type, 'count' => $count];
        }

        unset($aliasesByItemId);

        return [
            'knowledge_records' => $knowledgeRows,
            'knowledge_aliases' => $aliasRows,
            'knowledge_sources' => $sources,
            'knowledge_quality_issues' => $quality,
            'unanswered_questions' => $unansweredRows,
            'fallback_summary' => $fallbackRows,
        ];
    }

    /**
     * @return list<string>
     */
    public function itemHealthWarnings(KnowledgeItem $item, Tenant $tenant): array
    {
        $warnings = [];
        $status = $item->status?->value ?? (string) $item->status;

        if ($status === KnowledgeItemStatus::Published->value && $item->current_version_id === null) {
            $warnings[] = 'missing_published_version';
        }

        $body = trim((string) ($item->currentVersion?->body ?? $item->draft_body ?? ''));
        if ($status === KnowledgeItemStatus::Published->value && ($body === '' || mb_strlen($body) < self::SHORT_ANSWER_CHARS)) {
            $warnings[] = 'thin_answer';
        }

        $aliasCount = array_key_exists('aliases_count', $item->getAttributes()) || isset($item->aliases_count)
            ? (int) $item->aliases_count
            : $item->aliases()->count();
        if ($status === KnowledgeItemStatus::Published->value && $aliasCount === 0) {
            $warnings[] = 'missing_aliases';
        }

        if ($item->updated_at && $item->updated_at->lt(now()->subDays(self::STALE_DAYS))) {
            $warnings[] = 'stale';
        }

        return $warnings;
    }

    private function applyInventoryFilters(Builder $query, Tenant $tenant, array $filters): void
    {
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $keyword).'%';
            $query->where(function (Builder $inner) use ($like): void {
                $inner->where('kv.title', 'like', $like)
                    ->orWhere('kv.body', 'like', $like)
                    ->orWhere('knowledge_items.title', 'like', $like)
                    ->orWhere('knowledge_items.draft_title', 'like', $like)
                    ->orWhere('knowledge_items.draft_body', 'like', $like);
            });
        }

        if (($filters['type'] ?? '') !== '') {
            $query->where('knowledge_items.type', $filters['type']);
        }

        if (($filters['status'] ?? '') !== '') {
            $query->where('knowledge_items.status', $filters['status']);
        } elseif (($filters['published_state'] ?? '') === 'published') {
            $query->where('knowledge_items.status', KnowledgeItemStatus::Published->value);
        } elseif (($filters['published_state'] ?? '') === 'draft') {
            $query->where('knowledge_items.status', KnowledgeItemStatus::Draft->value);
        } elseif (($filters['published_state'] ?? '') === 'archived') {
            $query->where('knowledge_items.status', KnowledgeItemStatus::Archived->value);
        }

        if (array_key_exists('tenant_site_id', $filters) && $filters['tenant_site_id'] !== '' && $filters['tenant_site_id'] !== null) {
            $siteId = (int) $filters['tenant_site_id'];
            $owns = $tenant->sites()->where('id', $siteId)->exists();
            if ($owns) {
                $query->where(function (Builder $inner) use ($siteId): void {
                    $inner->whereNull('knowledge_items.tenant_site_id')
                        ->orWhere('knowledge_items.tenant_site_id', $siteId);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (($filters['locale'] ?? '') !== '') {
            $query->where('knowledge_items.locale', $filters['locale']);
        }

        if (($filters['category'] ?? '') !== '') {
            $query->where('knowledge_items.type', $filters['category']);
        }

        if (($filters['has_aliases'] ?? '') === 'yes') {
            $query->has('aliases');
        } elseif (($filters['has_aliases'] ?? '') === 'no') {
            $query->doesntHave('aliases');
        }

        if (filter_var($filters['has_health_issues'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where(function (Builder $inner): void {
                $inner->where(function (Builder $q): void {
                    $q->where('knowledge_items.status', KnowledgeItemStatus::Published->value)
                        ->whereDoesntHave('aliases');
                })->orWhere(function (Builder $q): void {
                    $q->where('knowledge_items.status', KnowledgeItemStatus::Published->value)
                        ->whereNull('knowledge_items.current_version_id');
                })->orWhere(function (Builder $q): void {
                    $q->where('knowledge_items.status', KnowledgeItemStatus::Published->value)
                        ->where(function (Builder $b): void {
                            $b->whereNull('kv.body')
                                ->orWhereRaw('LENGTH(TRIM(kv.body)) < ?', [self::SHORT_ANSWER_CHARS]);
                        });
                });
            });
        }

        if (($filters['updated_from'] ?? '') !== '') {
            $query->whereDate('knowledge_items.updated_at', '>=', $filters['updated_from']);
        }
        if (($filters['updated_to'] ?? '') !== '') {
            $query->whereDate('knowledge_items.updated_at', '<=', $filters['updated_to']);
        }
    }

    /**
     * @param  Collection<int, KnowledgeItem>  $published
     * @return list<array<string, mixed>>
     */
    private function duplicateCanonicalQuestions(Collection $published): array
    {
        $resolver = app(KnowledgeAliasResolver::class);
        $groups = [];
        foreach ($published as $item) {
            $title = trim((string) ($item->currentVersion?->title ?? $item->title ?? ''));
            if ($title === '') {
                continue;
            }
            $key = $resolver->normalizeAlias($title);
            $groups[$key][] = $item;
        }

        $out = [];
        foreach ($groups as $key => $group) {
            if (count($group) < 2) {
                continue;
            }
            $out[] = [
                'severity' => 'likely_duplicate',
                'title' => $group[0]->currentVersion?->title ?: $group[0]->title,
                'normalised' => $key,
                'uuids' => collect($group)->pluck('uuid')->all(),
            ];
        }

        return $out;
    }

    /**
     * @return array{duplicate_normalised: int, ambiguous: int, samples: list<array<string, mixed>>}
     */
    private function aliasHealth(Tenant $tenant, ?int $tenantSiteId): array
    {
        $aliases = KnowledgeAlias::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', KnowledgeAlias::STATUS_ACTIVE)
            ->when($tenantSiteId !== null, function (Builder $q) use ($tenantSiteId): void {
                $q->where(function (Builder $inner) use ($tenantSiteId): void {
                    $inner->whereNull('tenant_site_id')->orWhere('tenant_site_id', $tenantSiteId);
                });
            })
            ->get();

        $byNorm = $aliases->groupBy('alias_normalized');
        $duplicate = 0;
        $ambiguous = 0;
        $samples = [];

        foreach ($byNorm as $norm => $group) {
            if ($norm === '' || $group->count() < 2) {
                continue;
            }
            $canonicals = $group->pluck('canonical_label')->unique()->values();
            if ($canonicals->count() === 1) {
                $duplicate++;
                $samples[] = [
                    'severity' => 'likely_duplicate',
                    'alias_normalized' => $norm,
                    'canonical_labels' => $canonicals->all(),
                ];
            } else {
                $ambiguous++;
                $samples[] = [
                    'severity' => 'possible_conflict',
                    'alias_normalized' => $norm,
                    'canonical_labels' => $canonicals->all(),
                ];
            }
        }

        return [
            'duplicate_normalised' => $duplicate,
            'ambiguous' => $ambiguous,
            'samples' => array_slice($samples, 0, 40),
        ];
    }

    /**
     * Conflict detection requires shared entity + field type + incompatible values.
     *
     * @param  Collection<int, KnowledgeItem>  $published
     * @return array{fee: int, duration: int, delivery_mode: int, location: int, samples: list<array<string, mixed>>}
     */
    private function detectConflicts(Collection $published): array
    {
        $buckets = [
            'fee' => [],
            'duration' => [],
            'delivery_mode' => [],
            'location' => [],
        ];
        $samples = [];

        foreach ($published as $item) {
            $title = (string) ($item->currentVersion?->title ?? '');
            $body = (string) ($item->currentVersion?->body ?? '');
            $text = $title.' '.$body;
            $entity = $this->guessEntityKey($title);
            if ($entity === null) {
                continue;
            }

            if (preg_match('/\b(?:fee|fees|INR|rs\.?)\b/iu', $text) && preg_match('/(?:INR|Rs\.?|₹)?\s*([0-9]{3,}(?:,[0-9]{3})*)/u', $text, $m)) {
                $buckets['fee'][$entity][] = ['value' => preg_replace('/\D+/', '', $m[1]), 'uuid' => $item->uuid, 'title' => $title];
            }
            if (preg_match('/\b(\d+)\s*(?:months?|years?|weeks?)\b/iu', $text, $m)) {
                $buckets['duration'][$entity][] = ['value' => strtolower($m[0]), 'uuid' => $item->uuid, 'title' => $title];
            }
            if (preg_match('/\b(online|offline|hybrid|classroom|distance)\b/iu', $text, $m)) {
                $buckets['delivery_mode'][$entity][] = ['value' => strtolower($m[1]), 'uuid' => $item->uuid, 'title' => $title];
            }
            if (preg_match('/\b(?:centre|center|campus|location)\b/iu', $text) && preg_match('/\b([A-Z][a-z]+(?:\s[A-Z][a-z]+)?)\b/u', $body, $m)) {
                $buckets['location'][$entity][] = ['value' => strtolower($m[1]), 'uuid' => $item->uuid, 'title' => $title];
            }
        }

        $counts = ['fee' => 0, 'duration' => 0, 'delivery_mode' => 0, 'location' => 0];
        foreach ($buckets as $field => $entities) {
            foreach ($entities as $entity => $entries) {
                $values = collect($entries)->pluck('value')->unique()->values();
                if ($values->count() < 2) {
                    continue;
                }
                $counts[$field]++;
                $samples[] = [
                    'severity' => 'possible_conflict',
                    'field' => $field,
                    'entity' => $entity,
                    'values' => $values->all(),
                    'summary' => "Possible {$field} conflict for {$entity}",
                    'uuids' => collect($entries)->pluck('uuid')->unique()->values()->all(),
                ];
            }
        }

        return array_merge($counts, ['samples' => array_slice($samples, 0, 40)]);
    }

    private function guessEntityKey(string $title): ?string
    {
        $title = trim($title);
        if ($title === '') {
            return null;
        }
        if (preg_match('/\(([A-Za-z0-9][A-Za-z0-9 \-]{1,30})\)/', $title, $m)) {
            return mb_strtolower(trim($m[1]));
        }
        $normalized = app(KnowledgeAliasResolver::class)->normalizeAlias($title);

        return $normalized !== '' ? mb_substr($normalized, 0, 80) : null;
    }

    /**
     * @return array{count: int, despite_possible_matches: int}
     */
    private function unansweredMetrics(Tenant $tenant, ?int $tenantSiteId): array
    {
        $typeExpr = $this->jsonTypeExpression('m.metadata');
        $count = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('c.tenant_id', $tenant->id)
            ->where('m.role', 'assistant')
            ->whereIn(DB::raw($typeExpr), self::FALLBACK_TYPES)
            ->when($tenantSiteId !== null, fn ($q) => $q->where('c.tenant_site_id', $tenantSiteId))
            ->count();

        // Conservative: count fallbacks where metadata flagged possible_match or candidate_count > 0.
        $despite = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('c.tenant_id', $tenant->id)
            ->where('m.role', 'assistant')
            ->whereIn(DB::raw($typeExpr), self::FALLBACK_TYPES)
            ->when($tenantSiteId !== null, fn ($q) => $q->where('c.tenant_site_id', $tenantSiteId))
            ->where(function ($q): void {
                $q->where('m.metadata', 'like', '%"possible_match":true%')
                    ->orWhere('m.metadata', 'like', '%"candidate_count":%');
            })
            ->count();

        return ['count' => $count, 'despite_possible_matches' => $despite];
    }

    /**
     * @return array<string, int>
     */
    private function fallbackMetrics(Tenant $tenant, ?int $tenantSiteId): array
    {
        $typeExpr = $this->jsonTypeExpression('m.metadata');
        $rows = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('c.tenant_id', $tenant->id)
            ->where('m.role', 'assistant')
            ->whereIn(DB::raw($typeExpr), self::FALLBACK_TYPES)
            ->when($tenantSiteId !== null, fn ($q) => $q->where('c.tenant_site_id', $tenantSiteId))
            ->selectRaw("{$typeExpr} as response_type, COUNT(*) as aggregate")
            ->groupBy(DB::raw($typeExpr))
            ->pluck('aggregate', 'response_type')
            ->map(fn ($v) => (int) $v)
            ->all();

        return $rows;
    }

    /**
     * @return array{entities: list<array{label: string, count: int}>, intents: list<array{label: string, count: int}>, locations: list<array{label: string, count: int}>}
     */
    private function mostRequestedSignals(Tenant $tenant, ?int $tenantSiteId): array
    {
        $rows = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('c.tenant_id', $tenant->id)
            ->where('m.role', 'assistant')
            ->when($tenantSiteId !== null, fn ($q) => $q->where('c.tenant_site_id', $tenantSiteId))
            ->whereNotNull('m.metadata')
            ->orderByDesc('m.id')
            ->limit(500)
            ->get(['m.metadata']);

        $entities = [];
        $intents = [];
        $locations = [];
        foreach ($rows as $row) {
            $meta = $this->decodeJson($row->metadata);
            $entity = (string) ($meta['resolved_entity'] ?? '');
            if ($entity !== '') {
                $entities[$entity] = ($entities[$entity] ?? 0) + 1;
            }
            foreach ((array) ($meta['intents'] ?? []) as $intent) {
                $intent = (string) $intent;
                if ($intent !== '') {
                    $intents[$intent] = ($intents[$intent] ?? 0) + 1;
                }
            }
            $location = (string) ($meta['resolved_location'] ?? '');
            if ($location !== '') {
                $locations[$location] = ($locations[$location] ?? 0) + 1;
            }
        }

        $top = static function (array $map): array {
            arsort($map);

            return collect($map)->take(10)->map(fn ($count, $label) => [
                'label' => (string) $label,
                'count' => (int) $count,
            ])->values()->all();
        };

        return [
            'entities' => $top($entities),
            'intents' => $top($intents),
            'locations' => $top($locations),
        ];
    }

    /**
     * @return list<array{uuid: string, title: string, score: float}>
     */
    private function possibleKnowledgeMatches(Tenant $tenant, string $question, ?int $siteId): array
    {
        $question = trim($question);
        if ($question === '') {
            return [];
        }

        try {
            $hits = app(PublishedKnowledgeSearchService::class)
                ->searchPublished($tenant, $question, 3, $siteId);

            return collect($hits)->map(fn (array $hit) => [
                'uuid' => (string) ($hit['uuid'] ?? ''),
                'title' => (string) ($hit['title'] ?? ''),
                'score' => (float) ($hit['score'] ?? 0),
            ])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private function similarQuestionCount(Tenant $tenant, string $normalised, ?int $siteId): int
    {
        if ($normalised === '') {
            return 0;
        }

        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($normalised, 0, 80)).'%';

        return (int) DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('c.tenant_id', $tenant->id)
            ->where('m.role', 'visitor')
            ->when($siteId !== null, fn ($q) => $q->where('c.tenant_site_id', $siteId))
            ->where('m.body', 'like', $like)
            ->count();
    }

    private function maskConversationRef(string $uuid): string
    {
        if (strlen($uuid) < 8) {
            return 'conv-****';
        }

        return 'conv-'.substr($uuid, 0, 4).'…'.substr($uuid, -4);
    }

    private function jsonTypeExpression(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "json_extract({$column}, '$.type')"
            : "JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.type'))";
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
