<?php

namespace App\Services\AI;

use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeEvidenceComposer;
use App\Services\Knowledge\TenantContactResolver;

/**
 * Knowledge-gap and staged fallback replies. Contact channels come from tenant/config
 * resolution only — never from baked institution defaults.
 */
class WidgetKnowledgeFallbackHelper
{
    public function __construct(
        private readonly TenantContactResolver $contacts,
        private readonly KnowledgeEvidenceComposer $composer,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('widget.knowledge_fallback.enabled', true);
    }

    /**
     * @deprecated Prefer resolveContacts(?Tenant) — kept for call sites that read platform config.
     */
    public function email(): string
    {
        return (string) (config('widget.knowledge_fallback.email') ?: '');
    }

    public function whatsapp(): string
    {
        return (string) (config('widget.knowledge_fallback.whatsapp') ?: '');
    }

    public function inquiryFormUrl(): string
    {
        return (string) (config('widget.knowledge_fallback.inquiry_form_url')
            ?: config('widget.inquiry_form.url')
            ?: '');
    }

    public function responseTimeLabel(): string
    {
        return (string) (config('widget.knowledge_fallback.response_time') ?: '2 hours');
    }

    /**
     * @return array{email: ?string, whatsapp: ?string, inquiry_form_url: ?string, response_time: ?string}
     */
    public function resolveContacts(?Tenant $tenant = null): array
    {
        if ($tenant !== null) {
            return $this->contacts->forTenant($tenant);
        }

        return [
            'email' => $this->nullableConfig($this->email()),
            'whatsapp' => $this->nullableConfig($this->whatsapp()),
            'inquiry_form_url' => $this->nullableConfig($this->inquiryFormUrl()),
            'response_time' => $this->nullableConfig($this->responseTimeLabel()) ?? '2 hours',
        ];
    }

