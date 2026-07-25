<?php

namespace App\Services\BulkImport\Importers;

use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgeItemType;
use App\Models\KnowledgeItem;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Str;

class KnowledgeItemImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'knowledge_items';
    }

    public function fileName(): string
    {
        return 'knowledge_items_cleaned.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $uuid = $context->normalizer->normalizeScalar($row['uuid'] ?? null);
            $title = $context->normalizer->normalizeScalar($row['title'] ?? null);
            $body = $this->cleanBody($row['body_clean'] ?? null);

            if ($title === null || $body === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'title and body_clean are required.', $uuid);

                continue;
            }

            $type = $this->resolveType($row['type'] ?? null);
            $status = $context->publicationGuard->resolveKnowledgeItemStatus($row, $row['status'] ?? null);

            if (strtolower((string) ($row['status'] ?? '')) === 'published' && $status === KnowledgeItemStatus::Draft) {
                $context->report->recordBlockedPublish($this->fileName(), $rowNumber, 'Knowledge item kept draft.', $uuid ?? $title);
            }

            $site = $context->siteByCode($row['site'] ?? null);
            $existing = null;

            if ($uuid !== null && Str::isUuid($uuid)) {
                $existing = KnowledgeItem::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('uuid', $uuid)
                    ->first();
            }

            $attributes = [
                'tenant_site_id' => $site?->id,
                'type' => $type->value,
                'status' => $status->value,
                'locale' => $row['locale'] ?? 'en',
                'title' => $title,
                'draft_title' => $title,
                'draft_body' => $body,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'knowledge_item', $uuid ?? $title);

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);
                    $existing->save();
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'knowledge_item', $uuid ?? $title);

            if (! $this->shouldWrite($context)) {
                continue;
            }

            $item = new KnowledgeItem([
                'tenant_id' => $context->tenant->id,
                ...$attributes,
            ]);

            if ($uuid !== null && Str::isUuid($uuid)) {
                $item->uuid = $uuid;
            }

            $item->save();
        }
    }

    private function cleanBody(?string $body): ?string
    {
        if ($body === null) {
            return null;
        }

        $lines = preg_split("/\r\n|\n|\r/", $body) ?: [];
        $filtered = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                $filtered[] = $line;

                continue;
            }

            if (preg_match('/^(Category|Tags)\s*:/i', $trimmed) === 1) {
                continue;
            }

            $filtered[] = $line;
        }

        $clean = trim(implode("\n", $filtered));

        return $clean === '' ? null : $clean;
    }

    private function resolveType(?string $value): KnowledgeItemType
    {
        $value = strtolower((string) $value);

        return KnowledgeItemType::tryFrom($value) ?? KnowledgeItemType::Faq;
    }
}
