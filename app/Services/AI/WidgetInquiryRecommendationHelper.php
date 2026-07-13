<?php

namespace App\Services\AI;

use App\Enums\Conversations\MessageRole;
use App\Models\Conversation;
use App\Models\Lead;

class WidgetInquiryRecommendationHelper
{
    /**
     * @param  array<string, mixed>  $context
     * @return array{active: bool, url: ?string}
     */
    public function assess(Conversation $conversation, array $context): array
    {
        if (! (bool) config('widget.inquiry_form.enabled', true)) {
            return $this->inactive();
        }

        $url = trim((string) config('widget.inquiry_form.url', ''));

        if ($url === '') {
            return $this->inactive();
        }

        $threshold = (int) config('widget.inquiry_form.recommend_after_visitor_messages', 3);
        $visitorMessages = $conversation->messages()
            ->where('role', MessageRole::Visitor->value)
            ->count();

        if ($visitorMessages < $threshold) {
            return $this->inactive();
        }

        $metadata = is_array($context['metadata'] ?? null) ? $context['metadata'] : [];

        if (! empty($metadata['inquiry_form_recommended'])) {
            return $this->inactive();
        }

        return [
            'active' => true,
            'url' => $url,
        ];
    }

    /**
     * @param  array{active: bool, url: ?string}  $assessment
     */
    public function toPromptBlock(array $assessment): string
    {
        if (! ($assessment['active'] ?? false)) {
            return '';
        }

        $url = (string) ($assessment['url'] ?? '');

        return implode("\n", [
            'Optional IRME enquiry form (suggest gently once, never force):',
            'Answer the visitor question first using published knowledge.',
            'You may add one brief optional sentence that they can also share details at '.$url.' if they want an IRME expert counsellor to call back later.',
            'Do not require the form, do not say they must fill it, and do not skip answering their question.',
            'Include the full URL '.$url.' when you mention the form so it is clickable.',
            'End with a helpful follow-up question about their course or admission query — not about the form.',
        ]);
    }

    public function recordRecommended(?Lead $lead): void
    {
        if ($lead === null) {
            return;
        }

        $metadata = is_array($lead->metadata) ? $lead->metadata : [];

        if (! empty($metadata['inquiry_form_recommended'])) {
            return;
        }

        $metadata['inquiry_form_recommended'] = true;
        $metadata['inquiry_form_recommended_at'] = now()->toIso8601String();
        $lead->metadata = $metadata;
        $lead->save();
    }

    /**
     * @return array{active: bool, url: ?string}
     */
    private function inactive(): array
    {
        return [
            'active' => false,
            'url' => null,
        ];
    }
}
