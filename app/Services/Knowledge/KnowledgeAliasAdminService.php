<?php

namespace App\Services\Knowledge;

use App\Enums\Audit\AuditAction;
use App\Models\KnowledgeAlias;
use App\Models\KnowledgeItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class KnowledgeAliasAdminService
{
    public function __construct(
        private readonly KnowledgeAliasResolver $resolver,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{
     *     keyword?: string,
     *     tenant_site_id?: int|null,
     *     knowledge_item_id?: int|null,
     *     locale?: string,
     *     status?: string,
     *     per_page?: int
     * }  $filters
     */
    public function list(Tenant $tenant, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(5, min(100, (int) ($filters['per_page'] ?? 20)));

        return KnowledgeAlias::query()
            ->where('tenant_id', $tenant->id)
            ->with(['knowledgeItem:id,uuid,title,draft_title,tenant_site_id', 'site:id,uuid,name'])
            ->when(($filters['keyword'] ?? '') !== '', function (Builder $q) use ($filters): void {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $filters['keyword'])).'%';
                $q->where(function (Builder $inner) use ($like): void {
                    $inner->where('alias', 'like', $like)
                        ->orWhere('alias_normalized', 'like', $like)
                        ->orWhere('canonical_label', 'like', $like);
                });
            })
            ->when(($filters['status'] ?? '') !== '', fn (Builder $q) => $q->where('status', $filters['status']))
            ->when(($filters['locale'] ?? '') !== '', fn (Builder $q) => $q->where('locale', $filters['locale']))
            ->when(
                array_key_exists('tenant_site_id', $filters) && $filters['tenant_site_id'] !== '' && $filters['tenant_site_id'] !== null,
                function (Builder $q) use ($tenant, $filters): void {
                    $siteId = (int) $filters['tenant_site_id'];
                    if (! $tenant->sites()->where('id', $siteId)->exists()) {
                        $q->whereRaw('1 = 0');

                        return;
                    }
                    $q->where(function (Builder $inner) use ($siteId): void {
                        $inner->whereNull('tenant_site_id')->orWhere('tenant_site_id', $siteId);
                    });
                },
            )
            ->when(
                ! empty($filters['knowledge_item_id']),
                fn (Builder $q) => $q->where('knowledge_item_id', (int) $filters['knowledge_item_id']),
            )
            ->orderByDesc('updated_at')
            ->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{alias: KnowledgeAlias, ambiguity_warning: ?string, retrieval_warning: bool}
     */
    public function create(Tenant $tenant, array $data, User $actor): array
    {
        $payload = $this->validatedPayload($tenant, $data);
        $ambiguity = $this->ambiguityWarning($tenant, $payload['alias_normalized'], $payload['canonical_label'], $payload['tenant_site_id']);

        $alias = $this->resolver->createAlias($tenant, [
            'canonical_label' => $payload['canonical_label'],
            'alias' => $payload['alias'],
            'knowledge_item_id' => $payload['knowledge_item_id'],
            'tenant_site_id' => $payload['tenant_site_id'],
            'locale' => $payload['locale'],
            'status' => $payload['status'],
            'priority' => $payload['priority'],
        ]);

        $this->auditLogger->log(AuditAction::KnowledgeAliasCreated, $alias, $tenant->id, [
            'alias' => $alias->alias,
            'canonical_label' => $alias->canonical_label,
            'status' => $alias->status,
            'changed_fields' => ['alias', 'canonical_label', 'status', 'priority', 'locale', 'tenant_site_id', 'knowledge_item_id'],
        ], $actor);

        return [
            'alias' => $alias,
            'ambiguity_warning' => $ambiguity,
            'retrieval_warning' => $alias->status === KnowledgeAlias::STATUS_ACTIVE,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{alias: KnowledgeAlias, ambiguity_warning: ?string, retrieval_warning: bool}
     */
    public function update(Tenant $tenant, KnowledgeAlias $alias, array $data, User $actor): array
    {
        $this->assertOwned($tenant, $alias);
        $payload = $this->validatedPayload($tenant, $data, $alias);

        $duplicate = KnowledgeAlias::query()
            ->where('tenant_id', $tenant->id)
            ->where('alias_normalized', $payload['alias_normalized'])
            ->where('canonical_label', $payload['canonical_label'])
            ->where('id', '!=', $alias->id)
            ->when(
                $payload['tenant_site_id'] === null,
                static fn ($q) => $q->whereNull('tenant_site_id'),
                static fn ($q) => $q->where('tenant_site_id', $payload['tenant_site_id']),
            )
            ->where('status', KnowledgeAlias::STATUS_ACTIVE)
            ->exists();

        if ($duplicate && $payload['status'] === KnowledgeAlias::STATUS_ACTIVE) {
            throw ValidationException::withMessages([
                'alias' => 'An active alias with this normalised form already exists for this canonical label.',
            ]);
        }

        $changed = [];
        foreach (['alias', 'canonical_label', 'knowledge_item_id', 'tenant_site_id', 'locale', 'status', 'priority'] as $field) {
            $newValue = $payload[$field === 'alias' ? 'alias' : $field] ?? null;
            if ($field === 'alias') {
                $newValue = $payload['alias'];
            }
            if ((string) $alias->{$field} !== (string) $newValue) {
                $changed[] = $field;
            }
        }

        $alias->fill([
            'alias' => $payload['alias'],
            'alias_normalized' => $payload['alias_normalized'],
            'canonical_label' => $payload['canonical_label'],
            'knowledge_item_id' => $payload['knowledge_item_id'],
            'tenant_site_id' => $payload['tenant_site_id'],
            'locale' => $payload['locale'],
            'status' => $payload['status'],
            'priority' => $payload['priority'],
        ]);
        $alias->save();

        $ambiguity = $this->ambiguityWarning(
            $tenant,
            $payload['alias_normalized'],
            $payload['canonical_label'],
            $payload['tenant_site_id'],
            $alias->id,
        );

        $this->auditLogger->log(AuditAction::KnowledgeAliasUpdated, $alias, $tenant->id, [
            'changed_fields' => $changed,
            'status' => $alias->status,
        ], $actor);

        return [
            'alias' => $alias->fresh(['knowledgeItem', 'site']),
            'ambiguity_warning' => $ambiguity,
            'retrieval_warning' => true,
        ];
    }

    public function setStatus(Tenant $tenant, KnowledgeAlias $alias, string $status, User $actor): KnowledgeAlias
    {
        $this->assertOwned($tenant, $alias);
        if (! in_array($status, [KnowledgeAlias::STATUS_ACTIVE, KnowledgeAlias::STATUS_DISABLED], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid alias status.']);
        }

        $alias->status = $status;
        $alias->save();

        $this->auditLogger->log(AuditAction::KnowledgeAliasUpdated, $alias, $tenant->id, [
            'changed_fields' => ['status'],
            'status' => $status,
        ], $actor);

        return $alias;
    }

    public function delete(Tenant $tenant, KnowledgeAlias $alias, User $actor): void
    {
        $this->assertOwned($tenant, $alias);
        $snapshot = [
            'uuid' => $alias->uuid,
            'alias' => $alias->alias,
            'canonical_label' => $alias->canonical_label,
        ];
        $alias->delete();

        $this->auditLogger->log(AuditAction::KnowledgeAliasDeleted, null, $tenant->id, [
            'before' => $snapshot,
            'changed_fields' => ['deleted'],
        ], $actor);
    }

    public function normalizePreview(string $alias): string
    {
        return $this->resolver->normalizeAlias($alias);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *     alias: string,
     *     alias_normalized: string,
     *     canonical_label: string,
     *     knowledge_item_id: ?int,
     *     tenant_site_id: ?int,
     *     locale: ?string,
     *     status: string,
     *     priority: int
     * }
     */
    private function validatedPayload(Tenant $tenant, array $data, ?KnowledgeAlias $existing = null): array
    {
        $aliasText = trim((string) ($data['alias'] ?? ''));
        if ($aliasText === '') {
            throw ValidationException::withMessages(['alias' => 'Alias cannot be blank.']);
        }

        $normalized = $this->resolver->normalizeAlias($aliasText);
        if ($normalized === '') {
            throw ValidationException::withMessages(['alias' => 'Alias cannot be blank after normalisation.']);
        }

        $canonical = trim((string) ($data['canonical_label'] ?? ''));
        $knowledgeItemId = isset($data['knowledge_item_id']) && $data['knowledge_item_id'] !== ''
            ? (int) $data['knowledge_item_id']
            : null;

        $item = null;
        if ($knowledgeItemId !== null) {
            $item = KnowledgeItem::query()
                ->where('tenant_id', $tenant->id)
                ->where('id', $knowledgeItemId)
                ->first();
            if ($item === null) {
                throw ValidationException::withMessages(['knowledge_item_id' => 'Cross-tenant or unknown knowledge item cannot be linked.']);
            }
            if ($canonical === '') {
                $canonical = (string) ($item->currentVersion?->title ?: $item->title ?: $item->draft_title);
            }
        }

        if ($canonical === '') {
            throw ValidationException::withMessages(['canonical_label' => 'Canonical label is required.']);
        }

        $tenantSiteId = array_key_exists('tenant_site_id', $data) && $data['tenant_site_id'] !== '' && $data['tenant_site_id'] !== null
            ? (int) $data['tenant_site_id']
            : null;

        if ($tenantSiteId !== null && ! $tenant->sites()->where('id', $tenantSiteId)->exists()) {
            throw ValidationException::withMessages(['tenant_site_id' => 'Site does not belong to this tenant.']);
        }

        if ($item !== null && $item->tenant_site_id !== null && $tenantSiteId !== null && (int) $item->tenant_site_id !== $tenantSiteId) {
            throw ValidationException::withMessages([
                'knowledge_item_id' => 'A site-specific alias cannot link to another site’s restricted knowledge.',
            ]);
        }

        if ($item !== null && $item->tenant_site_id !== null && $tenantSiteId === null) {
            // Allow tenant-global alias pointing at site-restricted item only when explicitly same-site later; block silent cross-scope.
            throw ValidationException::withMessages([
                'tenant_site_id' => 'Site is required when linking to site-restricted knowledge.',
            ]);
        }

        $status = (string) ($data['status'] ?? KnowledgeAlias::STATUS_ACTIVE);
        if (! in_array($status, [KnowledgeAlias::STATUS_ACTIVE, KnowledgeAlias::STATUS_DISABLED], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid alias status.']);
        }

        // Prevent silent overwrite of a different existing alias row with same normalised form + canonical.
        if ($existing === null) {
            $exists = KnowledgeAlias::query()
                ->where('tenant_id', $tenant->id)
                ->where('alias_normalized', $normalized)
                ->where('canonical_label', $canonical)
                ->when(
                    $tenantSiteId === null,
                    static fn ($q) => $q->whereNull('tenant_site_id'),
                    static fn ($q) => $q->where('tenant_site_id', $tenantSiteId),
                )
                ->exists();
            if ($exists) {
                throw ValidationException::withMessages([
                    'alias' => 'An alias with this normalised form already exists for this canonical label.',
                ]);
            }
        }

        return [
            'alias' => $aliasText,
            'alias_normalized' => $normalized,
            'canonical_label' => $canonical,
            'knowledge_item_id' => $knowledgeItemId,
            'tenant_site_id' => $tenantSiteId,
            'locale' => filled($data['locale'] ?? null) ? trim((string) $data['locale']) : null,
            'status' => $status,
            'priority' => (int) ($data['priority'] ?? 100),
        ];
    }

    private function ambiguityWarning(
        Tenant $tenant,
        string $normalized,
        string $canonical,
        ?int $tenantSiteId,
        ?int $ignoreId = null,
    ): ?string {
        $others = KnowledgeAlias::query()
            ->where('tenant_id', $tenant->id)
            ->where('alias_normalized', $normalized)
            ->where('status', KnowledgeAlias::STATUS_ACTIVE)
            ->where('canonical_label', '!=', $canonical)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->when(
                $tenantSiteId === null,
                static fn ($q) => $q->where(function ($inner): void {
                    $inner->whereNull('tenant_site_id');
                }),
                static fn ($q) => $q->where(function ($inner) use ($tenantSiteId): void {
                    $inner->whereNull('tenant_site_id')->orWhere('tenant_site_id', $tenantSiteId);
                }),
            )
            ->pluck('canonical_label')
            ->unique()
            ->values();

        if ($others->isEmpty()) {
            return null;
        }

        return 'Ambiguity warning: this alias also maps to other active entities ('. $others->implode(', ').'). Widget retrieval may ask for clarification.';
    }

    private function assertOwned(Tenant $tenant, KnowledgeAlias $alias): void
    {
        if ((int) $alias->tenant_id !== (int) $tenant->id) {
            throw ValidationException::withMessages(['alias' => 'Alias does not belong to this tenant.']);
        }
    }
}
