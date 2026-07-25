<?php

namespace App\Services\Leads;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Tenant;

class LeadIdentityResolver
{
    public function normalizeMobile(?string $mobile): ?string
    {
        if ($mobile === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $mobile) ?? '';

        if ($digits === '') {
            return null;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        if (! preg_match('/^[6-9]\d{9}$/', $digits)) {
            return null;
        }

        return $digits;
    }

    public function normalizeEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $email = strtolower(trim($email));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $email;
    }

    public function findByMobile(Tenant $tenant, ?string $mobile, ?int $tenantSiteId = null): ?Lead
    {
        $normalized = $this->normalizeMobile($mobile);

        if ($normalized === null) {
            return null;
        }

        $matches = Lead::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->whereNotNull('mobile')
            ->get()
            ->filter(fn (Lead $lead) => $this->normalizeMobile($lead->mobile) === $normalized)
            ->values();

        if ($matches->isEmpty()) {
            return null;
        }

        if ($tenantSiteId !== null) {
            $sameSite = $matches->first(
                fn (Lead $lead) => $lead->tenant_site_id === null
                    || (int) $lead->tenant_site_id === (int) $tenantSiteId,
            );

            return $sameSite;
        }

        return $matches->first();
    }

    public function findByEmail(Tenant $tenant, ?string $email, ?int $tenantSiteId = null): ?Lead
    {
        $normalized = $this->normalizeEmail($email);

        if ($normalized === null) {
            return null;
        }

        $matches = Lead::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->whereNotNull('email')
            ->get()
            ->filter(fn (Lead $lead) => $this->normalizeEmail($lead->email) === $normalized)
            ->values();

        if ($matches->isEmpty()) {
            return null;
        }

        if ($tenantSiteId !== null) {
            $sameSite = $matches->first(
                fn (Lead $lead) => $lead->tenant_site_id === null
                    || (int) $lead->tenant_site_id === (int) $tenantSiteId,
            );

            return $sameSite;
        }

        return $matches->first();
    }

    public function resolve(
        Tenant $tenant,
        ?string $mobile = null,
        ?string $email = null,
        ?Conversation $conversation = null,
    ): ?Lead {
        $siteId = $conversation?->tenant_site_id;
        $mobileLead = $this->findByMobile($tenant, $mobile, $siteId !== null ? (int) $siteId : null);

        if ($mobileLead !== null) {
            return $mobileLead;
        }

        $emailLead = $this->findByEmail($tenant, $email, $siteId !== null ? (int) $siteId : null);

        if ($emailLead !== null) {
            return $emailLead;
        }

        if ($conversation !== null) {
            $conversation->loadMissing('lead');

            if ($conversation->lead !== null && ! $conversation->lead->trashed()) {
                return $conversation->lead;
            }
        }

        return null;
    }

    public function linkConversation(Conversation $conversation, Lead $lead): void
    {
        if ($conversation->tenant_id !== $lead->tenant_id) {
            return;
        }

        $previousLead = $conversation->lead;

        Conversation::withoutGlobalScopes()
            ->where('tenant_id', $conversation->tenant_id)
            ->where('id', $conversation->id)
            ->update(['lead_id' => $lead->id]);

        if (blank($lead->conversation_id)) {
            $lead->update(['conversation_id' => $conversation->id]);
        }

        if ($previousLead !== null && $previousLead->id !== $lead->id) {
            $this->transferMissingContactDetails($lead, $previousLead);
        }
    }

    private function transferMissingContactDetails(Lead $target, Lead $source): void
    {
        $updates = [];
        $metadata = is_array($target->metadata) ? $target->metadata : [];
        $sourceMetadata = is_array($source->metadata) ? $source->metadata : [];

        if (blank($target->location)
            && filled($source->location)
            && $source->location !== 'Nearby area'
            && $this->sameSiteOrUnscoped($target, $source)) {
            $updates['location'] = $source->location;
        }

        if (blank($target->state) && filled($source->state) && $this->sameSiteOrUnscoped($target, $source)) {
            $updates['state'] = $source->state;
        }

        if (blank($metadata['city_state'] ?? null)
            && filled($sourceMetadata['city_state'] ?? null)
            && $this->sameSiteOrUnscoped($target, $source)) {
            $metadata['city_state'] = $sourceMetadata['city_state'];
        }

        if ($this->sameSiteOrUnscoped($target, $source)) {
            foreach (['location_source', 'location_provenance', 'location_consented', 'geo_latitude', 'geo_longitude'] as $key) {
                if (blank($metadata[$key] ?? null) && filled($sourceMetadata[$key] ?? null)) {
                    $metadata[$key] = $sourceMetadata[$key];
                }
            }
        }

        if ($updates === [] && $metadata === ($target->metadata ?? [])) {
            return;
        }

        $target->fill($updates);
        $target->metadata = $metadata;
        $target->save();
    }

    private function sameSiteOrUnscoped(Lead $target, Lead $source): bool
    {
        $targetSite = $target->tenant_site_id ?? null;
        $sourceSite = $source->tenant_site_id ?? null;

        if ($targetSite === null || $sourceSite === null) {
            return true;
        }

        return (int) $targetSite === (int) $sourceSite;
    }
}
