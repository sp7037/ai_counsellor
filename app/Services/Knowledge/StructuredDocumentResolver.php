<?php

namespace App\Services\Knowledge;

use App\Models\Course;
use App\Models\KnowledgeDocument;
use App\Models\Tenant;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves published document / store-link records for a canonical course.
 * Tenant-scoped; never invents product prices or cross-tenant documents.
 */
class StructuredDocumentResolver
{
    /** @var list<string> */
    private const BOOK_DOCUMENT_TYPES = [
        'store_link',
        'handbook',
        'book',
        'brochure',
    ];

    /**
     * @return array{
     *     course: ?Course,
     *     documents: list<array<string, mixed>>,
     *     store_link: ?array<string, mixed>,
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
                'documents' => [],
                'store_link' => null,
                'course_id' => null,
                'source' => 'none',
            ];
        }

        $documents = $this->publishedDocumentsForCourse($tenant, (int) $course->id, $tenantSiteId);
        $serialized = array_map(fn (KnowledgeDocument $doc): array => $this->serializeDocument($doc), $documents);
        $storeLink = null;
        foreach ($serialized as $doc) {
            if (($doc['document_type'] ?? null) === 'store_link' && filled($doc['url'] ?? null)) {
                $storeLink = $doc;
                break;
            }
        }
        if ($storeLink === null) {
            foreach ($serialized as $doc) {
                if (filled($doc['url'] ?? null)) {
                    $storeLink = $doc;
                    break;
                }
            }
        }

        return [
            'course' => $course,
            'documents' => $serialized,
            'store_link' => $storeLink,
            'course_id' => (int) $course->id,
            'source' => $serialized !== [] ? 'documents.course_id' : 'none',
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

        return (clone $query)->where('name', $entity)->first();
    }

    /**
     * @return list<KnowledgeDocument>
     */
    private function publishedDocumentsForCourse(Tenant $tenant, int $courseId, ?int $tenantSiteId = null): array
    {
        if (! Schema::hasTable('documents') || ! Schema::hasColumn('documents', 'course_id')) {
            return [];
        }

        $query = KnowledgeDocument::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_id', $courseId)
            ->whereIn('status', ['stored', 'published', 'active']);

        if (Schema::hasColumn('documents', 'document_type')) {
            $query->where(function ($builder): void {
                $builder->whereIn('document_type', self::BOOK_DOCUMENT_TYPES)
                    ->orWhereNull('document_type');
            });
        }

        if ($tenantSiteId !== null && Schema::hasColumn('documents', 'tenant_site_id')) {
            $query->where(function ($builder) use ($tenantSiteId): void {
                $builder->where('tenant_site_id', $tenantSiteId)
                    ->orWhereNull('tenant_site_id');
            });
        }

        $rows = $query->orderBy('id')->get();

        return $rows
            ->filter(function (KnowledgeDocument $document): bool {
                $type = strtolower((string) ($document->document_type ?? ''));
                if ($type !== '' && ! in_array($type, self::BOOK_DOCUMENT_TYPES, true)) {
                    return false;
                }

                $url = trim((string) ($document->source_url ?? $document->storage_path ?? ''));

                return $url !== '' && filter_var($url, FILTER_VALIDATE_URL) !== false;
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDocument(KnowledgeDocument $document): array
    {
        $url = trim((string) ($document->source_url ?? ''));
        if ($url === '') {
            $url = trim((string) ($document->storage_path ?? ''));
        }

        return [
            'id' => $document->id,
            'uuid' => $document->uuid,
            'title' => $document->display_name,
            'document_type' => $document->document_type ?? null,
            'document_code' => $document->document_code ?? null,
            'url' => $url !== '' ? $url : null,
            'course_id' => $document->course_id ?? null,
            'status' => $document->status,
            'cta_label' => $this->ctaLabel($document),
        ];
    }

    private function ctaLabel(KnowledgeDocument $document): string
    {
        $title = trim((string) ($document->display_name ?? ''));
        $type = strtolower((string) ($document->document_type ?? ''));

        if ($type === 'store_link' || str_contains(mb_strtolower($title), 'handbook') || str_contains(mb_strtolower($title), 'book')) {
            return $title !== '' ? 'Buy '.$title : 'View book';
        }

        return $title !== '' ? 'View '.$title : 'Open link';
    }
}
