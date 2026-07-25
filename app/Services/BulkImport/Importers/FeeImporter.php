<?php

namespace App\Services\BulkImport\Importers;

use App\Enums\Knowledge\KnowledgeFeeType;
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
            $label = $variantLabel;
            $existing = $course->id !== null
                ? $this->findExisting($context, $feeCode, $course->id, $variantLabel)
                : null;

            $attributes = [
                'label' => $label,
                'fee_type' => $feeType->value,
                'amount_minor' => $amountMinor,
                'currency' => strtoupper((string) ($row['currency'] ?? 'INR')),
                'course_id' => $course->id,
                'institution_id' => $institution?->id,
                'notes' => $row['notes'] ?? null,
                'status' => $status->value,
                'published_at' => $status === \App\Enums\Knowledge\KnowledgePublishableStatus::Published ? now() : null,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'knowledge_fee', $feeCode ?? $variantLabel);

                if ($this->shouldWrite($context)) {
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

    private function findExisting(ImportContext $context, ?string $feeCode, int $courseId, string $variantLabel): ?KnowledgeFee
    {
        if ($feeCode !== null && Schema::hasColumn('knowledge_fees', 'fee_code')) {
            $match = KnowledgeFee::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('fee_code', $feeCode)
                ->first();

            if ($match !== null) {
                return $match;
            }
        }

        $query = KnowledgeFee::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('course_id', $courseId);

        if (Schema::hasColumn('knowledge_fees', 'variant_label')) {
            $query->where('variant_label', $variantLabel);
        } else {
            $query->where('label', $variantLabel);
        }

        return $query->first();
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
