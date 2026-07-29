<?php

namespace App\Services\Leads;

use App\Enums\Conversations\ConversationMode;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Tenant;

/**
 * Single source of truth for confirmed visitor profile fields used by
 * personalisation, lead capture, completion, handoff, and diagnostics.
 *
 * Precedence (confirmed structured data only):
 * 1. Current conversation active lead (tenant/site scoped)
 * 2. Newly extracted + validated values from the latest message
 * 3. Missing
 *
 * Ordinary text mentions are never treated as confirmed identity unless
 * LeadNameGuard / LeadMobileNormalizer safe extraction rules accept them.
 */
class VisitorProfileResolutionService
{
    public function __construct(
        private readonly LeadNameGuard $nameGuard,
        private readonly LeadIdentityResolver $identity,
    ) {}

    /**
     * @param  array<string, mixed>  $extracted  Optional newly extracted turn values
     * @return array{
     *     full_name: ?string,
     *     full_name_source: ?string,
     *     mobile: ?string,
     *     mobile_source: ?string,
     *     location: ?string,
     *     location_source: ?string,
     *     interested_entity: ?string,
     *     interested_entity_source: ?string,
     *     known_fields: list<string>,
     *     missing_required_fields: list<string>,
     *     next_missing_required_field: ?string,
     *     lead_complete: bool,
     *     handoff_eligible: bool,
     *     handoff_requested: bool,
     *     conversation_mode: ?string,
     *     restored_session: bool,
     *     conversation_restarted: bool,
     *     tenant_id: ?int,
     *     tenant_site_id: ?int,
     *     lead_id: ?int
     * }
     */
    public function resolve(
        Tenant $tenant,
        ?Conversation $conversation,
        ?Lead $lead = null,
        array $extracted = [],
        array $options = [],
    ): array {
        $conversation?->loadMissing('lead');
        $lead ??= $conversation?->lead;

        if ($lead !== null && (int) $lead->tenant_id !== (int) $tenant->id) {
            $lead = null;
        }

        if ($lead !== null
            && $conversation?->tenant_site_id !== null
            && $lead->tenant_site_id !== null
            && (int) $lead->tenant_site_id !== (int) $conversation->tenant_site_id
        ) {
            // Cross-site lead must not supply personal fields for this conversation.
            $lead = null;
        }

        $meta = is_array($lead?->metadata) ? $lead->metadata : [];

        [$fullName, $fullNameSource] = $this->resolveName($lead, $extracted);
        [$mobile, $mobileSource] = $this->resolveMobile($lead, $extracted);
        [$location, $locationSource] = $this->resolveLocation($lead, $meta, $extracted);
        [$entity, $entitySource] = $this->resolveEntity($lead, $extracted);

        $known = [];
        if ($fullName !== null) {
            $known[] = 'full_name';
        }
        if ($mobile !== null) {
            $known[] = 'mobile';
        }
        if ($location !== null) {
            $known[] = 'location';
        }
        if ($entity !== null) {
            $known[] = 'interested_entity';
        }
        if (filled($lead?->email) || filled($extracted['email'] ?? null)) {
            $known[] = 'email';
        }
        if (filled($meta['preferred_contact_time'] ?? null) || filled($extracted['metadata']['preferred_contact_time'] ?? null)) {
            $known[] = 'preferred_contact_time';
        }
        if (filled($meta['timeline'] ?? null) || filled($extracted['metadata']['timeline'] ?? null)) {
            $known[] = 'start_timeline';
        }
        if (filled($meta['class_12_passing_year'] ?? null) || filled($extracted['metadata']['class_12_passing_year'] ?? null)) {
            $known[] = 'class_12_passing_year';
        }
        if (filled($meta['class_12_subjects'] ?? null) || filled($extracted['metadata']['class_12_subjects'] ?? null)) {
            $known[] = 'class_12_subjects';
        }
        $known = array_values(array_unique($known));

        $required = $this->requiredFields($tenant);
        $missingRequired = array_values(array_filter(
            $required,
            static fn (string $field): bool => ! in_array($field, $known, true),
        ));

        $mode = $conversation?->mode;
        $handoffRequested = $mode === ConversationMode::HandoffRequested
            || $mode === ConversationMode::Human;
        $handoffEligible = $handoffRequested
            || (bool) ($options['handoff_eligible'] ?? false);

        return [
            'full_name' => $fullName,
            'full_name_source' => $fullNameSource,
            'mobile' => $mobile,
            'mobile_source' => $mobileSource,
            'location' => $location,
            'location_source' => $locationSource,
            'interested_entity' => $entity,
            'interested_entity_source' => $entitySource,
            'known_fields' => $known,
            'missing_required_fields' => $missingRequired,
            'next_missing_required_field' => $missingRequired[0] ?? null,
            'lead_complete' => $missingRequired === [],
            'handoff_eligible' => $handoffEligible,
            'handoff_requested' => $handoffRequested,
            'conversation_mode' => $mode?->value,
            'restored_session' => (bool) ($options['restored_session'] ?? false),
            'conversation_restarted' => (bool) ($options['conversation_restarted'] ?? false),
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $conversation?->tenant_site_id ?? $lead?->tenant_site_id,
            'lead_id' => $lead?->id,
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveName(?Lead $lead, array $extracted): array
    {
        $fromExtracted = $extracted['full_name'] ?? null;
        if (is_string($fromExtracted) && ! $this->nameGuard->isWeakLeadName($fromExtracted)) {
            return [trim($fromExtracted), 'latest_message_extraction'];
        }

        $fromLead = $lead?->full_name;
        if (! $this->nameGuard->isWeakLeadName($fromLead)) {
            return [trim((string) $fromLead), 'conversation_lead'];
        }

        return [null, null];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveMobile(?Lead $lead, array $extracted): array
    {
        $fromExtracted = $extracted['mobile'] ?? null;
        if (is_string($fromExtracted) && $fromExtracted !== '') {
            $normalized = $this->identity->normalizeMobile($fromExtracted) ?? trim($fromExtracted);
            if ($normalized !== '') {
                return [$normalized, 'latest_message_extraction'];
            }
        }

        if (filled($lead?->mobile)) {
            return [trim((string) $lead->mobile), 'conversation_lead'];
        }

        return [null, null];
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveLocation(?Lead $lead, array $meta, array $extracted): array
    {
        $fromExtracted = $extracted['location'] ?? null;
        if (is_string($fromExtracted) && trim($fromExtracted) !== '' && trim($fromExtracted) !== 'Nearby area') {
            return [trim($fromExtracted), 'latest_message_extraction'];
        }

        $provenance = (string) ($meta['location_provenance'] ?? '');
        if ($provenance === 'requested_service_location') {
            // Availability city is not residence.
        } elseif (filled($lead?->location) && $lead->location !== 'Nearby area') {
            $source = trim((string) ($meta['location_source'] ?? $provenance));

            return [
                trim((string) $lead->location),
                $source !== '' ? $source : 'conversation_lead',
            ];
        } elseif (filled($meta['city_state'] ?? null) && $provenance !== 'requested_service_location') {
            return [trim((string) $meta['city_state']), 'lead_metadata_city_state'];
        }

        return [null, null];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveEntity(?Lead $lead, array $extracted): array
    {
        $fromExtracted = $extracted['programme_interest']
            ?? $extracted['service_interest']
            ?? null;
        if (is_string($fromExtracted) && trim($fromExtracted) !== '') {
            return [trim($fromExtracted), 'latest_message_extraction'];
        }

        if (filled($lead?->programme_interest)) {
            return [trim((string) $lead->programme_interest), 'conversation_lead'];
        }
        if (filled($lead?->service_interest)) {
            return [trim((string) $lead->service_interest), 'conversation_lead'];
        }

        return [null, null];
    }

    /**
     * @return list<string>
     */
    private function requiredFields(Tenant $tenant): array
    {
        $metadata = is_array($tenant->settings?->metadata) ? $tenant->settings->metadata : [];
        $cfg = is_array($metadata['progressive_qualification'] ?? null)
            ? $metadata['progressive_qualification']
            : [];

        if (is_array($cfg['required_fields'] ?? null) && $cfg['required_fields'] !== []) {
            return $this->withEducationClass12Fields(array_values(array_map('strval', $cfg['required_fields'])));
        }

        if (filled($metadata['lead_required_fields'] ?? null)) {
            $raw = $metadata['lead_required_fields'];
            $parts = is_array($raw) ? $raw : (preg_split('/[|,]+/', (string) $raw) ?: []);
            $map = [
                'name' => 'full_name',
                'full_name' => 'full_name',
                'mobile' => 'mobile',
                'city' => 'location',
                'location' => 'location',
                'course' => 'interested_entity',
                'interested_entity' => 'interested_entity',
                'passing_year' => 'class_12_passing_year',
                'class_12_passing_year' => 'class_12_passing_year',
                '12th_year' => 'class_12_passing_year',
                'subjects' => 'class_12_subjects',
                'class_12_subjects' => 'class_12_subjects',
                '12th_subjects' => 'class_12_subjects',
            ];
            $out = [];
            foreach ($parts as $part) {
                $key = strtolower(trim((string) $part));
                if (isset($map[$key])) {
                    $out[] = $map[$key];
                }
            }
            $out = array_values(array_unique($out));
            $out = $this->withEducationClass12Fields($out);
            if ($out !== []) {
                return $out;
            }
        }

        return array_values(array_map(
            'strval',
            (array) config('leads.progressive.required_fields', ['full_name', 'mobile']),
        ));
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function withEducationClass12Fields(array $fields): array
    {
        $fields = array_values(array_unique(array_map('strval', $fields)));

        if (in_array('location', $fields, true)
            && in_array('interested_entity', $fields, true)
            && ! in_array('class_12_passing_year', $fields, true)
            && ! in_array('class_12_subjects', $fields, true)
        ) {
            $insertAt = array_search('location', $fields, true);
            $insertAt = $insertAt === false ? count($fields) : $insertAt + 1;
            array_splice($fields, $insertAt, 0, ['class_12_passing_year', 'class_12_subjects']);
        }

        return $fields;
    }
}
