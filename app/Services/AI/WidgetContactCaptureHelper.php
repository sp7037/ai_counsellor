<?php

namespace App\Services\AI;

use App\Enums\Conversations\MessageRole;
use App\Models\Conversation;
use App\Models\Lead;
use App\Services\Leads\ProgressiveLeadQualificationService;

/**
 * Compatibility wrapper for progressive one-field contact capture (P4C).
 * Prefer ProgressiveLeadQualificationService for new logic.
 */
class WidgetContactCaptureHelper
{
    public function __construct(
        private readonly ProgressiveLeadQualificationService $progressive,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @return array{active: bool, next_field: ?string, next_question: ?string}
     */
    public function assess(Conversation $conversation, array $context): array
    {
        if (! $this->progressive->isEnabled($conversation->tenant)) {
            return $this->legacyAssess($conversation, $context);
        }

        $compat = $this->progressive->assessCompat($conversation, $context);

        // Map progressive fields to legacy contact_* keys where prompt builders expect them.
        if (($compat['next_field'] ?? null) === 'full_name') {
            $compat['next_field'] = 'contact_name';
        } elseif (($compat['next_field'] ?? null) === 'mobile') {
            $compat['next_field'] = 'contact_mobile';
        } elseif (($compat['next_field'] ?? null) === 'location') {
            $compat['next_field'] = 'contact_city_state';
        }

        return $compat;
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
            'Then ask exactly one contact follow-up: '.($assessment['next_question'] ?? 'May I know your name?').$locationHint,
            'Do not ask for multiple contact fields in one reply.',
            'Keep the contact question as the final line.',
        ]);
    }

    public function recordAskedField(?Lead $lead, ?string $fieldKey): void
    {
        if ($lead === null || blank($fieldKey)) {
            return;
        }

        $mapped = match ($fieldKey) {
            'contact_name', 'contact_name_mobile' => 'full_name',
            'contact_mobile' => 'mobile',
            'contact_city_state' => 'location',
            default => $fieldKey,
        };

        $question = $this->progressive->questionForField($mapped);
        $this->progressive->markAskedIfEmitted($lead, $mapped, $question, $question, null);
    }

    public function shouldOfferLocationChip(array $assessment): bool
    {
        return ($assessment['active'] ?? false)
            && in_array($assessment['next_field'] ?? null, ['contact_city_state', 'location'], true);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{active: bool, next_field: ?string, next_question: ?string}
     */
    private function legacyAssess(Conversation $conversation, array $context): array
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
            $nameMissing = blank($context['visitor_name'] ?? null);
            $mobileMissing = blank($context['mobile'] ?? null);

            if ($nameMissing && ! in_array('contact_name', $asked, true)) {
                return [
                    'active' => true,
                    'next_field' => 'contact_name',
                    'next_question' => 'May I know your name?',
                ];
            }

            if ($mobileMissing && ! in_array('contact_mobile', $asked, true)) {
                return [
                    'active' => true,
                    'next_field' => 'contact_mobile',
                    'next_question' => 'What mobile number can our team use to contact you?',
                ];
            }
        }

        if ($visitorMessages >= $cityThreshold
            && blank($context['city_state'] ?? null)
            && blank($context['location'] ?? null)
            && ! in_array('contact_city_state', $asked, true)) {
            return [
                'active' => true,
                'next_field' => 'contact_city_state',
                'next_question' => 'Which city are you currently located in?',
            ];
        }

        return [
            'active' => false,
            'next_field' => null,
            'next_question' => null,
        ];
    }
}
