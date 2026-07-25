<?php

namespace App\Services\BulkImport\Importers;

use App\Enums\Knowledge\KnowledgeFeeType;
use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Models\KnowledgeFee;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class FeeImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'fees';
    }

    public function fileName(): string
    {
        return 'fees.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $feeCode = $context->normalizer->normalizeScalar($row['fee_code'] ?? null);
            $courseCode = $context->normalizer->normalizeCourseCode($row['course_code'] ?? null);
            $variantLabel = $context->normalizer->normalizeScalar($row['variant_label'] ?? null);

            if ($courseCode === null || $variantLabel === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'course_code and variant_label are required.');

                continue;
            }

            $course = $context->courseByCode($courseCode);

            if ($course === null) {
                $context->report->recordError($this->fileName(), $rowNumber, "Unknown course_code {$courseCode}.", $feeCode);

                continue;
            }

            $amountMinor = $context->normalizer->parseAmountMinor(
                $row['amount_minor_units'] ?? null,
                $row['amount_rupees'] ?? null,
            );

            if ($amountMinor === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'Invalid fee amount.', $feeCode);

                continue;
            }

            $status = $context->publicationGuard->resolvePublishableStatus($row);

            if (strtolower((string) ($row['status'] ?? '')) === 'published' && $status->value === 'draft') {
                $context->report->recordBlockedPublish($this->fileName(), $rowNumber, 'Fee publication blocked.', $feeCode);
            }

            $feeType = $this->resolveFeeType($row['fee_type'] ?? null);
            $institution = $context->institutionByCode($row['institution_code'] ?? null);
            $currency = strtoupper((string) ($row['currency'] ?? 'INR'));
            $label = $variantLabel;
            $courseId = $course->id !== null ? (int) $course->id : null;

            // Always attempt legacy matching — including dry-run when the course is still virtual (id null).
            $match = $this->resolveExisting(
                $context,
                $feeCode,
                $courseId,
                $courseCode,
                $variantLabel,
                $amountMinor,
                $currency,
                $rowNumber,
            );

            if ($match['conflict']) {
                continue;
            }

            $existing = $match['fee'];
            $attributes = [
                'label' => $existing?->label ?: $label,
                'fee_type' => $feeType->value,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'course_id' => $courseId ?? $existing?->course_id,
                'institution_id' => $institution?->id ?? $existing?->institution_id,
                'notes' => $row['notes'] ?? $existing?->notes,
                'status' => $this->preserveCompatibleStatus($existing, $status)->value,
            ];

            if ($attributes['status'] === KnowledgePublishableStatus::Published->value) {
                $attributes['published_at'] = $existing?->published_at ?? now();
            }

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'knowledge_fee', $feeCode ?? $variantLabel);

                if ($this->shouldWrite($context)) {
                    // Preserve original id and created_at; backfill codes/variants/course_id.
                    $existing->fill($attributes);

                    if (Schema::hasColumn('knowledge_fees', 'fee_code') && $feeCode !== null) {
                        $existing->fee_code = $feeCode;
                    }

                    if (Schema::hasColumn('knowledge_fees', 'variant_label')) {
                        $existing->variant_label = $variantLabel;
                    }

                    if (Schema::hasColumn('knowledge_fees', 'billing_basis')) {
                        $existing->billing_basis = $this->normalizeBillingBasis($row['billing_basis'] ?? null);
                    }

                    $existing->save();
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'knowledge_fee', $feeCode ?? $variantLabel);

            if (! $this->shouldWrite($context)) {
                continue;
            }

            $fee = new KnowledgeFee([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $context->tenant->id,
                ...$attributes,
            ]);

            if (Schema::hasColumn('knowledge_fees', 'fee_code') && $feeCode !== null) {
                $fee->fee_code = $feeCode;
            }

            if (Schema::hasColumn('knowledge_fees', 'variant_label')) {
                $fee->variant_label = $variantLabel;
            }

            if (Schema::hasColumn('knowledge_fees', 'billing_basis')) {
                $fee->billing_basis = $this->normalizeBillingBasis($row['billing_basis'] ?? null);
            }

            $fee->save();
        }
    }

    /**
     * @return array{fee: ?KnowledgeFee, conflict: bool}
     */
    private function resolveExisting(
        ImportContext $context,
        ?string $feeCode,
        ?int $courseId,
        string $courseCode,
        string $variantLabel,
        int $amountMinor,
        string $currency,
        int $rowNumber,
    ): array {
        if ($feeCode !== null && Schema::hasColumn('knowledge_fees', 'fee_code')) {
            $byCode = KnowledgeFee::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('fee_code', $feeCode)
                ->get();

            if ($byCode->count() > 1) {
                $context->report->recordConflict(
                    $this->fileName(),
                    $rowNumber,
                    "Ambiguous fee_code match for {$feeCode}; no write.",
                    $feeCode,
                );

                return ['fee' => null, 'conflict' => true];
            }

            if ($byCode->count() === 1) {
                return ['fee' => $byCode->first(), 'conflict' => false];
            }
        }

        if ($courseId !== null) {
            $byCourseVariant = KnowledgeFee::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('course_id', $courseId);

            if (Schema::hasColumn('knowledge_fees', 'variant_label')) {
                $byCourseVariant->where(function ($query) use ($variantLabel): void {
                    $query->where('variant_label', $variantLabel)->orWhere('label', $variantLabel);
                });
            } else {
                $byCourseVariant->where('label', $variantLabel);
            }

            $linked = $byCourseVariant->get();
            if ($linked->count() === 1) {
                return ['fee' => $linked->first(), 'conflict' => false];
            }
            if ($linked->count() > 1) {
                $context->report->recordConflict(
                    $this->fileName(),
                    $rowNumber,
                    "Ambiguous linked fee match for {$variantLabel}; no write.",
                    $feeCode ?? $variantLabel,
                );

                return ['fee' => null, 'conflict' => true];
            }
        }

        return $this->matchLegacyUnlinked(
            $context,
            $courseId,
            $courseCode,
            $variantLabel,
            $amountMinor,
            $currency,
            $rowNumber,
            $feeCode,
        );
    }

    /**
     * Match production legacy fees that lack fee_code/course_id.
     *
     * @return array{fee: ?KnowledgeFee, conflict: bool}
     */
    private function matchLegacyUnlinked(
        ImportContext $context,
        ?int $courseId,
        string $courseCode,
        string $variantLabel,
        int $amountMinor,
        string $currency,
        int $rowNumber,
        ?string $feeCode,
    ): array {
        $candidates = KnowledgeFee::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('amount_minor', $amountMinor)
            ->where('currency', $currency)
            ->where(function ($query) use ($courseId): void {
                $query->whereNull('course_id');
                if ($courseId !== null) {
                    $query->orWhere('course_id', $courseId);
                }
            })
            ->whereIn('status', [
                KnowledgePublishableStatus::Published->value,
                KnowledgePublishableStatus::Draft->value,
            ])
            ->get()
            // Never match a fee already linked to a different course.
            ->filter(function (KnowledgeFee $fee) use ($courseId): bool {
                if ($fee->course_id === null) {
                    return true;
                }

                return $courseId !== null && (int) $fee->course_id === $courseId;
            })
            ->values();

        $normalizedVariant = $this->normalizeLabel($variantLabel);
        $matched = $candidates->filter(function (KnowledgeFee $fee) use ($normalizedVariant, $courseCode): bool {
            $label = $this->normalizeLabel((string) $fee->label);
            $existingVariant = Schema::hasColumn('knowledge_fees', 'variant_label')
                ? $this->normalizeLabel((string) ($fee->variant_label ?? ''))
                : '';

            if ($existingVariant !== '' && $existingVariant === $normalizedVariant) {
                return true;
            }

            if ($label === $normalizedVariant) {
                return true;
            }

            // Legacy labels often embed the variant, e.g. "CMS ED – IRME Institute Direct Programme Total Fee"
            if ($normalizedVariant !== '' && str_contains($label, $normalizedVariant)) {
                return true;
            }

            // Strong CMS ED evidence: unique amount + CMS ED tokens in label when importing CMS-ED.
            if (strtoupper($courseCode) === 'CMS-ED' && $this->labelLooksLikeCmsEd($label)) {
                return $normalizedVariant === '' || str_contains($label, $normalizedVariant) || $this->variantTokensPresent($label, $normalizedVariant);
            }

            return false;
        })->values();

        if ($matched->count() === 1) {
            return ['fee' => $matched->first(), 'conflict' => false];
        }

        if ($matched->count() > 1) {
            $context->report->recordConflict(
                $this->fileName(),
                $rowNumber,
                'Ambiguous legacy fee match (same amount/currency/label evidence); no write.',
                $feeCode ?? $variantLabel,
            );

            return ['fee' => null, 'conflict' => true];
        }

        // Same amount, no label agreement → do not guess when multiple unlinked fees share the amount.
        $sameAmountUnlinked = $candidates->filter(fn (KnowledgeFee $fee) => $fee->course_id === null)->values();
        if ($sameAmountUnlinked->count() > 1) {
            $context->report->recordConflict(
                $this->fileName(),
                $rowNumber,
                'Ambiguous same-amount legacy fees without unique label match; no write.',
                $feeCode ?? $variantLabel,
            );

            return ['fee' => null, 'conflict' => true];
        }

        return ['fee' => null, 'conflict' => false];
    }

    private function labelLooksLikeCmsEd(string $normalizedLabel): bool
    {
        return str_contains($normalizedLabel, 'cms ed')
            || str_contains($normalizedLabel, 'cmsed')
            || str_contains($normalizedLabel, 'primary health care');
    }

    private function variantTokensPresent(string $normalizedLabel, string $normalizedVariant): bool
    {
        $tokens = array_values(array_filter(explode(' ', $normalizedVariant), fn (string $t): bool => mb_strlen($t) >= 4));
        if ($tokens === []) {
            return false;
        }

        $hits = 0;
        foreach ($tokens as $token) {
            if (str_contains($normalizedLabel, $token)) {
                $hits++;
            }
        }

        return $hits >= max(2, (int) ceil(count($tokens) * 0.5));
    }

    private function preserveCompatibleStatus(?KnowledgeFee $existing, KnowledgePublishableStatus $incoming): KnowledgePublishableStatus
    {
        if ($existing === null) {
            return $incoming;
        }

        // Preserve published status on matched legacy rows when incoming is also published or draft-blocked.
        if ($existing->status === KnowledgePublishableStatus::Published) {
            return KnowledgePublishableStatus::Published;
        }

        return $incoming;
    }

    private function normalizeLabel(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace(['–', '—', '-', '_'], ' ', $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function resolveFeeType(?string $value): KnowledgeFeeType
    {
        $value = strtolower((string) $value);

        return match ($value) {
            'starting_from', 'starting-from' => KnowledgeFeeType::StartingFrom,
            'range' => KnowledgeFeeType::Range,
            'indicative' => KnowledgeFeeType::Indicative,
            default => KnowledgeFeeType::Exact,
        };
    }

    private function normalizeBillingBasis(?string $value): ?string
    {
        $value = strtolower((string) $value);

        return match ($value) {
            'total', 'per_year', 'per_semester', 'unspecified' => $value,
            '' => null,
            default => 'unspecified',
        };
    }
}
