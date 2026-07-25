<?php

namespace App\Services\BulkImport;

use App\Services\Knowledge\KnowledgeAliasResolver;

class RowNormalizer
{
    public function __construct(
        private readonly KnowledgeAliasResolver $aliasResolver,
    ) {}

    /**
     * @param  array<string, string|null>  $row
     * @return array<string, string|null>
     */
    public function normalizeRow(array $row): array
    {
        $normalized = [];

        foreach ($row as $key => $value) {
            if ($key === '__row') {
                $normalized[$key] = $value;

                continue;
            }

            $normalized[$key] = $this->normalizeScalar($value);
        }

        return $normalized;
    }

    public function normalizeScalar(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return $value === '' ? null : $value;
    }

    public function normalizeAlias(?string $alias): ?string
    {
        if ($alias === null || trim($alias) === '') {
            return null;
        }

        return $this->aliasResolver->normalizeAlias($alias);
    }

    public function normalizeCourseCode(?string $courseCode): ?string
    {
        $courseCode = $this->normalizeScalar($courseCode);

        if ($courseCode === null) {
            return null;
        }

        $upper = strtoupper($courseCode);

        if (in_array($upper, ['CMS-ED', 'CMSED', 'CMS ED'], true)) {
            return 'CMS-ED';
        }

        $aliasNorm = $this->normalizeAlias($courseCode) ?? '';

        if (in_array($aliasNorm, ['cms ed', 'cmsed'], true)) {
            return 'CMS-ED';
        }

        if (str_contains($aliasNorm, 'primary health care')) {
            return 'CMS-ED';
        }

        return $upper;
    }

    /**
     * Normalize a host/domain for matching (irme.in, https://www.irme.in/, etc.).
     */
    public function normalizeDomain(?string $domain): ?string
    {
        $domain = $this->normalizeScalar($domain);
        if ($domain === null) {
            return null;
        }

        $domain = mb_strtolower($domain);
        $domain = preg_replace('#^https?://#i', '', $domain) ?? $domain;
        $domain = preg_replace('#^//#', '', $domain) ?? $domain;
        $domain = explode('/', $domain)[0] ?? $domain;
        $domain = explode('?', $domain)[0] ?? $domain;
        $domain = explode('#', $domain)[0] ?? $domain;
        $domain = rtrim($domain, '.');

        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }

        $domain = trim($domain);

        return $domain === '' ? null : $domain;
    }

    public function normalizeInstitutionName(?string $name): ?string
    {
        $name = $this->normalizeScalar($name);
        if ($name === null) {
            return null;
        }

        $name = mb_strtolower($name);
        $name = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $name) ?? $name;
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

        return trim($name) === '' ? null : trim($name);
    }

    public function normalizePlace(?string $value): ?string
    {
        return $this->normalizeInstitutionName($value);
    }

    public function parseAmountMinor(?string $minorUnits, ?string $rupees): ?int
    {
        if ($minorUnits !== null && $minorUnits !== '') {
            $minor = filter_var($minorUnits, FILTER_VALIDATE_INT);

            return $minor === false ? null : $minor;
        }

        if ($rupees === null || $rupees === '') {
            return null;
        }

        $clean = str_replace([',', ' '], '', $rupees);
        $clean = preg_replace('/[^\d.]/', '', $clean) ?? '';

        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }

        return (int) round(((float) $clean) * 100);
    }

    public function parseBool(?string $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        return in_array(strtolower($value), ['1', 'true', 'yes', 'y'], true);
    }
}
