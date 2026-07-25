<?php

namespace App\Services\Knowledge;

/**
 * Structured understanding of a visitor knowledge question.
 * Does not mutate or replace the stored visitor message body.
 *
 * @phpstan-type IntentList list<string>
 */
final class KnowledgeQueryUnderstanding
{
    /**
     * @param  list<string>  $meaningfulTokens
     * @param  list<string>  $intents
     * @param  list<array{canonical: string, alias: string, knowledge_item_id: ?int, course_id: ?int, confidence: float}>  $entityCandidates
     */
    public function __construct(
        public readonly string $originalMessage,
        public readonly string $normalisedMessage,
        public readonly string $languageStyle,
        public readonly array $meaningfulTokens,
        public readonly array $intents,
        public readonly ?string $resolvedEntity,
        public readonly ?int $resolvedKnowledgeItemId,
        public readonly ?string $detectedLocation,
        public readonly bool $isContextualFollowUp,
        public readonly string $ambiguityStatus,
        public readonly ?string $missingClarification,
        public readonly array $entityCandidates = [],
        public readonly float $entityConfidence = 0.0,
        public readonly ?int $resolvedCourseId = null,
        public readonly bool $entityResolvedFromMessage = false,
    ) {}

    public function isAmbiguous(): bool
    {
        return $this->ambiguityStatus === 'ambiguous';
    }

    public function isUnresolvedEntity(): bool
    {
        return $this->ambiguityStatus === 'unresolved_entity';
    }

    public function needsCourseClarification(): bool
    {
        return in_array($this->missingClarification, ['course', 'course_or_location'], true)
            || $this->isAmbiguous()
            || $this->isUnresolvedEntity();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'original_message' => $this->originalMessage,
            'normalised_message' => $this->normalisedMessage,
            'language_style' => $this->languageStyle,
            'meaningful_tokens' => $this->meaningfulTokens,
            'intents' => $this->intents,
            'resolved_entity' => $this->resolvedEntity,
            'resolved_knowledge_item_id' => $this->resolvedKnowledgeItemId,
            'resolved_course_id' => $this->resolvedCourseId,
            'entity_resolved_from_message' => $this->entityResolvedFromMessage,
            'detected_location' => $this->detectedLocation,
            'is_contextual_follow_up' => $this->isContextualFollowUp,
            'ambiguity_status' => $this->ambiguityStatus,
            'missing_clarification' => $this->missingClarification,
            'entity_confidence' => $this->entityConfidence,
        ];
    }
}
