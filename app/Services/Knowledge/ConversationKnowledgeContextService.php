<?php

namespace App\Services\Knowledge;

use App\Models\Conversation;
use InvalidArgumentException;

/**
 * Persists per-conversation knowledge topic state under conversations.metadata.knowledge_context.
 */
class ConversationKnowledgeContextService
{
    public const METADATA_KEY = 'knowledge_context';

    /**
     * @return array{
     *     active_entity: ?string,
     *     active_entity_knowledge_item_id: ?int,
     *     active_location: ?string,
     *     last_intent: ?string,
     *     last_successful_topic: ?string,
     *     consecutive_retrieval_failures: int,
     *     last_clarification_type: ?string,
     *     updated_at: ?string
     * }
     */
    public function get(Conversation $conversation): array
    {
        $metadata = is_array($conversation->metadata) ? $conversation->metadata : [];
        $context = is_array($metadata[self::METADATA_KEY] ?? null)
            ? $metadata[self::METADATA_KEY]
            : [];

        return $this->defaults($context);
    }

    /**
     * Remember a successfully resolved entity. Call only when the confidence path is clear
     * (or pass $shouldOverwrite = true explicitly after a clear resolution).
     */
    public function rememberSuccessfulEntity(
        Conversation $conversation,
        string $entity,
        ?int $itemId,
        ?string $location,
        ?string $intent,
        ?string $topic,
        bool $shouldOverwrite = true,
        ?int $courseId = null,
    ): void {
        $this->assertSameTenant($conversation);

        $context = $this->get($conversation);

        if ($shouldOverwrite) {
            $context['active_entity'] = trim($entity) !== '' ? trim($entity) : $context['active_entity'];
            $context['active_entity_knowledge_item_id'] = $itemId;
            if ($courseId !== null) {
                $context['active_course_id'] = $courseId;
            }
        }

        if ($location !== null && trim($location) !== '') {
            $context['active_location'] = trim($location);
        }

        if ($intent !== null && trim($intent) !== '') {
            $context['last_intent'] = trim($intent);
        }

        if ($topic !== null && trim($topic) !== '') {
            $context['last_successful_topic'] = trim($topic);
        }

        $context['consecutive_retrieval_failures'] = 0;
        $context['updated_at'] = now()->toIso8601String();

        $this->write($conversation, $context);
    }

    public function rememberLocation(Conversation $conversation, string $location): void
    {
        $this->assertSameTenant($conversation);

        $location = trim($location);
        if ($location === '') {
            return;
        }

        $context = $this->get($conversation);
        $context['active_location'] = $location;
        $context['updated_at'] = now()->toIso8601String();

        $this->write($conversation, $context);
    }

    public function incrementFailure(Conversation $conversation): int
    {
        $this->assertSameTenant($conversation);

        $context = $this->get($conversation);
        $context['consecutive_retrieval_failures'] = (int) $context['consecutive_retrieval_failures'] + 1;
        $context['updated_at'] = now()->toIso8601String();

        $this->write($conversation, $context);

        return (int) $context['consecutive_retrieval_failures'];
    }

    public function resetFailures(Conversation $conversation): void
    {
        $this->assertSameTenant($conversation);

        $context = $this->get($conversation);
        $context['consecutive_retrieval_failures'] = 0;
        $context['updated_at'] = now()->toIso8601String();

        $this->write($conversation, $context);
    }

    public function rememberClarification(Conversation $conversation, string $type): void
    {
        $this->assertSameTenant($conversation);

        $context = $this->get($conversation);
        $context['last_clarification_type'] = trim($type) !== '' ? trim($type) : null;
        $context['updated_at'] = now()->toIso8601String();

        $this->write($conversation, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{
     *     active_entity: ?string,
     *     active_entity_knowledge_item_id: ?int,
     *     active_location: ?string,
     *     last_intent: ?string,
     *     last_successful_topic: ?string,
     *     consecutive_retrieval_failures: int,
     *     last_clarification_type: ?string,
     *     updated_at: ?string
     * }
     */
    private function defaults(array $context): array
    {
        $itemId = $context['active_entity_knowledge_item_id'] ?? null;
        $courseId = $context['active_course_id'] ?? null;

        return [
            'active_entity' => isset($context['active_entity']) && is_string($context['active_entity']) && $context['active_entity'] !== ''
                ? $context['active_entity']
                : null,
            'active_entity_knowledge_item_id' => is_numeric($itemId) ? (int) $itemId : null,
            'active_course_id' => is_numeric($courseId) ? (int) $courseId : null,
            'active_location' => isset($context['active_location']) && is_string($context['active_location']) && $context['active_location'] !== ''
                ? $context['active_location']
                : null,
            'last_intent' => isset($context['last_intent']) && is_string($context['last_intent']) && $context['last_intent'] !== ''
                ? $context['last_intent']
                : null,
            'last_successful_topic' => isset($context['last_successful_topic']) && is_string($context['last_successful_topic']) && $context['last_successful_topic'] !== ''
                ? $context['last_successful_topic']
                : null,
            'consecutive_retrieval_failures' => max(0, (int) ($context['consecutive_retrieval_failures'] ?? 0)),
            'last_clarification_type' => isset($context['last_clarification_type']) && is_string($context['last_clarification_type']) && $context['last_clarification_type'] !== ''
                ? $context['last_clarification_type']
                : null,
            'updated_at' => isset($context['updated_at']) && is_string($context['updated_at'])
                ? $context['updated_at']
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(Conversation $conversation, array $context): void
    {
        $metadata = is_array($conversation->metadata) ? $conversation->metadata : [];
        $metadata[self::METADATA_KEY] = $this->defaults($context);

        $conversation->metadata = $metadata;
        $conversation->save();
    }

    private function assertSameTenant(Conversation $conversation): void
    {
        if ($conversation->tenant_id === null) {
            throw new InvalidArgumentException('Conversation is missing tenant_id; refusing knowledge context write.');
        }

        // Reload guard: ensure we never write against a stale cross-tenant instance.
        $owns = Conversation::query()
            ->whereKey($conversation->getKey())
            ->where('tenant_id', $conversation->tenant_id)
            ->exists();

        if (! $owns) {
            throw new InvalidArgumentException('Conversation tenant mismatch; refusing knowledge context write.');
        }
    }
}
