<?php

namespace App\Services\Knowledge;

use App\Enums\Audit\AuditAction;
use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgeItemType;
use App\Models\KnowledgeItem;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Validation\ValidationException;

class UnansweredQuestionReviewService
{
    public function __construct(
        private readonly KnowledgeItemService $knowledgeItems,
        private readonly KnowledgeAliasAdminService $aliases,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public function markReviewed(Tenant $tenant, string $assistantMessageUuid, User $actor, array $meta = []): Message
    {
        $message = $this->ownedAssistantMessage($tenant, $assistantMessageUuid);
        $this->writeReview($message, 'reviewed', $actor, $meta);

        $this->auditLogger->log(AuditAction::KnowledgeQuestionReviewed, $message, $tenant->id, [
            'status' => 'reviewed',
            'changed_fields' => ['knowledge_review.status'],
            'tenant_site_id' => $message->conversation?->tenant_site_id,
        ], $actor);

        return $message->fresh();
    }

    public function markNotKnowledgeIssue(Tenant $tenant, string $assistantMessageUuid, User $actor): Message
    {
        $message = $this->ownedAssistantMessage($tenant, $assistantMessageUuid);
        $this->writeReview($message, 'not_knowledge', $actor);

        $this->auditLogger->log(AuditAction::KnowledgeQuestionReviewed, $message, $tenant->id, [
            'status' => 'not_knowledge',
            'changed_fields' => ['knowledge_review.status'],
        ], $actor);

        return $message->fresh();
    }

    public function dismissDuplicate(Tenant $tenant, string $assistantMessageUuid, User $actor): Message
    {
        $message = $this->ownedAssistantMessage($tenant, $assistantMessageUuid);
        $this->writeReview($message, 'dismissed', $actor);

        $this->auditLogger->log(AuditAction::KnowledgeQuestionReviewed, $message, $tenant->id, [
            'status' => 'dismissed',
            'changed_fields' => ['knowledge_review.status'],
        ], $actor);

        return $message->fresh();
    }

    public function reopen(Tenant $tenant, string $assistantMessageUuid, User $actor): Message
    {
        $message = $this->ownedAssistantMessage($tenant, $assistantMessageUuid);
        $this->writeReview($message, 'pending', $actor);

        $this->auditLogger->log(AuditAction::KnowledgeQuestionReviewed, $message, $tenant->id, [
            'status' => 'pending',
            'changed_fields' => ['knowledge_review.status'],
        ], $actor);

        return $message->fresh();
    }

    public function linkKnowledgeItem(Tenant $tenant, string $assistantMessageUuid, string $knowledgeItemUuid, User $actor): Message
    {
        $message = $this->ownedAssistantMessage($tenant, $assistantMessageUuid);
        $item = KnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('uuid', $knowledgeItemUuid)
            ->first();
        if ($item === null) {
            throw ValidationException::withMessages(['knowledge_item' => 'Knowledge item not found for this tenant.']);
        }

        $this->writeReview($message, 'linked', $actor, [
            'linked_knowledge_item_uuid' => $item->uuid,
            'linked_knowledge_item_id' => $item->id,
        ]);

        $this->auditLogger->log(AuditAction::KnowledgeQuestionReviewed, $message, $tenant->id, [
            'status' => 'linked',
            'linked_knowledge_item_uuid' => $item->uuid,
            'changed_fields' => ['knowledge_review.status', 'knowledge_review.linked_knowledge_item_uuid'],
        ], $actor);

        return $message->fresh();
    }

    /**
     * Create draft FAQ only — never auto-publishes.
     */
    public function createDraftFaqFromQuestion(
        Tenant $tenant,
        string $assistantMessageUuid,
        string $visitorQuestion,
        ?string $answerBody,
        User $actor,
        ?int $tenantSiteId = null,
    ): KnowledgeItem {
        $message = $this->ownedAssistantMessage($tenant, $assistantMessageUuid);

        if ($tenantSiteId !== null && ! $tenant->sites()->where('id', $tenantSiteId)->exists()) {
            throw ValidationException::withMessages(['tenant_site_id' => 'Site does not belong to this tenant.']);
        }

        $title = trim(mb_substr($visitorQuestion, 0, 180));
        if ($title === '') {
            throw ValidationException::withMessages(['question' => 'Visitor question is empty.']);
        }

        // Require human-provided answer text; do not invent or publish AI content.
        $body = trim((string) $answerBody);
        if ($body === '') {
            $body = '[Draft — human answer required before publish]';
        }

        $item = $this->knowledgeItems->createDraft($tenant, array_filter([
            'type' => KnowledgeItemType::Faq->value,
            'title' => $title,
            'body' => $body,
            'tenant_site_id' => $tenantSiteId ?? $message->conversation?->tenant_site_id,
            'locale' => 'en',
        ], static fn ($v) => $v !== null), $actor);

        if (($item->status?->value ?? $item->status) !== KnowledgeItemStatus::Draft->value) {
            throw ValidationException::withMessages(['status' => 'Draft FAQ creation must remain draft.']);
        }

        $this->writeReview($message, 'draft_created', $actor, [
            'draft_knowledge_item_uuid' => $item->uuid,
            'provenance' => 'unanswered_question',
            'source_conversation_ref' => substr((string) $message->conversation?->uuid, 0, 8),
        ]);

        $this->auditLogger->log(AuditAction::KnowledgeDraftFromQuestion, $item, $tenant->id, [
            'assistant_message_uuid' => $assistantMessageUuid,
            'draft_uuid' => $item->uuid,
            'status' => KnowledgeItemStatus::Draft->value,
            'changed_fields' => ['knowledge_item.created_draft'],
            'tenant_site_id' => $item->tenant_site_id,
        ], $actor);

        return $item;
    }

    /**
     * @param  array<string, mixed>  $aliasData
     */
    public function addAliasFromQuestion(Tenant $tenant, string $assistantMessageUuid, array $aliasData, User $actor): array
    {
        $this->ownedAssistantMessage($tenant, $assistantMessageUuid);
        $result = $this->aliases->create($tenant, $aliasData, $actor);

        return $result;
    }

    private function ownedAssistantMessage(Tenant $tenant, string $uuid): Message
    {
        $message = Message::query()
            ->where('uuid', $uuid)
            ->where('role', 'assistant')
            ->whereHas('conversation', fn ($q) => $q->where('tenant_id', $tenant->id))
            ->with('conversation')
            ->first();

        if ($message === null) {
            throw ValidationException::withMessages(['message' => 'Message not found for this tenant.']);
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function writeReview(Message $message, string $status, User $actor, array $extra = []): void
    {
        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $metadata['knowledge_review'] = array_merge($extra, [
            'status' => $status,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now()->toIso8601String(),
        ]);
        $message->metadata = $metadata;
        $message->save();
    }
}
