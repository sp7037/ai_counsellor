<?php

namespace App\Services\Knowledge;

use App\Models\Tenant;
use App\Models\TenantWidgetSettings;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves tenant contact channels for knowledge fallback / clarification flows.
 *
 * Contact fields are not present on tenant_widget_settings (welcome/launcher only).
 * Deployments should set WIDGET_KNOWLEDGE_FALLBACK_* / WIDGET_INQUIRY_FORM_URL env overrides;
 * config defaults are empty so no institution contacts are baked into the platform.
 */
class TenantContactResolver
{
    /**
     * Patterns that look like legacy baked institution defaults — never return these.
     *
     * @var list<string>
     */
    private const BAKED_DEFAULT_NEEDLES = [
        'irme.in',
        'info@irme',
        '7037444888',
        '+91-7037444888',
    ];

    /**
     * @return array{email: ?string, whatsapp: ?string, inquiry_form_url: ?string, response_time: ?string}
     */
    public function forTenant(Tenant $tenant, ?\App\Models\TenantSite $site = null): array
    {
        $fromCounsellor = app(CounsellorSettingsService::class)->publicContactPayload($tenant, $site);
        $fromWidget = $this->fromWidgetSettings($tenant);

        return [
            'email' => $this->pickContact(
                $fromCounsellor['email'] ?? null,
                $this->pickContact(
                    $fromWidget['email'] ?? null,
                    config('widget.knowledge_fallback.email'),
                ),
            ),
            'whatsapp' => $this->pickContact(
                $fromCounsellor['whatsapp'] ?? null,
                $this->pickContact(
                    $fromWidget['whatsapp'] ?? null,
                    config('widget.knowledge_fallback.whatsapp'),
                ),
            ),
            'inquiry_form_url' => $this->pickContact(
                $fromCounsellor['inquiry_form_url'] ?? null,
                $this->pickContact(
                    $fromWidget['inquiry_form_url'] ?? null,
                    config('widget.knowledge_fallback.inquiry_form_url')
                        ?: config('widget.inquiry_form.url'),
                ),
            ),
            'response_time' => $this->pickContact(
                $fromCounsellor['response_time'] ?? null,
                $this->pickContact(
                    $fromWidget['response_time'] ?? null,
                    config('widget.knowledge_fallback.response_time'),
                ),
            ),
        ];
    }

    /**
     * @param  array{email?: ?string, whatsapp?: ?string, inquiry_form_url?: ?string, response_time?: ?string}  $contacts
     */
    public function hasAnyContact(array $contacts): bool
    {
        foreach (['email', 'whatsapp', 'inquiry_form_url'] as $key) {
            $value = trim((string) ($contacts[$key] ?? ''));
            if ($value !== '' && ! $this->looksLikeBakedDefault($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{email?: ?string, whatsapp?: ?string, inquiry_form_url?: ?string, response_time?: ?string}
     */
    private function fromWidgetSettings(Tenant $tenant): array
    {
        if (! Schema::hasTable('tenant_widget_settings')) {
            return [];
        }

        $settings = TenantWidgetSettings::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        if ($settings === null) {
            return [];
        }

        $out = [];
        foreach (
            [
                'email' => ['contact_email', 'support_email', 'email'],
                'whatsapp' => ['contact_whatsapp', 'whatsapp', 'whatsapp_number'],
                'inquiry_form_url' => ['inquiry_form_url', 'enquiry_form_url', 'inquiry_url'],
                'response_time' => ['response_time', 'contact_response_time'],
            ] as $target => $columns
        ) {
            foreach ($columns as $column) {
                if (! Schema::hasColumn('tenant_widget_settings', $column)) {
                    continue;
                }
                $value = $settings->getAttribute($column);
                if (is_string($value) && trim($value) !== '') {
                    $out[$target] = trim($value);
                    break;
                }
            }
        }

        return $out;
    }

    private function pickContact(mixed $preferred, mixed $fallback): ?string
    {
        foreach ([$preferred, $fallback] as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $value = trim($candidate);
            if ($value === '' || $this->looksLikeBakedDefault($value)) {
                continue;
            }

            return $value;
        }

        return null;
    }

    private function looksLikeBakedDefault(string $value): bool
    {
        $lower = mb_strtolower($value);
        foreach (self::BAKED_DEFAULT_NEEDLES as $needle) {
            if (str_contains($lower, mb_strtolower($needle))) {
                return true;
            }
        }

        return false;
    }
}
