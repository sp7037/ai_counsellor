<?php

namespace App\Services\Widget;

class OriginValidator
{
    public function extractOriginDomain(?string $origin, ?string $referer = null): ?string
    {
        if ($origin !== null && trim($origin) !== '') {
            return $this->extractHttpDomain($origin, false);
        }

        return $this->extractHttpDomain($referer, true);
    }

    public function extractOriginHeaderDomain(?string $origin): ?string
    {
        return $this->extractHttpDomain($origin, false);
    }

    public function extractRefererDomain(?string $referer): ?string
    {
        return $this->extractHttpDomain($referer, true);
    }

    private function extractHttpDomain(?string $candidate, bool $allowPath): ?string
    {
        if ($candidate === null || trim($candidate) === '') {
            return null;
        }

        $candidate = trim($candidate);
        $parts = parse_url($candidate);

        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ! is_string($parts['host'] ?? null)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');

        if (! $allowPath && ! in_array($path, ['', '/'], true)) {
            return null;
        }

        return strtolower($parts['host']);
    }

    public function isAllowedLocalOrigin(?string $origin): bool
    {
        $configured = config('widget.allow_local_origins');

        if ($configured === null) {
            $allowed = app()->environment('local', 'testing');
        } else {
            $allowed = filter_var($configured, FILTER_VALIDATE_BOOL);
        }

        if (! $allowed) {
            return false;
        }

        if ($origin === null) {
            return false;
        }

        return in_array($origin, config('widget.local_origins', []), true);
    }

    public function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = rtrim($domain, '/');
        $domain = explode('/', $domain)[0];
        $domain = explode(':', $domain)[0];

        if ($domain === '' || str_contains($domain, '*')) {
            return '';
        }

        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }

        return $domain;
    }

    public function matchesAllowedDomain(string $allowedDomain, string $originHost): bool
    {
        return $this->normalizeDomain($allowedDomain) === $this->normalizeDomain($originHost);
    }
}
