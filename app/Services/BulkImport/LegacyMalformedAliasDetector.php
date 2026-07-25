<?php

namespace App\Services\BulkImport;

use App\Models\KnowledgeAlias;
use App\Models\Tenant;
use App\Models\TenantSite;
use Illuminate\Support\Collection;

/**
 * Detects legacy combined/malformed alias rows without disabling them.
 */
class LegacyMalformedAliasDetector
{
    /** @var list<string> */
    private const KNOWN_CMS_ED_FRAGMENTS = [
        'cms ed',
        'cmsed',
        'cms-ed',
        'cms course',
        'primary health care',
        'community medical service and essential drugs',
        'cms ki fee',
        'cms ed fee',
        'cms ed fees',
        'cmsed fee',
        'cmsed fees',
    ];

    public function __construct(
        private readonly RowNormalizer $normalizer,
    ) {}

    /**
     * @param  list<string>  $importedAliasTexts
     * @return list<array<string, mixed>>
     */
    public function detect(Tenant $tenant, ?TenantSite $site, array $importedAliasTexts = []): array
    {
        $importedNormalized = collect($importedAliasTexts)
            ->map(fn (string $alias): string => $this->normalizer->normalizeAlias($alias))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $query = KnowledgeAlias::query()->where('tenant_id', $tenant->id);
        if ($site !== null) {
            $query->where(function ($builder) use ($site): void {
                $builder->whereNull('tenant_site_id')->orWhere('tenant_site_id', $site->id);
            });
        }

        /** @var Collection<int, KnowledgeAlias> $aliases */
        $aliases = $query->get();
        $findings = [];

        foreach ($aliases as $alias) {
            if (! $this->looksMalformed((string) $alias->alias, $importedNormalized)) {
                continue;
            }

            $findings[] = [
                'tenant_id' => (int) $tenant->id,
                'tenant_name' => $tenant->name,
                'tenant_site_id' => $alias->tenant_site_id,
                'site_name' => $site?->name,
                'record_id' => (int) $alias->id,
                'uuid' => $alias->uuid,
                'alias_preview' => mb_substr((string) $alias->alias, 0, 120),
                'alias_length' => mb_strlen((string) $alias->alias),
                'status' => $alias->status,
                'recommended_action' => 'disable manually after successful import',
            ];
        }

        return $findings;
    }

    /**
     * @param  list<string>  $importedNormalized
     */
    public function looksMalformed(string $aliasText, array $importedNormalized = []): bool
    {
        $raw = trim($aliasText);
        if ($raw === '') {
            return false;
        }

        $normalized = $this->normalizer->normalizeAlias($raw);
        $length = mb_strlen($normalized);

        // Unusually long combined field.
        if ($length >= 80) {
            return true;
        }

        $hitCount = 0;
        foreach (self::KNOWN_CMS_ED_FRAGMENTS as $fragment) {
            if (str_contains($normalized, $fragment)) {
                $hitCount++;
            }
        }

        if ($hitCount >= 3) {
            return true;
        }

        // Multiple imported aliases appear as substrings of one legacy field.
        $importedHits = 0;
        foreach ($importedNormalized as $imported) {
            if ($imported !== '' && mb_strlen($imported) >= 4 && str_contains($normalized, $imported)) {
                $importedHits++;
            }
        }

        return $importedHits >= 4;
    }
}
