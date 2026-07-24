<?php

namespace App\Services\Leads;

use App\Enums\Conversations\MessageRole;
use App\Enums\Leads\LeadSource;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Tenant;

class ChatLeadExtractionService
{
    public function __construct(
        private readonly LeadCreationService $creation,
        private readonly LeadMetadataUpdateService $metadataUpdate,
        private readonly LeadNameGuard $nameGuard,
        private readonly LeadIdentityResolver $identity,
        private readonly LeadMobileNormalizer $mobileNormalizer,
    ) {}

    public function processMessage(Tenant $tenant, Conversation $conversation, string $message): ?Lead
    {
        $extracted = $this->extractFromMessage($message);
        $extracted = $this->applyTenantAliasProgramme($tenant, $conversation, $message, $extracted);

        $conversation->loadMissing('lead');

        if ($extracted === []) {
            if ($conversation->lead === null && $this->shouldEnsureLeadForEngagement($conversation, $message)) {
                return $this->creation->create(
                    $tenant,
                    LeadSource::WidgetConversation,
                    [
                        'conversation_id' => $conversation->id,
                        'programme_interest' => $this->detectProgrammeInterest($conversation, $message),
                        'enquiry_summary' => $this->buildEngagementSummary($conversation, $message),
                    ],
                    sourceReference: 'chat:'.$conversation->uuid,
                );
            }

            return $conversation->lead;
        }

        $matched = $this->identity->resolve(
            $tenant,
            $extracted['mobile'] ?? null,
            $extracted['email'] ?? null,
            $conversation,
        );

        if ($matched !== null && $this->hasResolvableIdentity($extracted, $matched, $conversation)) {
            if ($conversation->lead_id !== $matched->id) {
                $this->identity->linkConversation($conversation, $matched);
            }

            return $this->metadataUpdate->mergeExtractedData($matched, $extracted, [
                'source' => 'widget_chat',
                'log_identity_match' => $conversation->lead_id !== $matched->id
                    || $this->identity->normalizeMobile($extracted['mobile'] ?? null) !== null
                    || $this->identity->normalizeEmail($extracted['email'] ?? null) !== null,
                'conversation_id' => $conversation->id,
                'match_type' => $this->resolveMatchType($extracted),
                'enquiry_summary_append' => $this->buildEnquirySummary($message, $extracted),
            ]);
        }

        if ($conversation->lead !== null) {
            return $this->metadataUpdate->mergeExtractedData($conversation->lead, $extracted, [
                'enquiry_summary_append' => $this->buildEnquirySummary($message, $extracted),
            ]);
        }

        if (! $this->shouldCreateLead($extracted, $message)) {
            return null;
        }

        return $this->creation->create(
            $tenant,
            LeadSource::WidgetConversation,
            array_merge([
                'conversation_id' => $conversation->id,
                'full_name' => $this->nameGuard->storedName($extracted['full_name'] ?? null),
                'mobile' => $extracted['mobile'] ?? null,
                'email' => $extracted['email'] ?? null,
                'country' => $extracted['country'] ?? null,
                'service_interest' => $extracted['service_interest'] ?? null,
                'programme_interest' => $extracted['programme_interest'] ?? null,
                'enquiry_summary' => $this->buildEnquirySummary($message, $extracted),
                'metadata' => $extracted['metadata'] ?? null,
            ], array_filter([
                'requested_human_contact' => ! empty($extracted['requested_human_contact']),
            ])),
            sourceReference: 'chat:'.$conversation->uuid,
        );
    }