    public function isLikelyOutOfScope(string $message): bool
    {
        return (bool) preg_match(
            '/\b('
            .'franchise|franchisee|franchises|'
            .'complaint|complaints|grievance|grievances|'
            .'report\s+a\s+problem|existing\s+student|'
            .'refund\s+dispute|legal\s+notice|court|'
            .'job\s+vacancy|career\s+opening|recruitment|'
            .'partnership\s+proposal|collaboration\s+proposal'
            .')\b/iu',
            $message,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     */
    public function toPromptBlock(array $knowledge, string $visitorMessage, int $failureCount = 0): string
    {
        if (! $this->isEnabled()) {
            return $this->legacyEmptyKnowledgeBlock($knowledge);
        }

        $lines = [
            'Knowledge-first rule: always check the published references below before answering.',
            'If a reference directly answers the question, give that exact answer — fees, eligibility, documents, admission steps, and links.',
            'When only some requested facts are present, answer the verified parts, clearly mark unverified parts, and ask one useful follow-up. Do not invent facts.',
        ];

        if ($knowledge === []) {
            $lines[] = 'No published knowledge matched this query.';
            $lines[] = 'Do NOT invent fees, franchise terms, complaint procedures, eligibility, or guarantees.';
            $threshold = (int) config('knowledge.fallback.contact_after_failures', 2);
            if ($failureCount < $threshold && (bool) config('knowledge.fallback.clarification_first', true)) {
                $lines[] = 'Ask one short clarification (for example which course or location) — do NOT list email, WhatsApp, or enquiry-form contact options yet.';
            } else {
                $lines[] = $this->fallbackInstruction(null);
            }
        } else {
            $lines[] = 'If none of the references below actually answer the visitor question, do NOT guess or reuse unrelated references.';
            $lines[] = $this->fallbackInstruction(null);
        }

        if ($this->isLikelyOutOfScope($visitorMessage)) {
            $lines[] = 'This question appears outside course/admission FAQs (for example franchise, student complaint, jobs, or legal matters). Prefer a brief clarification or human-help offer — do not invent counselling answers.';
        }

        return implode("\n", $lines);
    }

    public function fallbackInstruction(?Tenant $tenant = null): string
    {
        $contacts = $this->resolveContacts($tenant);
        $lines = [
            'When you cannot answer from published knowledge after clarification has already been attempted, reply professionally:',
            '1) One short opening line acknowledging the topic and that verified details are not in chat.',
        ];

        if ($this->contacts->hasAnyContact($contacts)) {
            $lines[] = '2) Offer human help using only these configured channels (omit any missing channel):';
            if (! empty($contacts['email'])) {
                $lines[] = '   • Email (aim to respond within '.($contacts['response_time'] ?: '2 hours').'): '.$contacts['email'];
            }
            if (! empty($contacts['whatsapp'])) {
                $lines[] = '   • WhatsApp: '.$contacts['whatsapp'];
            }
            if (! empty($contacts['inquiry_form_url'])) {
                $lines[] = '   • Enquiry form: '.$contacts['inquiry_form_url'];
            }
        } else {
            $lines[] = '2) Invite the visitor to clarify the course/service or request a human counsellor — do not invent contact details.';
        }

        $lines[] = '3) One brief follow-up question on its own final line.';

        return implode("\n", $lines);
    }

    /**
     * Stage-2+ contact-capable fallback when contacts are configured; otherwise a neutral message.
     */
    public function reply(?string $topicHint = null, ?Tenant $tenant = null): string
    {
        $topicHint = trim((string) $topicHint);
        $contacts = $this->resolveContacts($tenant);

        $opening = $topicHint !== ''
            ? 'I do not have verified details about '.$topicHint.' in our chat knowledge base.'
            : 'I do not have verified details on this topic in our chat knowledge base.';

        if (! $this->contacts->hasAnyContact($contacts)) {
            return $opening."\n\nPlease clarify the course or service you are asking about, or ask to speak with a counsellor.";
        }

        $bullets = [];
        if (! empty($contacts['email'])) {
            $bullets[] = '• Contact our team by email; we aim to respond within '.($contacts['response_time'] ?: '2 hours').': '.$contacts['email'];
        }
        if (! empty($contacts['whatsapp'])) {
            $bullets[] = '• For a quicker response, contact us on WhatsApp: '.$contacts['whatsapp'];
        }
        if (! empty($contacts['inquiry_form_url'])) {
            $bullets[] = '• For course or admission questions, ask me here or use the enquiry form below: '.$contacts['inquiry_form_url'];
        }

        return implode("\n\n", [
            $opening,
            implode("\n", $bullets),
            'Do you have a course or admission question I can help with here?',
        ]);
    }

    public function clarificationReply(
        ?string $type,
        ?string $entity,
        ?string $location,
        string $languageStyle = 'english',
    ): string {
        return $this->composer->composeClarification($type, $entity, $location, $languageStyle);
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     */
    public function enhanceReplyIfNeeded(
        string $reply,
        array $knowledge,
        string $visitorMessage,
        int $failureCount = 0,
        ?Tenant $tenant = null,
    ): string {
        if (! $this->isEnabled()) {
            return $reply;
        }

        if ($knowledge !== [] && $this->replySignalsKnowledgeGap($reply)) {
            return $this->replyFromKnowledge($knowledge);
        }

        if ($this->isAffirmationOnly($visitorMessage) && $knowledge !== []) {
            return $reply;
        }

        if (! $this->shouldReplaceWithFallback($reply, $knowledge, $visitorMessage)) {
            return $reply;
        }

        $threshold = (int) config('knowledge.fallback.contact_after_failures', 2);
        if ($failureCount < $threshold && (bool) config('knowledge.fallback.clarification_first', true)) {
            return $this->clarificationReply('course', null, null, 'english');
        }

        return $this->reply($this->topicHintFromMessage($visitorMessage), $tenant);
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     */
    public function shouldReplaceWithFallback(string $reply, array $knowledge, string $visitorMessage): bool
    {
        if ($this->replyAlreadyContainsFallback($reply)) {
            return false;
        }

        if ($this->isContactCaptureStyleReply($reply)) {
            return false;
        }

        if ($this->isLikelyOutOfScope($visitorMessage)) {
            return true;
        }

        if ($knowledge === []) {
            return $this->replySignalsKnowledgeGap($reply);
        }

        return false;
    }

    public function isAffirmationOnly(string $message): bool
    {
        return (bool) preg_match(
            '/^\s*(yes|yeah|yep|yup|ok|okay|sure|please|go\s+ahead|tell\s+me|continue)\s*[.!]?\s*$/i',
            trim($message),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     */
    public function replyFromKnowledge(array $knowledge): string
    {
        $item = $knowledge[0] ?? null;

        if (! is_array($item)) {
            return $this->reply();
        }

        $excerpt = trim((string) ($item['excerpt'] ?? ''));
        $title = trim((string) ($item['title'] ?? ''));

        if ($excerpt === '') {
            return $this->reply();
        }

        $opening = $this->openingLineForKnowledge($title, $excerpt);
        $body = $this->formatKnowledgeExcerpt($excerpt);

        return $opening."\n\n".$body."\n\nWould you like to know anything else about this course?";
    }

    private function openingLineForKnowledge(string $title, string $excerpt): string
    {
        $haystack = strtolower($title.' '.$excerpt);

        if (str_contains($haystack, 'syllabus')) {
            return 'The syllabus details from published knowledge are available below.';
        }

        return 'Here are the published details you asked for.';
    }

    private function formatKnowledgeExcerpt(string $excerpt): string
    {
        $sentences = preg_split('/(?<=[.!])\s+/u', $excerpt) ?: [$excerpt];
        $lines = [];

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);

            if ($sentence === '') {
                continue;
            }

            if (preg_match('/https?:\/\//', $sentence)) {
                $lines[] = '• '.$sentence;
            }
        }

        if ($lines === []) {
            return '• '.$excerpt;
        }

        return implode("\n", $lines);
    }

    public function replyAlreadyContainsFallback(string $reply): bool
    {
        $lower = strtolower($reply);
        $email = strtolower($this->email());
        $whatsappDigits = preg_replace('/\D+/', '', $this->whatsapp()) ?? '';

        if ($email !== '' && str_contains($lower, $email)) {
            return str_contains($lower, 'whatsapp')
                || ($whatsappDigits !== '' && str_contains(preg_replace('/\D+/', '', $lower) ?? '', $whatsappDigits));
        }

        return str_contains($lower, 'clarify the course or service')
            || str_contains($lower, 'speak with a counsellor');
    }

    private function isContactCaptureStyleReply(string $reply): bool
    {
        $lower = strtolower($reply);

        return str_contains($lower, 'mobile')
            && (str_contains($lower, 'name') || str_contains($lower, 'location') || str_contains($lower, 'city'));
    }

    public function replySignalsKnowledgeGap(string $reply): bool
    {
        $lower = strtolower($reply);

        foreach ([
            'published knowledge does not',
            'published knowledge does not list',
            'do not have verified details',
            'verified details are needed',
            'verified details are not',
            'do not have verified information',
            'not available in our references',
            'not listed in our references',
            'i cannot find verified',
            'no verified details',
        ] as $signal) {
            if (str_contains($lower, $signal)) {
                return true;
            }
        }

        return false;
    }

    private function topicHintFromMessage(string $message): ?string
    {
        if (preg_match('/\b(franchise|franchisee)\b/iu', $message)) {
            return 'franchise opportunities';
        }

        if (preg_match('/\b(complaint|complaints|grievance)\b/iu', $message)) {
            return 'student complaints or grievances';
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     */
    private function legacyEmptyKnowledgeBlock(array $knowledge): string
    {
        if ($knowledge !== []) {
            return '';
        }

        return 'No published knowledge matched. Do not invent facts. Ask a clarifying question.';
    }

    private function nullableConfig(string $value): ?string
    {
        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
