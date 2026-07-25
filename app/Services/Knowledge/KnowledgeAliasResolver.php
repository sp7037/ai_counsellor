<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeAlias;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class KnowledgeAliasResolver
{
    /**
     * Lowercase, strip punctuation, collapse spaces, and unify dash/space forms (e.g. cms-ed ↔ cms ed).
     */
    public function normalizeAlias(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = str_replace(['&', '+'], ' ', $text);
        // Unify dashes/underscores to spaces before stripping other punctuation.
        $text = preg_replace('/[-_\/]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * @return array{
     *     status: 'exact'|'alias'|'normalised'|'ambiguous'|'none',
     *     hits: list<array{id: int, canonical_label: string, knowledge_item_id: ?int, course_id: ?int, alias: string, confidence: float}>
     * }
     */
    public function resolve(Tenant $tenant, string $message, ?int $tenantSiteId = null): array
    {
        $normalisedMessage = $this->normalizeAlias($message);

        if ($normalisedMessage === '') {
            return ['status' => 'none', 'hits' => []];
        }

        $aliases = $this->loadActiveAliases($tenant, $tenantSiteId);

        if ($aliases->isEmpty()) {
            return ['status' => 'none', 'hits' => []];
        }

        $exactHits = [];
        $aliasHits = [];
        $normalisedHits = [];

        $compactMessage = $this->compactNormalized($normalisedMessage);

        foreach ($aliases as $alias) {
            if ($alias->status !== KnowledgeAlias::STATUS_ACTIVE) {
                continue;
            }

            $aliasNorm = (string) $alias->alias_normalized;
            if ($aliasNorm === '') {
                $aliasNorm = $this->normalizeAlias((string) $alias->alias);
            }

            if ($aliasNorm === '') {
                continue;
            }

            $hit = $this->hitPayload($alias, 0.0);
            $compactAlias = $this->compactNormalized($aliasNorm);

            if ($normalisedMessage === $aliasNorm) {
                $hit['confidence'] = 1.0;
                $exactHits[] = $hit;
                continue;
            }

            if ($this->containsNormalizedPhrase($normalisedMessage, $aliasNorm)) {
                $hit['confidence'] = $this->confidenceForContainedAlias($normalisedMessage, $aliasNorm);
                $aliasHits[] = $hit;
                continue;
            }

            // Dash/space-unified compact match (cmsed ↔ cms ed) without requiring exact spacing.
            if ($compactAlias !== '' && $compactMessage === $compactAlias) {
                $hit['confidence'] = 0.95;
                $normalisedHits[] = $hit;
                continue;
            }

            if ($compactAlias !== '' && str_contains($compactMessage, $compactAlias) && mb_strlen($compactAlias) >= 3) {
                $hit['confidence'] = $this->confidenceForContainedAlias($compactMessage, $compactAlias) * 0.9;
                $normalisedHits[] = $hit;
            }
        }

        if ($exactHits !== []) {
            return $this->finalizeHits('exact', $exactHits);
        }

        if ($aliasHits !== []) {
            return $this->finalizeHits('alias', $aliasHits);
        }

        if ($normalisedHits !== []) {
            return $this->finalizeHits('normalised', $normalisedHits);
        }

        return ['status' => 'none', 'hits' => []];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createAlias(Tenant $tenant, array $data): KnowledgeAlias
    {
        $aliasText = trim((string) ($data['alias'] ?? ''));
        $canonical = trim((string) ($data['canonical_label'] ?? ''));

        if ($aliasText === '' || $canonical === '') {
            throw ValidationException::withMessages([
                'alias' => 'Alias and canonical_label are required.',
            ]);
        }

        $normalized = $this->normalizeAlias($aliasText);
        $tenantSiteId = array_key_exists('tenant_site_id', $data) ? $data['tenant_site_id'] : null;
        $tenantSiteId = $tenantSiteId !== null ? (int) $tenantSiteId : null;

        // Duplicate normalised aliases with the *same* canonical are rejected.
        // Different canonicals sharing an alias are allowed and resolve as ambiguous.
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

        $payload = [
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $tenantSiteId,
            'knowledge_item_id' => $data['knowledge_item_id'] ?? null,
            'canonical_label' => $canonical,
            'alias' => $aliasText,
            'alias_normalized' => $normalized,
            'locale' => $data['locale'] ?? null,
            'status' => $data['status'] ?? KnowledgeAlias::STATUS_ACTIVE,
            'priority' => (int) ($data['priority'] ?? 100),
        ];

        if (array_key_exists('course_id', $data) && \Illuminate\Support\Facades\Schema::hasColumn('knowledge_aliases', 'course_id')) {
            $payload['course_id'] = $data['course_id'];
        }

        return KnowledgeAlias::query()->create($payload);
    }

    /**
     * @return Collection<int, KnowledgeAlias>
     */
    private function loadActiveAliases(Tenant $tenant, ?int $tenantSiteId): Collection
    {
        return KnowledgeAlias::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', KnowledgeAlias::STATUS_ACTIVE)
            ->where(function ($query) use ($tenantSiteId): void {
                $query->whereNull('tenant_site_id');
                if ($tenantSiteId !== null) {
                    $query->orWhere('tenant_site_id', $tenantSiteId);
                }
            })
            ->orderByDesc('priority')
            ->get();
    }

    /**
     * Prefer longer alias matches; if 2+ different canonical_labels share the top confidence → ambiguous.
     *
     * @param  list<array{id: int, canonical_label: string, knowledge_item_id: ?int, course_id: ?int, alias: string, confidence: float}>  $hits
     * @return array{
     *     status: 'exact'|'alias'|'normalised'|'ambiguous'|'none',
     *     hits: list<array{id: int, canonical_label: string, knowledge_item_id: ?int, course_id: ?int, alias: string, confidence: float}>
     * }
     */
    private function finalizeHits(string $baseStatus, array $hits): array
    {
        usort($hits, static function (array $a, array $b): int {
            $lenCmp = mb_strlen($b['alias']) <=> mb_strlen($a['alias']);
            if ($lenCmp !== 0) {
                return $lenCmp;
            }

            return $b['confidence'] <=> $a['confidence'];
        });

        // Keep hits at the maximum confidence after length preference.
        $maxConfidence = max(array_map(static fn (array $h): float => $h['confidence'], $hits));
        $atMax = array_values(array_filter(
            $hits,
            static fn (array $hit): bool => abs($hit['confidence'] - $maxConfidence) < 0.0001,
        ));

        // Prefer longer among max-confidence set.
        usort($atMax, static fn (array $a, array $b): int => mb_strlen($b['alias']) <=> mb_strlen($a['alias']));
        $longestAtMax = mb_strlen($atMax[0]['alias']);
        $preferred = array_values(array_filter(
            $atMax,
            static fn (array $hit): bool => mb_strlen($hit['alias']) === $longestAtMax,
        ));

        $canonicals = [];
        foreach ($preferred as $hit) {
            $canonicals[$hit['canonical_label']] = true;
        }

        if (count($canonicals) > 1) {
            return ['status' => 'ambiguous', 'hits' => $preferred];
        }

        // Deduplicate by canonical_label, keep highest confidence.
        $unique = [];
        foreach ($hits as $hit) {
            $key = $hit['canonical_label'];
            if (! isset($unique[$key]) || $hit['confidence'] > $unique[$key]['confidence']) {
                $unique[$key] = $hit;
            }
        }

        return [
            'status' => $baseStatus,
            'hits' => array_values($unique),
        ];
    }

    /**
     * @return array{id: int, canonical_label: string, knowledge_item_id: ?int, course_id: ?int, alias: string, confidence: float}
     */
    private function hitPayload(KnowledgeAlias $alias, float $confidence): array
    {
        return [
            'id' => (int) $alias->id,
            'canonical_label' => (string) $alias->canonical_label,
            'knowledge_item_id' => $alias->knowledge_item_id !== null ? (int) $alias->knowledge_item_id : null,
            'course_id' => isset($alias->course_id) && $alias->course_id !== null ? (int) $alias->course_id : null,
            'alias' => (string) $alias->alias,
            'confidence' => $confidence,
        ];
    }

    private function containsNormalizedPhrase(string $haystack, string $needle): bool
    {
        if ($needle === '' || mb_strlen($needle) < 1) {
            return false;
        }

        return (bool) preg_match(
            '/(?:^|\s)'.preg_quote($needle, '/').'(?:\s|$)/u',
            $haystack,
        );
    }

    private function compactNormalized(string $normalized): string
    {
        return preg_replace('/\s+/u', '', $normalized) ?? $normalized;
    }

    private function confidenceForContainedAlias(string $haystack, string $needle): float
    {
        $hayLen = max(mb_strlen($haystack), 1);
        $needleLen = mb_strlen($needle);
        $ratio = min(1.0, $needleLen / $hayLen);

        // Longer aliases score higher; floor so short noise tokens do not dominate.
        return round(0.55 + (0.4 * $ratio), 4);
    }
}
