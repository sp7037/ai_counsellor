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

    /** Verification markers that force unpublished knowledge/fees/eligibility. */
    private const BLOCKED_VERIFICATION_MARKERS = [
        'conflict',
        'owner-data-required',
        'owner data required',
        'owner decision required',
        'owner review required',
        'conflict review required',
    ];

    /**
     * Owner-data gaps that mean a catalogue entity itself is not ready.
     * Eligibility/child conflicts are intentionally excluded.
     */
    private const CATALOGUE_OWNER_DATA_MARKERS = [
        'owner-data-required',
        'owner data required',
        'owner verification required',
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
     * Catalogue (course/institution/location/service) status.
     *
     * Child eligibility conflicts recorded on a course row's verification_status
     * must NOT deactivate an explicitly active parent course.
     *
     * @param  array<string, string|null>  $row
     */
    public function resolveCatalogueStatus(array $row, ?string $csvStatus = null): CatalogueStatus
    {
        $status = strtolower(trim((string) ($csvStatus ?? $row['status'] ?? $row['service_status'] ?? 'active')));

        if (in_array($status, ['planned', 'draft', 'inactive', 'review'], true)) {
            return CatalogueStatus::Inactive;
        }

        $verification = strtolower(trim((string) ($row['verification_status'] ?? '')));
        if ($this->verificationHasOwnerDataGap($verification)) {
            return CatalogueStatus::Inactive;
        }

        // Explicit active parent stays active even when verification notes a child conflict.
        if ($status === 'active') {
            return CatalogueStatus::Active;
        }

        return CatalogueStatus::Inactive;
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

        // Aliases: use status column only for active/disabled. Child conflict notes must not disable.
        if ($requested !== 'active') {
            return \App\Models\KnowledgeAlias::STATUS_DISABLED;
        }

        $verification = strtolower(trim((string) ($row['verification_status'] ?? '')));
        if ($this->verificationHasOwnerDataGap($verification)) {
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

        // Course publish_status may stay draft while catalogue status is active
        // (structured fees/aliases drive AI). Child conflict notes must not force draft
        // when an operator already set publish_status=published.
        if ($requested === 'published') {
            $verification = strtolower(trim((string) ($row['verification_status'] ?? '')));
            if ($this->verificationHasOwnerDataGap($verification)) {
                return 'draft';
            }

            return 'published';
        }

        return 'draft';
    }

    private function verificationHasOwnerDataGap(string $verification): bool
    {
        if ($verification === '') {
            return false;
        }

        foreach (self::CATALOGUE_OWNER_DATA_MARKERS as $marker) {
            if (str_contains($verification, $marker)) {
                return true;
            }
        }

        return false;
    }
}
