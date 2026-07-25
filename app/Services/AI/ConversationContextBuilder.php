<?php

namespace App\Services\AI;

use App\Enums\Conversations\MessageRole;
use App\Models\Conversation;
use App\Services\Leads\LeadNameGuard;
use App\Services\Leads\VisitorProfileResolutionService;
use Illuminate\Support\Str;

class ConversationContextBuilder
{
    public function __construct(
        private readonly LeadNameGuard $nameGuard,
        private readonly VisitorProfileResolutionService $visitorProfile,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Conversation $conversation): array
    {
        $conversation->loadMissing(['lead', 'tenant']);

        $lead = $conversation->lead;
        $metadata = is_array($lead?->metadata) ? $lead->metadata : [];
        $tenant = $conversation->tenant;

        $profile = $tenant !== null
            ? $this->visitorProfile->resolve($tenant, $conversation, $lead)
            : null;

        $visitorName = $profile['full_name']
            ?? $this->visitorName($lead?->full_name);

        return [
            'visitor_name' => $visitorName,
            'mobile' => $profile['mobile'] ?? $lead?->mobile,
            'email' => $lead?->email,
            'location' => $profile['location']
                ?? ($lead?->location ?? ($metadata['city_state'] ?? null)),
            'city_state' => $metadata['city_state']
                ?? $this->formatCityState($lead?->location, $lead?->state)
                ?? (isset($metadata['geo_latitude'], $metadata['geo_longitude']) ? 'Shared via browser location' : null),
            'lead_reference' => $lead?->public_reference,
            'lead_stage' => $lead?->stage?->label(),
            'service_interest' => $profile['interested_entity'] ?? $lead?->service_interest,
            'programme_interest' => $profile['interested_entity'] ?? $lead?->programme_interest,
            'country' => $lead?->country ?? ($metadata['preferred_country'] ?? null),
            'budget' => $metadata['budget'] ?? null,
            'neet_status' => $metadata['neet_status'] ?? null,
            'timeline' => $metadata['timeline'] ?? null,
            'counselling_asked_fields' => $metadata['counselling_asked_fields'] ?? [],
            'message_summary' => $this->recentMessageSummary($conversation),
            'metadata' => $metadata,
            'visitor_profile' => $profile,
            'name_source' => $profile['full_name_source'] ?? null,
            'mobile_source' => $profile['mobile_source'] ?? null,
            'city_source' => $profile['location_source'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function toPromptBlock(array $context): string
    {
        $lines = [
            'Visitor context (internal reference only — never expose lead reference codes or admin notes to the visitor):',
        ];

        $details = array_filter([
            'Name' => $context['visitor_name'] ?? null,
            'Mobile' => $context['mobile'] ?? null,
            'Email' => $context['email'] ?? null,
            'City/state' => $context['city_state'] ?? null,
            'Lead reference' => $context['lead_reference'] ?? null,
            'Lead stage' => $context['lead_stage'] ?? null,
            'Service interest' => $context['service_interest'] ?? null,
            'Programme interest' => $context['programme_interest'] ?? null,
            'Country interest' => $context['country'] ?? null,
            'Budget' => $context['budget'] ?? null,
            'NEET status' => $context['neet_status'] ?? null,
            'Timeline' => $context['timeline'] ?? null,
        ], fn ($value) => filled($value));

        $askedFields = is_array($context['counselling_asked_fields'] ?? null)
            ? $context['counselling_asked_fields']
            : [];

        if ($details === []) {
            $lines[] = '- No visitor profile details collected yet.';
        } else {
            foreach ($details as $label => $value) {
                $lines[] = '- '.$label.': '.Str::limit((string) $value, 120, '');
            }
        }

        if ($askedFields !== []) {
            $lines[] = '- Follow-ups already asked (do not repeat): '.implode(', ', $askedFields).'.';
        }

        if (! empty($context['message_summary'])) {
            $lines[] = '- Recent messages: '.Str::limit((string) $context['message_summary'], 400, '');
        }

        return implode("\n", $lines);
    }

    private function formatCityState(?string $location, ?string $state): ?string
    {
        $parts = array_filter([
            trim((string) $location),
            trim((string) $state),
        ]);

        if ($parts === []) {
            return null;
        }

        return implode(', ', array_unique($parts));
    }

    private function visitorName(?string $name): ?string
    {
        if ($this->nameGuard->isWeakLeadName($name)) {
            return null;
        }

        return trim((string) $name);
    }

    private function recentMessageSummary(Conversation $conversation): string
    {
        $messages = $conversation->messages()
            ->whereIn('role', [
                MessageRole::Visitor->value,
                MessageRole::Assistant->value,
                MessageRole::Counsellor->value,
            ])
            ->orderByDesc('id')
            ->limit(6)
            ->get()
            ->reverse();

        if ($messages->isEmpty()) {
            return '';
        }

        return $messages
            ->map(fn ($message) => $message->role->label().': '.Str::limit(trim((string) $message->body), 120, ''))
            ->implode(' | ');
    }
}
