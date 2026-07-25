<?php

namespace App\Services\BulkImport\Importers;

use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgeItemType;
use App\Models\KnowledgeItem;
use App\Models\KnowledgeVersion;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\DB;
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

            $site = $context->siteByCode($row['site'] ?? null)
                ?? $context->siteByCode($row['site_code'] ?? null)
                ?? $context->site;

            $match = $this->resolveExisting($context, $uuid, $title, $type, $site?->id, $rowNumber);
            if ($match['conflict']) {
                continue;
            }

            $existing = $match['item'];

            // Preserve published status when re-importing an already-published UUID match.
            if ($existing !== null
                && $existing->status === KnowledgeItemStatus::Published
                && $status === KnowledgeItemStatus::Published
            ) {
                $status = KnowledgeItemStatus::Published;
            }

            if ($existing !== null && $this->isUnchanged($existing, $title, $body, $type, $status, $site?->id)) {
                $context->report->recordSkip($this->fileName(), $rowNumber, 'Knowledge item unchanged.', $uuid ?? $title);

                continue;
            }

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'knowledge_item', $uuid ?? $existing->uuid);

                if ($this->shouldWrite($context)) {
                    $this->writeItem($existing, $context, $title, $body, $type, $status, $site?->id, null);
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'knowledge_item', $uuid ?? $title);

            if (! $this->shouldWrite($context)) {
                continue;
            }

            $item = new KnowledgeItem([
                'tenant_id' => $context->tenant->id,
            ]);

            $this->writeItem($item, $context, $title, $body, $type, $status, $site?->id, $uuid);
        }
    }

    /**
     * @return array{item: ?KnowledgeItem, conflict: bool}
     */
    private function resolveExisting(
        ImportContext $context,
        ?string $uuid,
        string $title,
        KnowledgeItemType $type,
        ?int $siteId,
        int $rowNumber,
    ): array {
        if ($uuid !== null && Str::isUuid($uuid)) {
            $byUuid = KnowledgeItem::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('uuid', $uuid)
                ->get();

            if ($byUuid->count() > 1) {
                $context->report->recordConflict(
                    $this->fileName(),
                    $rowNumber,
                    "Ambiguous UUID match for {$uuid}; no write.",
                    $uuid,
                );

                return ['item' => null, 'conflict' => true];
            }

            if ($byUuid->count() === 1) {
                return ['item' => $byUuid->first(), 'conflict' => false];
            }
        }

        $normalizedTitle = mb_strtolower(trim($title));
        $byTitle = KnowledgeItem::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('type', $type->value)
            ->where(function ($query) use ($siteId): void {
                if ($siteId === null) {
                    $query->whereNull('tenant_site_id');
                } else {
                    $query->where(function ($inner) use ($siteId): void {
                        $inner->whereNull('tenant_site_id')->orWhere('tenant_site_id', $siteId);
                    });
                }
            })
            ->get()
            ->filter(fn (KnowledgeItem $item): bool => mb_strtolower(trim((string) $item->title)) === $normalizedTitle)
            ->values();

        if ($byTitle->count() > 1) {
            $context->report->recordConflict(
                $this->fileName(),
                $rowNumber,
                "Ambiguous title/type match for \"{$title}\"; no write.",
                $uuid ?? $title,
            );

            return ['item' => null, 'conflict' => true];
        }

        if ($byTitle->count() === 1) {
            return ['item' => $byTitle->first(), 'conflict' => false];
        }

        return ['item' => null, 'conflict' => false];
    }

    private function isUnchanged(
        KnowledgeItem $existing,
        string $title,
        string $body,
        KnowledgeItemType $type,
        KnowledgeItemStatus $status,
        ?int $siteId,
    ): bool {
        $currentBody = (string) ($existing->currentVersion?->body ?? $existing->draft_body ?? '');

        return mb_strtolower(trim((string) $existing->title)) === mb_strtolower(trim($title))
            && trim($currentBody) === trim($body)
            && $existing->type === $type
            && $existing->status === $status
            && (int) ($existing->tenant_site_id ?? 0) === (int) ($siteId ?? 0)
            && ($status !== KnowledgeItemStatus::Published || $existing->current_version_id !== null);
    }

    private function writeItem(
        KnowledgeItem $item,
        ImportContext $context,
        string $title,
        string $body,
        KnowledgeItemType $type,
        KnowledgeItemStatus $status,
        ?int $siteId,
        ?string $uuid,
    ): void {
        DB::transaction(function () use ($item, $context, $title, $body, $type, $status, $siteId, $uuid): void {
            if (! $item->exists && $uuid !== null && Str::isUuid($uuid)) {
                $item->uuid = $uuid;
            }

            $item->tenant_id = $context->tenant->id;
            $item->tenant_site_id = $siteId;
            $item->type = $type->value;
            $item->locale = $item->locale ?: 'en';
            $item->title = $title;
            $item->draft_title = $title;
            $item->draft_body = $body;
            $item->status = $status->value;

            if ($status === KnowledgeItemStatus::Published) {
                $item->published_at = $item->published_at ?? now();
            }

            $item->save();

            if ($status === KnowledgeItemStatus::Published) {
                $this->ensurePublishedVersion($item, $title, $body);
            }
        });
    }

    private function ensurePublishedVersion(KnowledgeItem $item, string $title, string $body): void
    {
        $checksum = hash('sha256', $title."\n".$body);
        $current = $item->currentVersion;

        if ($current !== null && (string) $current->content_checksum === $checksum) {
            return;
        }

        $nextVersion = (int) $item->versions()->max('version_number') + 1;
        $version = KnowledgeVersion::query()->create([
            'tenant_id' => $item->tenant_id,
            'knowledge_item_id' => $item->id,
            'version_number' => max(1, $nextVersion),
            'title' => $title,
            'body' => $body,
            'content_checksum' => $checksum,
            'published_at' => now(),
        ]);

        $item->forceFill([
            'current_version_id' => $version->id,
            'title' => $title,
            'status' => KnowledgeItemStatus::Published->value,
            'published_at' => $item->published_at ?? now(),
        ])->save();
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
