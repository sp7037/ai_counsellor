<?php

namespace App\Services\AI;

class WidgetKnowledgeFallbackHelper
{
    public function isEnabled(): bool
    {
        return (bool) config('widget.knowledge_fallback.enabled', true);
    }

    public function email(): string
    {
        return (string) config('widget.knowledge_fallback.email', 'info@irme.in');
    }

    public function whatsapp(): string
    {
        return (string) config('widget.knowledge_fallback.whatsapp', '+91-7037444888');
    }

    public function inquiryFormUrl(): string
    {
        return (string) config('widget.knowledge_fallback.inquiry_form_url', 'https://irme.in/enquiry.php');
    }

    public function responseTimeLabel(): string
    {
        return (string) config('widget.knowledge_fallback.response_time', '2 hours');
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
    public function toPromptBlock(array $knowledge, string $visitorMessage): string
    {
        if (! $this->isEnabled()) {
            return $this->legacyEmptyKnowledgeBlock($knowledge);
        }

        $lines = [
            'Knowledge-first rule: always check the published references below before answering.',
            'If a reference directly answers the question, give that exact answer — fees, eligibility, documents, admission steps, and links.',
        ];

        if ($knowledge === []) {
            $lines[] = 'No published knowledge matched this query.';
            $lines[] = 'Do NOT invent fees, franchise terms, complaint procedures, eligibility, or guarantees.';
        } else {
            $lines[] = 'If none of the references below actually answer the visitor question, do NOT guess or reuse unrelated references.';
        }

        $lines[] = $this->fallbackInstruction();

        if ($this->isLikelyOutOfScope($visitorMessage)) {
            $lines[] = 'This question appears outside course/admission FAQs (for example franchise, student complaint, jobs, or legal matters). Use the fallback reply below — do not give a course counselling answer.';
        }

        return implode("\n", $lines);
    }

    public function fallbackInstruction(): string
    {
        return implode("\n", [
            'When you cannot answer from published knowledge, reply professionally using this structure:',
            '1) One short opening line acknowledging their topic and that verified details are not in chat.',
            '2) Up to three bullet lines (•) with these EXACT contact options:',
            '   • Contact our team by email; we aim to respond within '.$this->responseTimeLabel().': '.$this->email(),
            '   • For a quicker response, contact us on WhatsApp: '.$this->whatsapp(),
            '   • For course or admission questions, ask me here or use the enquiry form below: '.$this->inquiryFormUrl(),
            '3) One brief follow-up question on its own final line (for example, ask if they have a course-related question).',
            'Do not say "published knowledge does not list" without also giving the contact options above.',
        ]);
    }

    public function reply(?string $topicHint = null): string
    {
        $topicHint = trim((string) $topicHint);

        $opening = $topicHint !== ''
            ? 'I do not have verified details about '.$topicHint.' in our chat knowledge base.'
            : 'I do not have verified details on this topic in our chat knowledge base.';

        return implode("\n\n", [
            $opening,
            '• Contact our team by email; we aim to respond within '.$this->responseTimeLabel().': '.$this->email()
                ."\n".'• For a quicker response, contact us on WhatsApp: '.$this->whatsapp()
                ."\n".'• For course or admission questions, ask me here or use the enquiry form below: '.$this->inquiryFormUrl(),
            'Do you have a course or admission question I can help with here?',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     */
    public function enhanceReplyIfNeeded(string $reply, array $knowledge, string $visitorMessage): string
    {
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

        return $this->reply($this->topicHintFromMessage($visitorMessage));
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
            if (str_contains($haystack, 'cms ed') || str_contains($haystack, 'cmsed')) {
                return 'The CMS ED syllabus PDF is available directly from IRME Institute — you can download it now.';
            }

            if (str_contains($haystack, 'bnys')) {
                return 'The BNYS syllabus PDF is available directly from IRME Institute — you can download it now.';
            }

            if (str_contains($haystack, 'dnys')) {
                return 'The DNYS syllabus PDF is available directly from IRME Institute — you can download it now.';
            }

            if (str_contains($haystack, 'cupping') || str_contains($haystack, 'hijama')) {
                return 'The Cupping Therapy (Hijama) syllabus PDF is available directly from IRME Institute — you can download it now.';
            }

            return 'The syllabus PDF is available directly from IRME Institute — you can download it now.';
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
        $whatsappDigits = preg_replace('/\D+/', '', $this->whatsapp()) ?? '';

        return str_contains($lower, strtolower($this->email()))
            && (
                str_contains($lower, 'whatsapp')
                || ($whatsappDigits !== '' && str_contains(preg_replace('/\D+/', '', $lower) ?? '', $whatsappDigits))
            );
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

        return implode("\n", [
            'No published knowledge matched this query.',
            'Say you do not have verified details for this specific question yet.',
            'Do not invent fees, eligibility rules, institution names, university names, durations, or admission guarantees.',
        ]);
    }
}
