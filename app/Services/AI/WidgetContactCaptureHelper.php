<?php

namespace App\Services\AI;

use App\Enums\Conversations\MessageRole;
use App\Models\Conversation;
use App\Models\Lead;

class WidgetContactCaptureHelper
{
    /**
     * @param  array<string, mixed>  $context
     * @return array{active: bool, next_field: ?string, next_question: ?string}
     */
    public function assess(Conversation $conversation, array $context): array
    {
        $visitorMessages = $conversation->messages()
            ->where('role', MessageRole::Visitor->value)
            ->count();

        $metadata = is_array($context['metadata'] ?? null) ? $context['metadata'] : [];
        $asked = is_array($metadata['contact_asked_fields'] ?? null)
            ? $metadata['contact_asked_fields']
            : [];

        $nameMobileThreshold = (int) config('widget.contact_capture.name_mobile_after_visitor_messages', 1);
        $cityThreshold = (int) config('widget.contact_capture.city_state_after_visitor_messages', 2);

        if ($visitorMessages >= $nameMobileThreshold) {
            $nameMissing = ! $this->fieldIsCollected('contact_name', $context);
            $mobileMissing = ! $this->fieldIsCollected('contact_mobile', $context);

            if ($nameMissing && $mobileMissing
                && ! in_array('contact_name', $asked, true)
                && ! in_array('contact_mobile', $asked, true)
                && ! in_array('contact_name_mobile', $asked, true)) {
                return [
                    'active' => true,
                    'next_field' => 'contact_name_mobile',
                    'next_question' => 'May I know your name and mobile number so an IRME counsellor can assist you later?',
                ];
            }

            if ($nameMissing && ! in_array('contact_name', $asked, true)) {
                return [
                    'active' => true,
                    'next_field' => 'contact_name',
                    'next_question' => $this->questionForField('contact_name'),
                ];
            }

            if ($mobileMissing && ! in_array('contact_mobile', $asked, true)) {
                return [
                    'active' => true,
                    'next_field' => 'contact_mobile',
                    'next_question' => $this->questionForField('contact_mobile'),
                ];
            }
        }

        if ($visitorMessages >= $cityThreshold
            && ! $this->fieldIsCollected('contact_city_state', $context)
            && ! in_array('contact_city_state', $asked, true)) {
            return [
                'active' => true,
                'next_field' => 'contact_city_state',
                'next_question' => $this->questionForField('contact_city_state'),
            ];
        }

        return $this->inactive();
    }

    /**
     * @param  array{active: bool, next_field: ?string, next_question: ?string}  $assessment
     */
    public function toPromptBlock(array $assessment): string
    {
        if (! ($assessment['active'] ?? false)) {
            return '';
        }

        $field = $assessment['next_field'] ?? null;
        $locationHint = $field === 'contact_city_state'
            ? ' Mention they can tap Use my location in chat if they prefer.'
            : '';

        return implode("\n", [
            'Contact capture (after helpful answers, ask politely for follow-up):',
            'Answer the visitor question first using published knowledge.',
            'Then ask exactly one contact follow-up: '.($assessment['next_question'] ?? 'May I know your name and mobile number?').$locationHint,
            'Do not ask for multiple contact fields in one reply unless the prompt already combines name and mobile.',
            'Keep the contact question as the final line.',
        ]);
    }

    public function recordAskedField(?Lead $lead, ?string $fieldKey): void
    {
        if ($lead === null || blank($fieldKey)) {
            return;
        }

        $metadata = is_array($lead->metadata) ? $lead->metadata : [];
        $asked = is_array($metadata['contact_asked_fields'] ?? null)
            ? $metadata['contact_asked_fields']
            : [];

        $fieldsToRecord = $fieldKey === 'contact_name_mobile'
            ? ['contact_name_mobile', 'contact_name', 'contact_mobile']
            : [$fieldKey];

        $changed = false;

        foreach ($fieldsToRecord as $field) {
            if (in_array($field, $asked, true)) {
                continue;
            }

            $asked[] = $field;
            $changed = true;
        }

        if (! $changed) {
            return;
        }

        $metadata['contact_asked_fields'] = $asked;
        $lead->metadata = $metadata;
        $lead->save();
    }

    public function shouldOfferLocationChip(array $assessment): bool
    {
        return ($assessment['active'] ?? false)
            && ($assessment['next_field'] ?? null) === 'contact_city_state';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function fieldIsCollected(string $field, array $context): bool
    {
        return match ($field) {
            'contact_name' => filled($context['visitor_name'] ?? null),
            'contact_mobile' => filled($context['mobile'] ?? null),
            'contact_city_state' => filled($context['city_state'] ?? null)
                || filled($context['location'] ?? null)
                || $this->hasGeoLocation($context),
            default => true,
        };
    }

    private function questionForField(string $field): string
    {
        return match ($field) {
            'contact_name' => 'May I know your name so I can personalise the guidance?',
            'contact_mobile' => 'Please share your mobile number so our counsellor can follow up if needed.',
            'contact_city_state' => 'Which city and state are you from?',
            default => 'May I know your name and mobile number for follow-up?',
        };
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function hasGeoLocation(array $context): bool
    {
        $metadata = is_array($context['metadata'] ?? null) ? $context['metadata'] : [];

        return isset($metadata['geo_latitude'], $metadata['geo_longitude'])
            || ! empty($metadata['location_consented']);
    }

    /**
     * @return array{active: bool, next_field: ?string, next_question: ?string}
     */
    private function inactive(): array
    {
        return [
            'active' => false,
            'next_field' => null,
            'next_question' => null,
        ];
    }
}
