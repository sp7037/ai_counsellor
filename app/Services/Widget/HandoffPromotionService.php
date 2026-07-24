<?php

namespace App\Services\Widget;

use App\Enums\Conversations\ConversationMode;
use App\Enums\Conversations\MessageRole;
use App\Models\Conversation;
use App\Models\Message;

class HandoffPromotionService
{
    /**
     * Assistant metadata types that count as terminal retrieval/provider fallbacks.
     *
     * @var list<string>
     */
    public const FALLBACK_METADATA_TYPES = [
        'knowledge_fallback',
        'provider_unavailable',
        'provider_fallback',
    ];

    /**
     * @return array{prominent: bool, reason: ?string}
     */
    public function evaluate(
        Conversation $conversation,
        string $visitorMessage,
        ?Message $reply,
        array $knowledge,
    ): array {
        if ($conversation->mode === ConversationMode::HandoffRequested
            || $conversation->mode === ConversationMode::Human) {
            return ['prominent' => true, 'reason' => 'conversation_handoff'];
        }

        if ($this->explicitHumanRequest($visitorMessage)) {
            return ['prominent' => true, 'reason' => 'explicit_human_request'];
        }

        if ($this->phoneWithNextStep($visitorMessage)) {
            return ['prominent' => true, 'reason' => 'phone_with_next_step'];
        }

        if ($this->isHighRisk($visitorMessage)) {
            return ['prominent' => true, 'reason' => 'high_risk'];
        }

        $threshold = max(2, (int) config('knowledge.fallback.contact_after_failures', 2));

        if ($knowledge === [] && $this->repeatedFallbackCount($conversation) >= $threshold) {
            return ['prominent' => true, 'reason' => 'repeated_fallback'];
        }

        if ($reply !== null && $this->isAiFallbackReply($reply)) {
            $fallbackCount = $this->repeatedFallbackCount($conversation);
            // Current reply may not yet be counted if evaluate runs before persist refresh.
            if (! $this->messageAlreadyCounted($conversation, $reply)) {
                $fallbackCount++;
            }
            if ($fallbackCount >= $threshold) {
                return ['prominent' => true, 'reason' => 'repeated_fallback'];
            }
        }

        return ['prominent' => false, 'reason' => null];
    }

    public function isExplicitHumanRequest(string $message): bool
    {
        return $this->explicitHumanRequest($message);
    }

    public function repeatedFallbackCount(Conversation $conversation): int
    {
        return $conversation->messages()
            ->whereIn('role', [MessageRole::Assistant->value, MessageRole::System->value])
            ->get(['id', 'role', 'body', 'metadata'])
            ->filter(fn (Message $message): bool => $this->isAiFallbackReply($message))
            ->count();
    }

    public function isAiFallbackReply(Message $reply): bool
    {
        $role = $reply->role instanceof MessageRole
            ? $reply->role->value
            : (string) $reply->role;

        if (! in_array($role, [MessageRole::Assistant->value, MessageRole::System->value], true)) {
            return false;
        }

        $metadata = is_array($reply->metadata) ? $reply->metadata : [];
        $type = (string) ($metadata['type'] ?? '');

        if (in_array($type, ['counselling_continuity', 'clarification', 'partial_answer', 'knowledge_answer', 'handoff_offer', 'conversational_reply', 'contact_saved'], true)) {
            return false;
        }

        if (in_array($type, self::FALLBACK_METADATA_TYPES, true)) {
            return true;
        }

        // Legacy rows without typed metadata: keep body heuristics for older System/Assistant fallbacks.
        $body = strtolower((string) $reply->body);

        return str_contains($body, 'temporarily unavailable')
            || str_contains($body, 'try again shortly')
            || (
                str_contains($body, 'contact our team')
                && (str_contains($body, 'whatsapp') || str_contains($body, 'enquiry form'))
            );
    }

    private function messageAlreadyCounted(Conversation $conversation, Message $reply): bool
    {
        if ($reply->id === null) {
            return false;
        }

        return $conversation->messages()->whereKey($reply->id)->exists();
    }

    private function explicitHumanRequest(string $message): bool
    {
        $patterns = [
            '/\b(?:talk|speak|chat|connect)\s+(?:to|with)\s+(?:a\s+)?(?:human|counsell?or|agent|person|staff|representative|someone|somebody)\b/i',
            '/\b(?:human|real)\s+(?:counsell?or|agent|person|help|support)\b/i',
            '/\b(?:call\s*me|callback|call\s*back|whatsapp|contact\s*me)\b/i',
            '/\b(?:i\s+)?(?:want|need|prefer)\s+(?:a\s+)?(?:human|counsell?or|agent|person)\b/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message)) {
                return true;
            }
        }

        return false;
    }

    private function phoneWithNextStep(string $message): bool
    {
        $hasPhone = (bool) preg_match('/(?:\+91|91)?[6-9]\d{9}/', preg_replace('/\s+/', '', $message) ?? $message);
        $wantsNextStep = (bool) preg_match(
            '/\b(?:call|contact|callback|next\s+step|admission|apply|enrol|enroll|guide\s+me|help\s+me)\b/i',
            $message,
        );

        return $hasPhone && $wantsNextStep;
    }

    private function isHighRisk(string $message): bool
    {
        $patterns = [
            '/\b(?:payment\s+fraud|fraudulent|scam|cheated)\b/i',
            '/\b(?:legal|lawyer|court|sue|lawsuit)\b/i',
            '/\b(?:complaint|grievance|consumer\s+forum)\b/i',
            '/\b(?:urgent|asap|immediately)\s+(?:admission|payment|fee|deposit)\b/i',
            '/\b(?:document\s+verif|verify\s+my\s+documents?)\b/i',
            '/\b(?:guarantee|guaranteed|100\s*%\s*(?:admission|visa|approval))\b/i',
            '/\b(?:exact\s+(?:fee|cost|commitment)|confirm\s+(?:my\s+)?admission)\b/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message)) {
                return true;
            }
        }

        return false;
    }
}
