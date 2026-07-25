<?php

namespace App\Services\Knowledge;

use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Models\Course;
use App\Models\KnowledgeFee;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves published structured fees for a canonical course.
 * Never falls back to another course's fees.
 */
class StructuredFeeResolver
{
    /**
     * @return array{
     *     course: ?Course,
     *     fees: list<array<string, mixed>>,
     *     course_id: ?int,
     *     source: string
     * }
     */
    public function resolveForUnderstanding(
        Tenant $tenant,
        KnowledgeQueryUnderstanding $understanding,
        ?int $tenantSiteId = null,
    ): array {
        $course = $this->resolveCourse($tenant, $understanding);

        if ($course === null) {
            return [
                'course' => null,
                'fees' => [],
                'course_id' => null,
                'source' => 'none',
            ];
        }

        $fees = $this->publishedFeesForCourse($tenant, (int) $course->id);

        return [
            'course' => $course,
            'fees' => $fees->map(fn (KnowledgeFee $fee): array => $this->serializeFee($fee))->all(),
            'course_id' => (int) $course->id,
            'source' => 'knowledge_fees.course_id',
        ];
    }

    public function resolveCourse(Tenant $tenant, KnowledgeQueryUnderstanding $understanding): ?Course
    {
        if ($understanding->resolvedCourseId !== null) {
            return Course::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($understanding->resolvedCourseId)
                ->first();
        }

        $entity = trim((string) ($understanding->resolvedEntity ?? ''));
        if ($entity === '') {
            return null;
        }

        $query = Course::query()->where('tenant_id', $tenant->id);

        if (Schema::hasColumn('courses', 'short_name')) {
            $byShort = (clone $query)->where('short_name', $entity)->first();
            if ($byShort !== null) {
                return $byShort;
            }
        }

        if (Schema::hasColumn('courses', 'course_code')) {
            $normalized = strtoupper(str_replace([' ', '_'], '-', $entity));
            $byCode = (clone $query)->where('course_code', $normalized)->first();
            if ($byCode !== null) {
                return $byCode;
            }
        }

        return $query->where('name', $entity)->first();
    }

    /**
     * @return Collection<int, KnowledgeFee>
     */
    public function publishedFeesForCourse(Tenant $tenant, int $courseId): Collection
    {
        return KnowledgeFee::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_id', $courseId)
            ->where('status', KnowledgePublishableStatus::Published->value)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeFee(KnowledgeFee $fee): array
    {
        $amountRupees = ((int) $fee->amount_minor) / 100;
        $formatted = '₹'.number_format($amountRupees, 0, '.', ',');

        return [
            'id' => (int) $fee->id,
            'uuid' => (string) $fee->uuid,
            'fee_code' => Schema::hasColumn('knowledge_fees', 'fee_code') ? $fee->fee_code : null,
            'label' => (string) $fee->label,
            'variant_label' => Schema::hasColumn('knowledge_fees', 'variant_label')
                ? ($fee->variant_label ?: $fee->label)
                : $fee->label,
            'fee_type' => $fee->fee_type?->value ?? (string) $fee->fee_type,
            'amount_minor' => (int) $fee->amount_minor,
            'amount_rupees' => $amountRupees,
            'amount_formatted' => $formatted,
            'currency' => (string) $fee->currency,
            'billing_basis' => Schema::hasColumn('knowledge_fees', 'billing_basis')
                ? ($fee->billing_basis ?: 'unspecified')
                : 'unspecified',
            'status' => $fee->status?->value ?? (string) $fee->status,
            'course_id' => $fee->course_id !== null ? (int) $fee->course_id : null,
        ];
    }
}
