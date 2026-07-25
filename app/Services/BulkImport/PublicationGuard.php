<?php

namespace App\Services\BulkImport;

use App\Enums\Configuration\CatalogueStatus;
use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgePublishableStatus;

class PublicationGuard
{
    /** Explicit status values that must never become published/active. */
    private const BLOCKED_STATUS_VALUES = [
        'draft',
        'review',
        'review required',
        'planned',
        'conflict',
        'conflict review required',
        'owner review required',
        'owner data required',
        'owner decision required',
        'inactive',
        'archived',
        'disabled',
    ];

    /** Verification markers that force unpublished / inactive. */
    private const BLOCKED_VERIFICATION_MARKERS = [
        'conflict',
        'owner-data-required',
        'owner data required',
        'owner decision required',
        'owner review required',
        'conflict review required',
    ];

    /**
     * @param  array<string, string|null>  $row
     */
    public function blocksPublication(array $row, ?string ...$extraFields): bool
    {
        $statusFields = [
            $row['status'] ?? null,
            $row['service_status'] ?? null,
            $row['availability_status'] ?? null,
        ];

        foreach (array_merge($statusFields, $extraFields) as $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $normalized = strtolower(trim((string) $value));
            if (in_array($normalized, self::BLOCKED_STATUS_VALUES, true)) {
                return true;
            }
        }

        $verification = strtolower(trim((string) ($row['verification_status'] ?? '')));
        foreach (self::BLOCKED_VERIFICATION_MARKERS as $marker) {
            if ($verification !== '' && str_contains($verification, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string|null>  $row
     */
    public function resolveCatalogueStatus(array $row, ?string $csvStatus = null): CatalogueStatus
    {
        $status = strtolower(trim((string) ($csvStatus ?? $row['status'] ?? $row['service_status'] ?? 'active')));

        if ($this->blocksPublication($row, $status) || in_array($status, ['planned', 'draft', 'inactive', 'review'], true)) {
            return CatalogueStatus::Inactive;
        }

        return CatalogueStatus::Active;
    }

    /**
     * @param  array<string, string|null>  $row
     */
    public function resolvePublishableStatus(array $row, ?string $csvStatus = null): KnowledgePublishableStatus
    {
        $requested = strtolower(trim((string) ($csvStatus ?? $row['status'] ?? 'draft')));

        if ($requested === 'published' && ! $this->blocksPublication($row)) {
            return KnowledgePublishableStatus::Published;
        }

        if ($requested === 'archived') {
            return KnowledgePublishableStatus::Archived;
        }

        return KnowledgePublishableStatus::Draft;
    }

    /**
     * @param  array<string, string|null>  $row
     */
    public function resolveKnowledgeItemStatus(array $row, ?string $csvStatus = null): KnowledgeItemStatus
    {
        $requested = strtolower(trim((string) ($csvStatus ?? $row['status'] ?? 'draft')));

        if ($requested === 'published' && ! $this->blocksPublication($row)) {
            return KnowledgeItemStatus::Published;
        }

        return KnowledgeItemStatus::Draft;
    }

    /**
     * @param  array<string, string|null>  $row
     */
    public function resolveAliasStatus(array $row, ?string $csvStatus = null): string
    {
        $requested = strtolower(trim((string) ($csvStatus ?? $row['status'] ?? 'active')));

        if ($requested !== 'active' || $this->blocksPublication($row)) {
            return \App\Models\KnowledgeAlias::STATUS_DISABLED;
        }

        return \App\Models\KnowledgeAlias::STATUS_ACTIVE;
    }

    /**
     * @param  array<string, string|null>  $row
     */
    public function safePublishStatus(?string $csvPublishStatus, array $row): string
    {
        $requested = strtolower(trim((string) ($csvPublishStatus ?? 'draft')));

        if ($requested === 'published' && ! $this->blocksPublication($row)) {
            return 'published';
        }

        return 'draft';
    }
}
