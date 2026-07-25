<?php

namespace App\Services\BulkImport\Importers;

use App\Models\KnowledgeDocument;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DocumentImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'documents';
    }

    public function fileName(): string
    {
        return 'documents.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $documentCode = $context->normalizer->normalizeScalar($row['document_code'] ?? null);
            $url = $context->normalizer->normalizeScalar($row['url'] ?? null);
            $courseCode = $context->normalizer->normalizeCourseCode($row['course_code'] ?? null);

            if ($documentCode === null || ($row['title'] ?? null) === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'document_code and title are required.');

                continue;
            }

            if ($url !== null && filter_var($url, FILTER_VALIDATE_URL) === false) {
                $context->report->recordError($this->fileName(), $rowNumber, 'Invalid document URL.', $documentCode);

                continue;
            }

            $course = $courseCode !== null ? $context->courseByCode($courseCode) : null;
            $documentType = strtolower((string) ($row['document_type'] ?? ''));
            $status = $this->resolveDocumentStatus($row, $context, $documentType, $rowNumber, $documentCode);

            $existing = $this->findExisting($context, $documentCode);

            $attributes = [
                'display_name' => $row['title'],
                'status' => $status,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'document', $documentCode);

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);
                    $this->applyOptionalColumns($existing, $url, $course?->id, $documentType, $documentCode);
                    $existing->save();
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'document', $documentCode);

            if (! $this->shouldWrite($context)) {
                continue;
            }

            $document = new KnowledgeDocument([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $context->tenant->id,
                'storage_path' => $url ?? '',
                'mime_type' => $this->guessMimeType($url, $documentType),
                'size_bytes' => 0,
                'checksum' => hash('sha256', (string) ($url ?? $documentCode)),
                ...$attributes,
            ]);

            $this->applyOptionalColumns($document, $url, $course?->id, $documentType, $documentCode);
            $document->save();
        }
    }

    /**
     * @param  array<string, string|null>  $row
     */
    private function resolveDocumentStatus(array $row, ImportContext $context, string $documentType, int $rowNumber, string $documentCode): string
    {
        $requested = strtolower((string) ($row['status'] ?? 'draft'));
        $isSensitive = in_array($documentType, ['reference', 'legal', 'medical'], true)
            || str_contains(strtolower((string) ($row['verification_status'] ?? '')), 'legal');

        if ($isSensitive || $context->publicationGuard->blocksPublication($row) || $requested !== 'published') {
            if ($requested === 'published') {
                $context->report->recordBlockedPublish($this->fileName(), $rowNumber, 'Document kept draft.', $documentCode);
            }

            return 'draft';
        }

        return 'stored';
    }

    private function findExisting(ImportContext $context, string $documentCode): ?KnowledgeDocument
    {
        if (Schema::hasColumn('documents', 'document_code')) {
            return KnowledgeDocument::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('document_code', $documentCode)
                ->first();
        }

        return KnowledgeDocument::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('display_name', $documentCode)
            ->first();
    }

    private function applyOptionalColumns(
        KnowledgeDocument $document,
        ?string $url,
        ?int $courseId,
        string $documentType,
        ?string $documentCode = null,
    ): void {
        if (Schema::hasColumn('documents', 'source_url')) {
            $document->source_url = $url;
        }

        if (Schema::hasColumn('documents', 'document_code') && $documentCode !== null) {
            $document->document_code = $documentCode;
        }

        if (Schema::hasColumn('documents', 'course_id') && $courseId !== null) {
            $document->course_id = $courseId;
        }

        if (Schema::hasColumn('documents', 'document_type') && $documentType !== '') {
            $document->document_type = $documentType;
        }
    }

    private function guessMimeType(?string $url, string $documentType): string
    {
        if ($url !== null && preg_match('/\.pdf$/i', $url)) {
            return 'application/pdf';
        }

        return match ($documentType) {
            'syllabus', 'brochure', 'reference' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }
}
