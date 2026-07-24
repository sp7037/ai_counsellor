<?php

namespace App\Services\Knowledge;

use App\Enums\Audit\AuditAction;
use App\Models\Tenant;
use App\Models\TenantSite;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Leads\LeadMobileNormalizer;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Tenant/site AI counsellor settings for P4B contact fallback and P4C progressive qualification.
 *
 * Effective resolution: site override → tenant metadata → platform config defaults.
 */
class CounsellorSettingsService
{
    public const META_CONTACT = 'knowledge_contact';

    public const META_PROGRESSIVE = 'progressive_qualification';

    public const MIN_FAILURE_THRESHOLD = 1;

    public const MAX_FAILURE_THRESHOLD = 10;

    /** @var list<string> */
    public const SUPPORTED_FIELDS = [
        'full_name',
        'mobile',
        'location',
        'interested_entity',
        'preferred_contact_time',
        'email',
        'start_timeline',
    ];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly LeadMobileNormalizer $mobileNormalizer,
    ) {}

    /**
     * @return array{
     *     knowledge_contact: array<string, mixed>,
     *     progressive_qualification: array<string, mixed>,
     *     sources: array<string, string>
     * }
     */
    public function effective(Tenant $tenant, ?TenantSite $site = null): array
    {
        $platformContact = $this->platformContactDefaults();
        $platformProgressive = $this->platformProgressiveDefaults();

        $tenantMeta = is_array($tenant->settings?->metadata) ? $tenant->settings->metadata : [];
        $tenantContact = is_array($tenantMeta[self::META_CONTACT] ?? null) ? $tenantMeta[self::META_CONTACT] : [];
        $tenantProgressive = is_array($tenantMeta[self::META_PROGRESSIVE] ?? null) ? $tenantMeta[self::META_PROGRESSIVE] : [];

        $siteContact = [];
        $siteProgressive = [];
        if ($site !== null && is_array($site->metadata)) {
            $siteContact = is_array($site->metadata[self::META_CONTACT] ?? null) ? $site->metadata[self::META_CONTACT] : [];
            $siteProgressive = is_array($site->metadata[self::META_PROGRESSIVE] ?? null) ? $site->metadata[self::META_PROGRESSIVE] : [];
        }

        $contact = array_replace($platformContact, $this->filterNulls($tenantContact), $this->filterNulls($siteContact));
        $progressive = array_replace($platformProgressive, $this->filterNulls($tenantProgressive), $this->filterNulls($siteProgressive));

        return [
            'knowledge_contact' => $contact,
            'progressive_qualification' => $progressive,
            'sources' => [
                'support_email' => $this->sourceLabel($siteContact, $tenantContact, 'support_email'),
                'whatsapp' => $this->sourceLabel($siteContact, $tenantContact, 'whatsapp'),
                'enquiry_url' => $this->sourceLabel($siteContact, $tenantContact, 'enquiry_url'),
                'contact_after_failures' => $this->sourceLabel($siteContact, $tenantContact, 'contact_after_failures'),
                'progressive_enabled' => $this->sourceLabel($siteProgressive, $tenantProgressive, 'enabled'),
                'field_order' => $this->sourceLabel($siteProgressive, $tenantProgressive, 'field_order'),
            ],
        ];
    }

    /**
     * Public-widget-safe subset (no secrets; contacts only when channel enabled).
     *
     * @return array{email: ?string, whatsapp: ?string, inquiry_form_url: ?string, response_time: ?string, contact_after_failures: int}
     */
    public function publicContactPayload(Tenant $tenant, ?TenantSite $site = null): array
    {
        $effective = $this->effective($tenant, $site);
        $contact = $effective['knowledge_contact'];
        $channels = is_array($contact['channels'] ?? null) ? $contact['channels'] : [];

        return [
            'email' => (($channels['email'] ?? true) && filled($contact['support_email'] ?? null))
                ? (string) $contact['support_email']
                : null,
            'whatsapp' => (($channels['whatsapp'] ?? true) && filled($contact['whatsapp'] ?? null))
                ? (string) $contact['whatsapp']
                : null,
            'inquiry_form_url' => (($channels['enquiry_url'] ?? true) && filled($contact['enquiry_url'] ?? null))
                ? (string) $contact['enquiry_url']
                : null,
            'response_time' => filled($contact['response_time'] ?? null) ? (string) $contact['response_time'] : null,
            'contact_after_failures' => (int) ($contact['contact_after_failures'] ?? 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateTenant(Tenant $tenant, array $input, User $actor): array
    {
        $settings = $tenant->settings()->firstOrCreate(['tenant_id' => $tenant->id]);
        $metadata = is_array($settings->metadata) ? $settings->metadata : [];

        $beforeKeys = array_keys(Arr::dot([
            self::META_CONTACT => $metadata[self::META_CONTACT] ?? [],
            self::META_PROGRESSIVE => $metadata[self::META_PROGRESSIVE] ?? [],
        ]));

        if (array_key_exists(self::META_CONTACT, $input)) {
            $metadata[self::META_CONTACT] = $this->validatedContact((array) $input[self::META_CONTACT]);
        }

        if (array_key_exists(self::META_PROGRESSIVE, $input)) {
            $metadata[self::META_PROGRESSIVE] = $this->validatedProgressive((array) $input[self::META_PROGRESSIVE]);
        }

        $settings->metadata = $metadata;
        $settings->save();

        $this->auditLogger->log(AuditAction::CounsellorSettingsUpdated, $settings, $tenant->id, [
            'scope' => 'tenant',
            'changed_fields' => $beforeKeys,
        ], $actor);

        return $this->effective($tenant->fresh(['settings']));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateSite(Tenant $tenant, TenantSite $site, array $input, User $actor): array
    {
        if ((int) $site->tenant_id !== (int) $tenant->id) {
            throw ValidationException::withMessages(['tenant_site_id' => 'Site does not belong to this tenant.']);
        }

        $metadata = is_array($site->metadata) ? $site->metadata : [];

        if (array_key_exists(self::META_CONTACT, $input)) {
            $metadata[self::META_CONTACT] = $this->validatedContact((array) $input[self::META_CONTACT]);
        }

        if (array_key_exists(self::META_PROGRESSIVE, $input)) {
            $metadata[self::META_PROGRESSIVE] = $this->validatedProgressive((array) $input[self::META_PROGRESSIVE]);
        }

        $site->metadata = $metadata;
        $site->save();

        $this->auditLogger->log(AuditAction::CounsellorSettingsUpdated, $site, $tenant->id, [
            'scope' => 'site',
            'tenant_site_id' => $site->id,
            'changed_fields' => array_keys($input),
        ], $actor);

        return $this->effective($tenant->fresh(['settings']), $site->fresh());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validatedContact(array $input): array
    {
        $email = trim((string) ($input['support_email'] ?? ''));
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['support_email' => 'Contact email must be a valid email address.']);
        }

        $whatsapp = trim((string) ($input['whatsapp'] ?? ''));
        if ($whatsapp !== '') {
            $normalized = $this->mobileNormalizer->extractFromMessage('mobile '.$whatsapp);
            if (! ($normalized['valid'] ?? false) || ($normalized['canonical'] ?? null) === null) {
                $digits = preg_replace('/\D+/', '', $whatsapp) ?? '';
                if (strlen($digits) < 8 || strlen($digits) > 15) {
                    throw ValidationException::withMessages(['whatsapp' => 'Contact number is not a valid phone number.']);
                }
            } else {
                $whatsapp = (string) $normalized['canonical'];
            }
        }

        $url = trim((string) ($input['enquiry_url'] ?? ''));
        if ($url !== '') {
            $this->assertSafeHttpUrl($url);
        }

        $threshold = (int) ($input['contact_after_failures'] ?? 2);
        if ($threshold < self::MIN_FAILURE_THRESHOLD || $threshold > self::MAX_FAILURE_THRESHOLD) {
            throw ValidationException::withMessages([
                'contact_after_failures' => 'Failure threshold must be between '
                    .self::MIN_FAILURE_THRESHOLD.' and '.self::MAX_FAILURE_THRESHOLD.'.',
            ]);
        }

        $channels = is_array($input['channels'] ?? null) ? $input['channels'] : [];

        return [
            'support_email' => $email !== '' ? $email : null,
            'whatsapp' => $whatsapp !== '' ? $whatsapp : null,
            'enquiry_url' => $url !== '' ? $url : null,
            'response_time' => filled($input['response_time'] ?? null) ? trim((string) $input['response_time']) : null,
            'human_help_wording' => filled($input['human_help_wording'] ?? null)
                ? trim((string) $input['human_help_wording'])
                : null,
            'contact_after_failures' => $threshold,
            'channels' => [
                'email' => (bool) ($channels['email'] ?? true),
                'whatsapp' => (bool) ($channels['whatsapp'] ?? true),
                'enquiry_url' => (bool) ($channels['enquiry_url'] ?? true),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validatedProgressive(array $input): array
    {
        $fieldOrder = array_values(array_filter(
            array_map('strval', (array) ($input['field_order'] ?? config('leads.progressive.field_order', []))),
        ));
        $required = array_values(array_filter(array_map('strval', (array) ($input['required_fields'] ?? []))));
        $optional = array_values(array_filter(array_map('strval', (array) ($input['optional_fields'] ?? []))));
        $disabled = array_values(array_filter(array_map('strval', (array) ($input['disabled_fields'] ?? []))));
        $contactReady = array_values(array_filter(array_map('strval', (array) ($input['contact_ready_fields'] ?? []))));

        foreach ([$fieldOrder, $required, $optional, $disabled, $contactReady] as $list) {
            foreach ($list as $field) {
                if (! in_array($field, self::SUPPORTED_FIELDS, true)) {
                    throw ValidationException::withMessages(['field_order' => "Unsupported field: {$field}"]);
                }
            }
        }

        if (count($fieldOrder) !== count(array_unique($fieldOrder))) {
            throw ValidationException::withMessages(['field_order' => 'Field order must not contain duplicates.']);
        }

        foreach ($required as $field) {
            if (in_array($field, $disabled, true)) {
                throw ValidationException::withMessages([
                    'required_fields' => "Field {$field} cannot be both required and disabled.",
                ]);
            }
        }

        $reask = (int) ($input['reask_after_visitor_turns'] ?? config('leads.progressive.reask_after_visitor_turns', 2));
        if ($reask < 1 || $reask > 20) {
            throw ValidationException::withMessages(['reask_after_visitor_turns' => 'Re-ask interval must be between 1 and 20.']);
        }

        return [
            'enabled' => (bool) ($input['enabled'] ?? true),
            'activation_policy' => (string) ($input['activation_policy'] ?? 'after_knowledge_answer'),
            'field_order' => $fieldOrder !== [] ? $fieldOrder : config('leads.progressive.field_order', self::SUPPORTED_FIELDS),
            'required_fields' => $required !== [] ? $required : config('leads.progressive.required_fields', ['full_name', 'mobile']),
            'optional_fields' => $optional,
            'disabled_fields' => $disabled,
            'contact_ready_fields' => $contactReady !== [] ? $contactReady : config('leads.progressive.contact_ready_fields', ['full_name', 'mobile']),
            'reask_after_visitor_turns' => $reask,
            'email_required' => (bool) ($input['email_required'] ?? false),
            'preferred_contact_time_required' => (bool) ($input['preferred_contact_time_required'] ?? false),
        ];
    }

    private function assertSafeHttpUrl(string $url): void
    {
        $lower = mb_strtolower($url);
        if (str_starts_with($lower, 'javascript:') || str_starts_with($lower, 'data:') || str_starts_with($lower, 'vbscript:')) {
            throw ValidationException::withMessages(['enquiry_url' => 'Unsafe URL scheme is not permitted.']);
        }

        if (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $url)) {
            throw ValidationException::withMessages(['enquiry_url' => 'Enquiry URL must be a valid HTTP or HTTPS URL.']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function platformContactDefaults(): array
    {
        return [
            'support_email' => config('widget.knowledge_fallback.email') ?: null,
            'whatsapp' => config('widget.knowledge_fallback.whatsapp') ?: null,
            'enquiry_url' => config('widget.knowledge_fallback.inquiry_form_url')
                ?: config('widget.inquiry_form.url')
                ?: null,
            'response_time' => config('widget.knowledge_fallback.response_time') ?: null,
            'human_help_wording' => null,
            'contact_after_failures' => 2,
            'channels' => ['email' => true, 'whatsapp' => true, 'enquiry_url' => true],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function platformProgressiveDefaults(): array
    {
        return [
            'enabled' => (bool) config('leads.progressive.enabled', true),
            'activation_policy' => 'after_knowledge_answer',
            'field_order' => config('leads.progressive.field_order', self::SUPPORTED_FIELDS),
            'required_fields' => config('leads.progressive.required_fields', ['full_name', 'mobile']),
            'optional_fields' => config('leads.progressive.optional_fields', []),
            'disabled_fields' => [],
            'contact_ready_fields' => config('leads.progressive.contact_ready_fields', ['full_name', 'mobile']),
            'reask_after_visitor_turns' => (int) config('leads.progressive.reask_after_visitor_turns', 2),
            'email_required' => (bool) config('leads.progressive.email_required', false),
            'preferred_contact_time_required' => (bool) config('leads.progressive.preferred_contact_time_required', false),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function filterNulls(array $input): array
    {
        return array_filter($input, static fn ($value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $tenant
     */
    private function sourceLabel(array $site, array $tenant, string $key): string
    {
        if (array_key_exists($key, $site) && $site[$key] !== null) {
            return 'site override';
        }

        if (array_key_exists($key, $tenant) && $tenant[$key] !== null) {
            return 'tenant';
        }

        return 'platform default';
    }
}