    public function ensureWidgetLead(Tenant $tenant, Conversation $conversation): ?Lead
    {
        $conversation->loadMissing('lead');

        if ($conversation->lead !== null) {
            return $conversation->lead;
        }

        $latestMessage = (string) ($conversation->messages()
            ->where('role', MessageRole::Visitor->value)
            ->latest('id')
            ->value('body') ?? '');

        try {
            return $this->creation->create(
                $tenant,
                LeadSource::WidgetConversation,
                [
                    'conversation_id' => $conversation->id,
                    'programme_interest' => $this->detectProgrammeInterest($conversation, $latestMessage),
                    'enquiry_summary' => $this->buildEngagementSummary($conversation, $latestMessage),
                ],
                sourceReference: 'chat:'.$conversation->uuid,
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function extractFromMessage(string $message): array
    {
        $message = trim($message);

        if ($message === '') {
            return [];
        }

        $extracted = [];

        if (preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $message, $matches)) {
            $extracted['email'] = strtolower($matches[0]);
        }

        $mobile = $this->mobileNormalizer->extractFromMessage($message);
        if ($mobile['valid'] && $mobile['canonical'] !== null) {
            $extracted['mobile'] = $mobile['canonical'];
        }

        $extractedName = $this->nameGuard->extractFromMessage($message);

        if ($extractedName !== null) {
            $extracted['full_name'] = $extractedName;
        }

        if (preg_match('/\b(mbbs|bds|md|ms)\b/i', $message, $matches)) {
            // Medical abbreviations appearing in visitor text become programme labels.
            // Tenant course aliases are applied in processMessage via conversation tenant.
            $extracted['programme_interest'] = strtoupper($matches[1]);
            if (empty($extracted['service_interest'])) {
                $extracted['service_interest'] = 'Medical programme';
            }
        }

        $countries = [
            'georgia', 'philippines', 'russia', 'ukraine', 'kyrgyzstan', 'kazakhstan',
            'nepal', 'bangladesh', 'uzbekistan', 'armenia', 'belarus',
        ];

        foreach ($countries as $country) {
            if (stripos($message, $country) !== false) {
                $extracted['country'] = ucfirst($country);
                $extracted['metadata']['preferred_country'] = ucfirst($country);
                break;
            }
        }

        if (preg_match('/\bopen to suggestions\b/i', $message)) {
            $extracted['metadata']['country_preference'] = 'open_to_suggestions';
            $extracted['metadata']['preferred_country'] = 'Open to suggestions';
        }

        if (preg_match('/\b(?:budget|fee)\b[^.]{0,40}?(\d+(?:\.\d+)?\s*(?:lakh|lakhs|crore|crores)?)/i', $message, $matches)) {
            $extracted['metadata']['budget'] = trim($matches[0]);
        } elseif (preg_match('/\b(\d+(?:\.\d+)?\s*(?:lakh|lakhs|crore|crores))\b/i', $message, $matches)) {
            $extracted['metadata']['budget'] = trim($matches[1]);
        }

        if (preg_match('/neet\s*(?:score|marks)?\s*[:\-]?\s*(\d{2,3})/i', $message, $matches)) {
            $extracted['metadata']['neet_score'] = $matches[1];
            $extracted['metadata']['neet_status'] = 'scored';
        } elseif (preg_match('/\b(?:qualified|cleared|passed)\s+(?:in\s+)?neet\b/i', $message)) {
            $extracted['metadata']['neet_status'] = 'qualified';
        } elseif (preg_match('/\b(?:not\s+(?:appeared|given|attempted)|did not appear)\s+(?:for\s+)?neet\b/i', $message)) {
            $extracted['metadata']['neet_status'] = 'not_appeared';
        } elseif (preg_match('/\bneet\b/i', $message) && preg_match('/\b(?:not qualified|failed|could not clear)\b/i', $message)) {
            $extracted['metadata']['neet_status'] = 'not_qualified';
        }

        if (preg_match('/(?:pcb|class\s*12|12th).{0,25}?(\d{2,3})\s*(?:%|percent|marks)?/i', $message, $matches)) {
            $extracted['metadata']['class_12_pcb_marks'] = $matches[1];
        }

        if (preg_match('/\b(?:this year|next year|202[5-9]\s*(?:intake|session)?|urgent|asap|immediately|current session)\b/i', $message, $matches)) {
            $extracted['metadata']['timeline'] = trim($matches[0]);
        }

        if (preg_match('/\b(?:parent|guardian|mother|father)\b/i', $message)) {
            $extracted['metadata']['contact_preference'] = 'parent';
        } elseif (preg_match('/\b(?:student|myself|i am the student)\b/i', $message)) {
            $extracted['metadata']['contact_preference'] = 'student';
        }

        if (preg_match('/\b(?:documents ready|passport ready|transcripts ready|all documents)\b/i', $message)) {
            $extracted['metadata']['document_readiness'] = 'ready';
        } elseif (preg_match('/\b(?:documents not ready|need help with documents|no passport)\b/i', $message)) {
            $extracted['metadata']['document_readiness'] = 'not_ready';
        }

        if (preg_match('/\b(?:talk to counsellor|human help|call me|contact me|speak to counsellor|whatsapp|callback)\b/i', $message)) {
            $extracted['requested_human_contact'] = true;
        }

        if (preg_match('/\b(?:from|based in|located in|i am from|i am in|i live in|my city is)\s+([A-Za-z\p{L}][\p{L}\s]{1,40}?)(?:,\s*([A-Za-z\p{L}][\p{L}\s]{1,40}))?\b/iu', $message, $matches)) {
            $city = trim($matches[1]);
            $state = isset($matches[2]) ? trim($matches[2]) : null;
            $extracted['metadata']['city_state'] = $state ? $city.', '.$state : $city;
            $extracted['metadata']['location_provenance'] = 'visitor_declared_residence';

            if (blank($extracted['location'] ?? null)) {
                $extracted['location'] = $city;
            }
        } elseif (preg_match('/\b(?:main|mein)\s+([A-Za-z\p{L}][\p{L}\s]{1,40}?)\s+se\s+(?:hoon|hun|hu)\b/iu', $message, $matches)) {
            $city = trim($matches[1]);
            $extracted['location'] = $city;
            $extracted['metadata']['city_state'] = $city;
            $extracted['metadata']['location_provenance'] = 'visitor_declared_residence';
        }

        return $extracted;
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function hasResolvableIdentity(array $extracted, Lead $matched, Conversation $conversation): bool
    {
        if ($this->identity->normalizeMobile($extracted['mobile'] ?? null) !== null) {
            return true;
        }

        if ($this->identity->normalizeEmail($extracted['email'] ?? null) !== null) {
            return true;
        }

        return $conversation->lead_id !== null
            && $conversation->lead_id === $matched->id;
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function resolveMatchType(array $extracted): ?string
    {
        if ($this->identity->normalizeMobile($extracted['mobile'] ?? null) !== null) {
            return 'mobile';
        }

        if ($this->identity->normalizeEmail($extracted['email'] ?? null) !== null) {
            return 'email';
        }

        return 'conversation';
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function shouldCreateLead(array $extracted, string $message): bool
    {
        if (! empty($extracted['mobile']) || ! empty($extracted['email'])) {
            return true;
        }

        if (! empty($extracted['full_name']) && $this->hasCounsellingIntent($extracted, $message)) {
            return true;
        }

        if ($this->hasCounsellingIntent($extracted, $message)) {
            return true;
        }

        return ! empty($extracted['requested_human_contact']);
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function hasCounsellingIntent(array $extracted, string $message): bool
    {
        $haystack = strtolower(implode(' ', array_filter([
            $message,
            (string) ($extracted['programme_interest'] ?? ''),
            (string) ($extracted['service_interest'] ?? ''),
        ])));

        if (($extracted['programme_interest'] ?? null) !== null || ($extracted['service_interest'] ?? null) !== null) {
            return true;
        }

        return str_contains($haystack, 'medical abroad')
            || str_contains($haystack, 'study medicine')
            || (str_contains($haystack, 'abroad') && (
                str_contains($haystack, 'doctor')
                || str_contains($haystack, 'medicine')
                || str_contains($haystack, 'neet')
            ));
    }

    private function shouldEnsureLeadForEngagement(Conversation $conversation, string $message): bool
    {
        $threshold = (int) config('widget.contact_capture.name_mobile_after_visitor_messages', 1);
        $visitorMessages = $conversation->messages()
            ->where('role', MessageRole::Visitor->value)
            ->count();

        if ($visitorMessages < $threshold) {
            return false;
        }

        return $this->conversationHasProgrammeEnquiry($conversation, $message);
    }

    private function conversationHasProgrammeEnquiry(Conversation $conversation, string $latestMessage): bool
    {
        $text = strtolower($conversation->messages()
            ->where('role', MessageRole::Visitor->value)
            ->orderByDesc('id')
            ->limit(8)
            ->pluck('body')
            ->prepend($latestMessage)
            ->filter(fn ($body) => is_string($body) && trim($body) !== '')
            ->implode(' '));

        if ($this->hasCounsellingIntent([], $text)) {
            return true;
        }

        return preg_match('/\b(admission|eligibility|brochure|broucher|fee|course|apply|registration)\b/', $text) === 1;
    }

    private function detectProgrammeInterest(Conversation $conversation, string $latestMessage): ?string
    {
        $conversation->loadMissing('tenant');
        $tenant = $conversation->tenant;
        if ($tenant instanceof Tenant) {
            $alias = app(\App\Services\Knowledge\KnowledgeAliasResolver::class)
                ->resolve($tenant, $latestMessage, $conversation->tenant_site_id);
            if (in_array($alias['status'], ['exact', 'alias', 'normalised'], true) && ($alias['hits'][0]['canonical_label'] ?? null)) {
                return (string) $alias['hits'][0]['canonical_label'];
            }
        }

        $text = strtolower($conversation->messages()
            ->where('role', MessageRole::Visitor->value)
            ->orderByDesc('id')
            ->limit(8)
            ->pluck('body')
            ->prepend($latestMessage)
            ->filter(fn ($body) => is_string($body) && trim($body) !== '')
            ->implode(' '));

        if (preg_match('/\b(mbbs|bds|md|ms)\b/i', $text, $matches)) {
            return strtoupper($matches[1]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $extracted
     * @return array<string, mixed>
     */
    private function applyTenantAliasProgramme(
        Tenant $tenant,
        Conversation $conversation,
        string $message,
        array $extracted,
    ): array {
        $alias = app(\App\Services\Knowledge\KnowledgeAliasResolver::class)
            ->resolve($tenant, $message, $conversation->tenant_site_id);

        if (! in_array($alias['status'], ['exact', 'alias', 'normalised'], true)) {
            return $extracted;
        }

        $label = trim((string) ($alias['hits'][0]['canonical_label'] ?? ''));
        if ($label === '') {
            return $extracted;
        }

        $extracted['programme_interest'] = $extracted['programme_interest'] ?? $label;
        $extracted['service_interest'] = $extracted['service_interest'] ?? $label.' course';

        return $extracted;
    }

    private function buildEngagementSummary(Conversation $conversation, string $message): string
    {
        $recent = $conversation->messages()
            ->where('role', MessageRole::Visitor->value)
            ->orderByDesc('id')
            ->limit(3)
            ->pluck('body')
            ->reverse()
            ->filter(fn ($body) => is_string($body) && trim($body) !== '')
            ->values()
            ->all();

        $recent[] = trim($message);

        return mb_substr(implode(' | ', array_unique($recent)), 0, 500);
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function buildEnquirySummary(string $message, array $extracted): string
    {
        $parts = [trim($message)];

        if (! empty($extracted['programme_interest'])) {
            $parts[] = 'Programme: '.$extracted['programme_interest'];
        }

        if (! empty($extracted['country'])) {
            $parts[] = 'Country: '.$extracted['country'];
        }

        return mb_substr(implode(' | ', array_filter($parts)), 0, 500);
    }
}
