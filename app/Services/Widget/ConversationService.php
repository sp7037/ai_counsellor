<?php

namespace App\Services\Widget;

use App\Contracts\Knowledge\KnowledgeRetrievalContract;
use App\Enums\Billing\PlanFeature;
use App\Enums\Billing\UsageMetric;
use App\Enums\Conversations\ConversationMode;
use App\Enums\Conversations\ConversationStatus;
use App\Enums\Conversations\MessageRole;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TenantSettings;
use App\Models\WidgetSession;
use App\Services\AI\AiConversationOrchestrator;
use App\Services\AI\AiIdempotencyCoordinator;
use App\Services\AI\ConversationContextBuilder;
use App\Services\AI\CounsellingFlowHelper;
use App\Services\AI\WidgetContactCaptureHelper;
use App\Services\AI\WidgetInquiryRecommendationHelper;
use App\Services\AI\WidgetKnowledgeFallbackHelper;
use App\Services\Billing\EntitlementResolver;
use App\Services\Billing\UsageTrackingService;
use App\Services\Billing\WidgetEntitlementService;
use App\Services\Widget\BrowserLocationResolver;
use App\Services\Conversations\ConversationMessageService;
use App\Services\Knowledge\ConversationKnowledgeContextService;
use App\Services\Knowledge\KnowledgeEvidenceComposer;
use App\Services\Knowledge\QueryUnderstandingService;
use App\Services\Knowledge\StructuredDocumentResolver;
use App\Services\Knowledge\StructuredFeeResolver;
use App\Services\Leads\ChatLeadExtractionService;
use App\Services\Leads\LeadMetadataUpdateService;
use App\Services\Leads\LeadNameGuard;
use App\Services\Leads\ProgressiveLeadQualificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ConversationService
{
    public function __construct(
        private readonly AiConversationOrchestrator $orchestrator,
        private readonly KnowledgeRetrievalContract $knowledgeRetrieval,
        private readonly ConversationKnowledgeContextService $knowledgeContext,
        private readonly KnowledgeEvidenceComposer $evidenceComposer,
        private readonly StructuredFeeResolver $structuredFees,
        private readonly StructuredDocumentResolver $structuredDocuments,
        private readonly QueryUnderstandingService $queryUnderstanding,
        private readonly AiIdempotencyCoordinator $idempotency,
        private readonly ConversationMessageService $conversationMessages,
        private readonly WidgetEntitlementService $widgetEntitlements,
        private readonly EntitlementResolver $entitlements,
        private readonly UsageTrackingService $usage,
        private readonly ChatLeadExtractionService $leadExtraction,
        private readonly ProgressiveLeadQualificationService $progressiveQualification,
        private readonly HandoffPromotionService $handoffPromotion,
        private readonly CounsellingFlowHelper $counsellingFlow,
        private readonly WidgetContactCaptureHelper $contactCapture,
        private readonly WidgetInquiryRecommendationHelper $inquiryRecommendation,
        private readonly ConversationContextBuilder $contextBuilder,
        private readonly LeadNameGuard $nameGuard,
        private readonly BrowserLocationResolver $browserLocation,
        private readonly LeadMetadataUpdateService $leadMetadataUpdate,
        private readonly WidgetKnowledgeFallbackHelper $knowledgeFallback,
        private readonly ConversationalIntentHandler $conversationalIntents,
    ) {}

    public function addVisitorMessage(WidgetSession $session, string $body, ?string $requestId = null): array
    {
        $conversation = $session->conversation;

        if ($conversation->status !== ConversationStatus::Open || $conversation->mode === ConversationMode::Closed) {
            throw ValidationException::withMessages(['body' => 'Conversation is closed.']);
        }

        if (! $conversation->mode->allowsAiResponse()) {
            $humanResult = $this->conversationMessages->addVisitorMessageInHumanMode($session, $body, $requestId);

            return [
                'visitor_message' => $humanResult['visitor_message'],
                'reply' => $humanResult['reply'] ?? $this->waitingReply($conversation),
                'mode' => $humanResult['mode'],
                'handoff_prominent' => true,
            ];
        }

        $body = trim(strip_tags($body));

        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Message cannot be empty.']);
        }

        if (strlen($body) > config('widget.max_message_length', 4000)) {
            throw ValidationException::withMessages(['body' => 'Message is too long.']);
        }

        $resolved = $this->idempotency->resolveVisitorMessage(
            tenant: $session->tenant,
            conversation: $conversation,
            body: $body,
            clientRequestId: $requestId,
        );

        if ($resolved['replay'] !== null) {
            if ($this->isConversationalIntentReply($resolved['replay']['reply'])) {
                return [
                    'visitor_message' => $resolved['visitor_message'],
                    'reply' => $resolved['replay']['reply'],
                    'mode' => $conversation->mode->value,
                    'handoff_prominent' => false,
                    'show_location_chip' => false,
                ];
            }

            $conversation->refresh()->loadMissing('lead');
            $context = $this->contextBuilder->build($conversation);
            $counsellingAssessment = $this->counsellingFlow->assess($conversation, $body, $context);
            $contactCaptureAssessment = $this->contactCaptureAssessment($counsellingAssessment, $conversation, $context);

            return [
                'visitor_message' => $resolved['visitor_message'],
                'reply' => $resolved['replay']['reply'],
                'mode' => $conversation->mode->value,
                'handoff_prominent' => $this->handoffPromotion->evaluate(
                    $conversation,
                    $body,
                    $resolved['replay']['reply'],
                    [],
                )['prominent'],
                'show_location_chip' => $this->shouldOfferLocationChip($counsellingAssessment, $contactCaptureAssessment, $context),
            ];
        }

        $aiEntitlement = $this->widgetEntitlements->canUseAi($session->tenant);

        if (! $aiEntitlement->isAllowed()) {
            $visitorMessage = $resolved['visitor_message'];

            return [
                'visitor_message' => $visitorMessage,
                'reply' => null,
                'mode' => $conversation->mode->value,
                'handoff_prominent' => false,
            ];
        }

        $conversationalResponse = $this->conversationalIntents->respond(
            $session->tenant,
            $session->site,
            $body,
        );

        if ($conversationalResponse !== null) {
            $conversation->refresh()->loadMissing('lead');
            $existingLead = $conversation->lead;
            $pqMeta = is_array($existingLead?->metadata['progressive_qualification'] ?? null)
                ? $existingLead->metadata['progressive_qualification']
                : [];
            $hasActiveCapture = $existingLead !== null && ! empty($pqMeta['activated']);

            $qualification = [];
            $resumeCapture = false;

            if ($hasActiveCapture) {
                $qualification = $this->progressiveQualification->processTurn(
                    $session->tenant,
                    $conversation->fresh(),
                    $body,
                    $resolved['visitor_message'],
                    null,
                    ['knowledge_answered' => false],
                );

                $resumeCapture = ($qualification['active'] ?? false)
                    && filled($qualification['next_question'] ?? null)
                    && in_array($conversationalResponse['intent'], ['acknowledgement', 'greeting', 'help'], true);
            }

            $replyBody = (string) $conversationalResponse['reply'];
            if ($resumeCapture) {
                $replyBody = $this->progressiveQualification->applyToAssistantReply(
                    $replyBody,
                    'knowledge_answer',
                    $qualification,
                    $qualification['lead'] ?? $conversation->lead,
                );
            }

            $reply = DB::transaction(function () use ($session, $conversation, $resolved, $conversationalResponse, $replyBody): Message {
                $conversation->update([
                    'last_message_at' => now(),
                    'last_visitor_message_at' => now(),
                ]);

                return Message::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'conversation_id' => $conversation->id,
                    'role' => MessageRole::Assistant->value,
                    'sender_display_name' => $conversationalResponse['sender_name'],
                    'body' => $replyBody,
                    'metadata' => [
                        'type' => 'conversational_intent',
                        'intent' => $conversationalResponse['intent'],
                        'triggering_message_uuid' => $resolved['visitor_message']->uuid,
                    ],
                ]);
            });

            if ($resumeCapture) {
                $this->progressiveQualification->markAskedIfEmitted(
                    $qualification['lead'] ?? $conversation->fresh()->lead,
                    $qualification['next_field'] ?? null,
                    $qualification['next_question'] ?? null,
                    (string) $reply->body,
                    $reply,
                );

                $context = $this->contextBuilder->build($conversation->fresh()->loadMissing('lead'));
                $contactCaptureAssessment = [
                    'active' => (bool) ($qualification['active'] ?? false),
                    'next_field' => $qualification['next_field'] ?? null,
                    'next_question' => $qualification['next_question'] ?? null,
                ];

                return $this->widgetTurnPayload(
                    $resolved['visitor_message'],
                    $reply,
                    $conversation->fresh()->mode->value,
                    ['prominent' => false, 'reason' => null],
                    $this->shouldOfferLocationChip(['active' => false], $contactCaptureAssessment, $context),
                    $qualification,
                );
            }

            return [
                'visitor_message' => $resolved['visitor_message'],
                'reply' => $reply,
                'mode' => $conversation->fresh()->mode->value,
                'handoff_prominent' => false,
                'handoff_eligible' => false,
                'handoff_requested' => false,
                'show_location_chip' => false,
                'visitor_profile' => null,
            ];
        }

        $subscription = $this->entitlements->subscriptionFor($session->tenant);
        $limit = $this->entitlements->featureLimit($session->tenant, PlanFeature::AiResponses);
        $reserved = $subscription !== null && $this->usage->reserve(
            $session->tenant,
            UsageMetric::AiRuns,
            $subscription,
            1,
            $limit,
        );

        if ($subscription !== null && ! $reserved) {
            return [
                'visitor_message' => $resolved['visitor_message'],
                'reply' => null,
                'mode' => $conversation->mode->value,
                'handoff_prominent' => false,
            ];
        }

        $extracted = $this->leadExtraction->extractFromMessage($body);
        $contactCapturedThisMessage = $this->wasContactCaptured($extracted);

        $this->leadExtraction->processMessage($session->tenant, $conversation->fresh(), $body);
        $conversation->refresh()->loadMissing('lead');

        $context = $this->contextBuilder->build($conversation);
        $counsellingAssessment = $this->counsellingFlow->assess($conversation, $body, $context);
        $contactCaptureAssessment = $this->contactCaptureAssessment($counsellingAssessment, $conversation, $context);
        $inquiryRecommendationAssessment = $this->inquiryRecommendationAssessment(
            $counsellingAssessment,
            $contactCaptureAssessment,
            $conversation,
            $context,
        );

        if ($this->handoffPromotion->isExplicitHumanRequest($body)) {
            if ($subscription !== null && $reserved) {
                $this->usage->releaseReservation($session->tenant, UsageMetric::AiRuns, $subscription);
            }

            $qualification = $this->progressiveQualification->processTurn(
                $session->tenant,
                $conversation->fresh(),
                $body,
                $resolved['visitor_message'],
                null,
                ['human_request' => true, 'force_activate' => true],
            );

            $handoffBody = $this->explicitHandoffOfferMessage();
            if (($qualification['next_question'] ?? null) !== null) {
                $handoffBody = rtrim($handoffBody)."\n\n".$qualification['next_question'];
            }

            $reply = DB::transaction(function () use ($session, $conversation, $handoffBody, $resolved): Message {
                $conversation->update([
                    'last_message_at' => now(),
                    'last_visitor_message_at' => now(),
                ]);

                return Message::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'conversation_id' => $conversation->id,
                    'role' => MessageRole::Assistant->value,
                    'body' => $handoffBody,
                    'metadata' => [
                        'type' => 'handoff_offer',
                        'triggering_message_uuid' => $resolved['visitor_message']->uuid,
                    ],
                ]);
            });

            $this->progressiveQualification->markAskedIfEmitted(
                $qualification['lead'] ?? $conversation->fresh()->lead,
                $qualification['next_field'] ?? null,
                $qualification['next_question'] ?? null,
                (string) $reply->body,
                $reply,
            );

            return [
                'visitor_message' => $resolved['visitor_message'],
                'reply' => $reply,
                'mode' => $conversation->fresh()->mode->value,
                'handoff_prominent' => true,
                'show_location_chip' => false,
            ];
        }

        $searchBundle = $this->knowledgeRetrieval->searchWithUnderstanding(
            $session->tenant,
            $body,
            (int) config('ai.max_knowledge_items', 6),
            $session->tenant_site_id,
            $conversation,
        );
        $knowledge = $searchBundle['items'];
        $understanding = $searchBundle['understanding'];
        $missingIntents = $searchBundle['missing_intents'];
        $byIntent = $searchBundle['by_intent'];
        $contextState = $this->knowledgeContext->get($conversation);
        $failureCount = (int) ($contextState['consecutive_retrieval_failures'] ?? 0);
        $contactThreshold = (int) config('knowledge.fallback.contact_after_failures', 2);

        $structuredFeeResolution = null;
        $structuredFeeSkipReason = null;
        $structuredDocumentResolution = null;
        if ($this->queryUnderstanding->hasCourseFeeIntent($understanding->intents)
            && $understanding->resolvedEntity !== null) {
            $structuredFeeResolution = $this->structuredFees->resolveForUnderstanding(
                $session->tenant,
                $understanding,
                $session->tenant_site_id,
            );
        } elseif ($this->queryUnderstanding->hasBookProductIntent($understanding->intents)) {
            $structuredFeeSkipReason = 'book_product_intent_override';
        } elseif (! in_array('fee', $understanding->intents, true)) {
            $structuredFeeSkipReason = 'no_fee_intent';
        } elseif ($understanding->resolvedEntity === null) {
            $structuredFeeSkipReason = 'no_resolved_entity';
        }

        if ($this->queryUnderstanding->hasBookProductIntent($understanding->intents)
            && $understanding->resolvedEntity !== null) {
            $structuredDocumentResolution = $this->structuredDocuments->resolveForUnderstanding(
                $session->tenant,
                $understanding,
                $session->tenant_site_id,
            );
        }

        $hasStructuredFeeAnswer = is_array($structuredFeeResolution) && ($structuredFeeResolution['fees'] ?? []) !== [];
        $hasStructuredBookAnswer = is_array($structuredDocumentResolution)
            && (($structuredDocumentResolution['store_link'] ?? null) !== null
                || ($structuredDocumentResolution['documents'] ?? []) !== []);

        $qualification = $this->progressiveQualification->processTurn(
            $session->tenant,
            $conversation->fresh(),
            $body,
            $resolved['visitor_message'],
            $understanding,
            [
                'knowledge_answered' => $knowledge !== [] || $hasStructuredFeeAnswer || $hasStructuredBookAnswer,
                'human_request' => false,
            ],
        );
        $conversation->refresh()->loadMissing('lead');

        $progressiveCapturedThisMessage = $this->wasProgressiveFieldCaptured($qualification['extracted'] ?? []);
        $contactCapturedThisMessage = $contactCapturedThisMessage || $progressiveCapturedThisMessage;

        // Refresh contact capture assessment using progressive next-field (one at a time).
        if (! ($counsellingAssessment['active'] ?? false)) {
            $contactCaptureAssessment = [
                'active' => (bool) ($qualification['active'] ?? false),
                'next_field' => $qualification['next_field'] ?? null,
                'next_question' => $qualification['next_question'] ?? null,
            ];
            $inquiryRecommendationAssessment = $this->inquiryRecommendationAssessment(
                $counsellingAssessment,
                $contactCaptureAssessment,
                $conversation,
                $context,
            );
        }

        // Residence / profile answers must not be treated as campus-location knowledge queries.
        if ($progressiveCapturedThisMessage) {
            if ($subscription !== null && $reserved) {
                $this->usage->releaseReservation($session->tenant, UsageMetric::AiRuns, $subscription);
            }

            $content = 'Thanks, I have noted your details.';
            if (filled($qualification['next_question'] ?? null)) {
                $content = $this->progressiveQualification->applyToAssistantReply(
                    $content,
                    'contact_capture_continue',
                    $qualification,
                    $qualification['lead'] ?? $conversation->lead,
                );
            } elseif ((bool) ($qualification['contact_ready'] ?? false)) {
                $content = $this->contactDetailsSavedMessage();
            }

            $reply = DB::transaction(function () use ($session, $conversation, $resolved, $content): Message {
                $conversation->update([
                    'last_message_at' => now(),
                    'last_visitor_message_at' => now(),
                ]);

                return Message::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'conversation_id' => $conversation->id,
                    'role' => MessageRole::Assistant->value,
                    'body' => $content,
                    'metadata' => [
                        'type' => 'contact_capture_continue',
                        'triggering_message_uuid' => $resolved['visitor_message']->uuid,
                    ],
                ]);
            });

            $this->progressiveQualification->markAskedIfEmitted(
                $qualification['lead'] ?? $conversation->lead,
                $qualification['next_field'] ?? null,
                $qualification['next_question'] ?? null,
                $content,
                $reply,
            );

            $freshConversation = $conversation->fresh()->loadMissing('lead');
            $freshContext = $this->contextBuilder->build($freshConversation);
            $showChip = $this->shouldOfferLocationChip(
                $counsellingAssessment,
                [
                    'active' => (bool) ($qualification['active'] ?? false),
                    'next_field' => $qualification['next_field'] ?? null,
                    'next_question' => $qualification['next_question'] ?? null,
                ],
                $freshContext,
            );

            return $this->widgetTurnPayload(
                $resolved['visitor_message'],
                $reply,
                $freshConversation->mode->value,
                $this->handoffPromotion->evaluate($freshConversation, $body, $reply, $knowledge),
                $showChip,
                $qualification,
            );
        }

        // Deterministic clarification / location / partial paths (no provider tokens).
        $deterministic = $this->maybeDeterministicKnowledgeReply(
            $session,
            $conversation,
            $body,
            $understanding,
            $knowledge,
            $byIntent,
            $missingIntents,
            $failureCount,
            $contactThreshold,
            $resolved['visitor_message'],
            $subscription,
            $reserved,
            $qualification,
            $structuredFeeResolution,
            $structuredDocumentResolution,
            $structuredFeeSkipReason,
            $counsellingAssessment,
            $contactCaptureAssessment,
            $context,
        );

        if ($deterministic !== null) {
            return $deterministic;
        }

        $aiResult = $this->orchestrator->respond(
            tenant: $session->tenant,
            conversation: $conversation,
            triggeringMessage: $resolved['visitor_message'],
            visitorMessage: $body,
            knowledge: $knowledge,
            requestUuid: $resolved['request_uuid'],
        );

        if ($subscription !== null) {
            if ($aiResult['status'] === 'success' && is_string($aiResult['content'])) {
                $this->usage->confirmReservation($session->tenant, UsageMetric::AiRuns, $subscription);
            } else {
                $this->usage->releaseReservation($session->tenant, UsageMetric::AiRuns, $subscription);
            }
        }

        $reply = DB::transaction(function () use ($session, $conversation, $aiResult, $contactCapturedThisMessage, $counsellingAssessment, $context, $body, $knowledge, $failureCount, $understanding, $qualification): Message {
            $conversation->update([
                'last_message_at' => now(),
                'last_visitor_message_at' => now(),
            ]);

            if ($aiResult['status'] === 'success' && is_string($aiResult['content'])) {
                // Empty knowledge with active progressive capture is a conversational follow-up,
                // not a P4B course clarification — allow one qualification question.
                if ($knowledge === []) {
                    $type = ($qualification['active'] ?? false) || $contactCapturedThisMessage
                        ? 'conversational_reply'
                        : 'clarification';
                } else {
                    $type = 'knowledge_answer';
                }

                if ($aiResult['run']->message !== null) {
                    $assistant = $aiResult['run']->message;
                    $content = (string) $assistant->body;

                    if (! ($counsellingAssessment['active'] ?? false)) {
                        $content = $this->progressiveQualification->applyToAssistantReply(
                            $content,
                            $type,
                            $qualification,
                            $qualification['lead'] ?? $conversation->lead,
                        );
                        if ($content !== (string) $assistant->body) {
                            $assistant->forceFill(['body' => $content])->save();
                        }
                    }

                    $meta = is_array($assistant->metadata) ? $assistant->metadata : [];
                    $meta['type'] = $meta['type'] ?? $type;
                    $assistant->forceFill(['metadata' => $meta])->save();
                    $this->syncKnowledgeContextAfterReply($conversation, $understanding, $knowledge, $type);

                    return $assistant->fresh();
                }

                $content = $this->knowledgeFallback->enhanceReplyIfNeeded(
                    $aiResult['content'],
                    $knowledge,
                    $body,
                    $failureCount,
                    $session->tenant,
                );

                if ($this->knowledgeFallback->replyAlreadyContainsFallback($content)
                    || (($failureCount + 1) >= (int) config('knowledge.fallback.contact_after_failures', 2) && $knowledge === [])) {
                    $type = 'knowledge_fallback';
                }

                // Answer-first progressive qualification (skip on clarification-only replies).
                if (! ($counsellingAssessment['active'] ?? false)) {
                    $content = $this->progressiveQualification->applyToAssistantReply(
                        $content,
                        $type,
                        $qualification,
                        $qualification['lead'] ?? $conversation->lead,
                    );
                }

                $finalized = app(AiIdempotencyCoordinator::class)->finalizeSuccess(
                    $aiResult['run'],
                    $content,
                );

                $assistant = $finalized['assistant'];
                $meta = is_array($assistant->metadata) ? $assistant->metadata : [];
                $meta['type'] = $meta['type'] ?? $type;
                $assistant->forceFill(['metadata' => $meta])->save();
                $this->syncKnowledgeContextAfterReply($conversation, $understanding, $knowledge, $type);

                return $assistant->fresh();
            }

            if ($aiResult['status'] !== 'success') {
                Log::warning('Widget AI reply failed', [
                    'tenant_id' => $session->tenant_id,
                    'conversation_id' => $conversation->id,
                    'error_category' => $aiResult['error_category'] ?? null,
                    'contact_captured' => $contactCapturedThisMessage,
                    'counselling_active' => $counsellingAssessment['active'] ?? false,
                ]);
            }

            if ($contactCapturedThisMessage) {
                $stillCapturing = ($qualification['active'] ?? false)
                    && filled($qualification['next_question'] ?? null);

                if ($stillCapturing) {
                    $content = 'Thanks, I have noted your details.';
                    $content = $this->progressiveQualification->applyToAssistantReply(
                        $content,
                        'knowledge_answer',
                        $qualification,
                        $qualification['lead'] ?? $conversation->lead,
                    );

                    return Message::query()->create([
                        'tenant_id' => $session->tenant_id,
                        'conversation_id' => $conversation->id,
                        'role' => MessageRole::Assistant->value,
                        'body' => $content,
                        'metadata' => ['type' => 'contact_capture_continue'],
                    ]);
                }

                return Message::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'conversation_id' => $conversation->id,
                    'role' => MessageRole::Assistant->value,
                    'body' => $this->contactDetailsSavedMessage(),
                    'metadata' => ['type' => 'contact_saved'],
                ]);
            }

            $counsellingFallback = $this->counsellingFlow->buildProviderFailureFallback(
                $counsellingAssessment,
                $context,
                $body,
            );

            if ($counsellingFallback !== null) {
                return Message::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'conversation_id' => $conversation->id,
                    'role' => MessageRole::Assistant->value,
                    'body' => $counsellingFallback,
                    'metadata' => ['type' => 'counselling_continuity'],
                ]);
            }

            $knowledgeFallback = $this->buildKnowledgeFallbackReply(
                $knowledge,
                $failureCount,
                $session->tenant,
                $understanding->languageStyle ?? 'english',
                true,
            );

            if ($knowledgeFallback !== null) {
                $type = 'knowledge_fallback';

                $message = Message::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'conversation_id' => $conversation->id,
                    'role' => MessageRole::Assistant->value,
                    'body' => $knowledgeFallback,
                    'metadata' => ['type' => $type],
                ]);
                $this->syncKnowledgeContextAfterReply($conversation, $understanding, $knowledge, $type);

                return $message;
            }

            $message = Message::query()->create([
                'tenant_id' => $session->tenant_id,
                'conversation_id' => $conversation->id,
                'role' => MessageRole::Assistant->value,
                'body' => $this->safeFallbackMessage($session->tenant_id),
                'metadata' => ['type' => 'provider_unavailable'],
            ]);
            $this->knowledgeContext->incrementFailure($conversation);

            return $message;
        });

        $fieldKey = $this->counsellingFlow->fieldKeyFromLabel($counsellingAssessment['next_field'] ?? null);
        $replyBody = (string) ($reply->body ?? '');
        $replyType = is_array($reply->metadata ?? null) ? ($reply->metadata['type'] ?? null) : null;

        if ($fieldKey !== null
            && ($counsellingAssessment['next_question'] ?? null)
            && str_contains(mb_strtolower($replyBody), mb_strtolower((string) $counsellingAssessment['next_question']))
        ) {
            $this->counsellingFlow->recordAskedField($conversation->fresh()->lead, $fieldKey);
        } elseif (($qualification['active'] ?? false)
            && ($qualification['next_question'] ?? null)
            && ! in_array($replyType, ['clarification', 'provider_unavailable', 'contact_saved'], true)
        ) {
            $this->progressiveQualification->markAskedIfEmitted(
                $qualification['lead'] ?? $conversation->fresh()->lead,
                $qualification['next_field'] ?? null,
                $qualification['next_question'] ?? null,
                $replyBody,
                $reply,
            );
        } elseif (($inquiryRecommendationAssessment['active'] ?? false)
            && filled($inquiryRecommendationAssessment['url'] ?? null)
            && str_contains($replyBody, (string) $inquiryRecommendationAssessment['url'])
        ) {
            $this->inquiryRecommendation->recordRecommended($conversation->fresh()->lead);
        }

        $handoff = $this->handoffPromotion->evaluate(
            $conversation->fresh(),
            $body,
            $reply,
            $knowledge,
        );

        return $this->widgetTurnPayload(
            $resolved['visitor_message'],
            $reply,
            $conversation->fresh()->mode->value,
            $handoff,
            $this->shouldOfferLocationChip($counsellingAssessment, $contactCaptureAssessment, $context),
            $qualification,
        );
    }

    /**
     * @param  array{prominent: bool, reason: ?string}  $handoff
     * @param  array<string, mixed>  $qualification
     * @return array<string, mixed>
     */
    private function widgetTurnPayload(
        Message $visitorMessage,
        ?Message $reply,
        string $mode,
        array $handoff,
        bool $showLocationChip,
        array $qualification = [],
    ): array {
        $handoffRequested = in_array($mode, ['handoff_requested', 'human'], true)
            || (bool) ($qualification['handoff_requested'] ?? false);

        return [
            'visitor_message' => $visitorMessage,
            'reply' => $reply,
            'mode' => $mode,
            'handoff_prominent' => (bool) ($handoff['prominent'] ?? false),
            'handoff_eligible' => ((bool) ($handoff['prominent'] ?? false)) || $handoffRequested,
            'handoff_requested' => $handoffRequested,
            'show_location_chip' => $showLocationChip,
            'visitor_profile' => [
                'resolved_visitor_name' => $qualification['resolved_visitor_name'] ?? null,
                'name_source' => $qualification['name_source'] ?? null,
                'resolved_mobile' => $qualification['resolved_mobile'] ?? null,
                'mobile_source' => $qualification['mobile_source'] ?? null,
                'resolved_city' => $qualification['resolved_city'] ?? null,
                'city_source' => $qualification['city_source'] ?? null,
                'next_missing_required_field' => $qualification['next_missing_required_field']
                    ?? $qualification['next_field']
                    ?? null,
                'lead_complete' => (bool) ($qualification['lead_complete'] ?? false),
                'handoff_eligible' => ((bool) ($handoff['prominent'] ?? false)) || $handoffRequested,
                'handoff_requested' => $handoffRequested,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $counsellingAssessment
     * @param  array<string, mixed>  $context
     * @return array{active: bool, next_field: ?string, next_question: ?string}
     */
    private function contactCaptureAssessment(array $counsellingAssessment, Conversation $conversation, array $context): array
    {
        if ($counsellingAssessment['active'] ?? false) {
            return [
                'active' => false,
                'next_field' => null,
                'next_question' => null,
            ];
        }

        return $this->contactCapture->assess($conversation, $context);
    }

    /**
     * @param  array<string, mixed>  $counsellingAssessment
     * @param  array{active: bool, next_field: ?string, next_question: ?string}  $contactCaptureAssessment
     * @param  array<string, mixed>  $context
     * @return array{active: bool, url: ?string}
     */
    private function inquiryRecommendationAssessment(
        array $counsellingAssessment,
        array $contactCaptureAssessment,
        Conversation $conversation,
        array $context,
    ): array {
        if ($counsellingAssessment['active'] ?? false) {
            return [
                'active' => false,
                'url' => null,
            ];
        }

        if ($contactCaptureAssessment['active'] ?? false) {
            return [
                'active' => false,
                'url' => null,
            ];
        }

        return $this->inquiryRecommendation->assess($conversation, $context);
    }

    /**
     * @param  array<string, mixed>  $counsellingAssessment
     * @param  array{active: bool, next_field: ?string, next_question: ?string}  $contactCaptureAssessment
     * @param  array<string, mixed>  $context
     */
    private function shouldOfferLocationChip(array $counsellingAssessment, array $contactCaptureAssessment, array $context): bool
    {
        if (! blank($context['city_state'] ?? null) || ! blank($context['location'] ?? null)) {
            return false;
        }

        $metadata = is_array($context['metadata'] ?? null) ? $context['metadata'] : [];

        if (isset($metadata['geo_latitude'], $metadata['geo_longitude']) || ! empty($metadata['location_consented'])) {
            return false;
        }

        if ($counsellingAssessment['active'] ?? false) {
            if (($counsellingAssessment['next_field'] ?? null) === 'student city/state') {
                return true;
            }

            $metadata = is_array($context['metadata'] ?? null) ? $context['metadata'] : [];
            $askedFields = is_array($metadata['counselling_asked_fields'] ?? null)
                ? $metadata['counselling_asked_fields']
                : [];

            return in_array('student_city_state', $askedFields, true);
        }

        return $this->contactCapture->shouldOfferLocationChip($contactCaptureAssessment);
    }

    /**
     * @return array{
     *     saved: bool,
     *     city: ?string,
     *     state: ?string,
     *     city_state: ?string,
     *     reply: ?Message,
     *     show_location_chip: bool,
     *     visitor_profile: ?array<string, mixed>
     * }
     */
    public function updateVisitorLocation(
        WidgetSession $session,
        string $city,
        ?string $state = null,
        ?float $latitude = null,
        ?float $longitude = null,
    ): array {
        $empty = [
            'saved' => false,
            'city' => null,
            'state' => null,
            'city_state' => null,
            'reply' => null,
            'show_location_chip' => true,
            'visitor_profile' => null,
        ];

        $conversation = $session->conversation->fresh()->loadMissing('lead');
        $lead = $conversation->lead ?? $this->leadExtraction->ensureWidgetLead($session->tenant, $conversation);

        if ($lead === null) {
            return $empty;
        }

        if ($latitude !== null && $longitude !== null) {
            $resolved = $this->browserLocation->reverse($latitude, $longitude);

            if ($resolved !== null) {
                $city = $resolved['city'];
                $state = $resolved['state'] ?? $state;
            }
        }

        $city = trim($city);
        $state = $state !== null ? trim($state) : null;

        if ($city === '' || $city === 'Nearby area') {
            return $empty;
        }

        $cityState = trim($city.($state ? ', '.$state : ''));

        $lead = $this->leadMetadataUpdate->mergeExtractedData($lead, [
            'location' => $city,
            'state' => $state,
            'metadata' => array_filter([
                'city_state' => $cityState,
                'location_source' => 'browser_geolocation',
                'location_provenance' => 'browser_geolocation',
                'location_consented' => true,
                'geo_latitude' => $latitude,
                'geo_longitude' => $longitude,
                'field_provenance' => [
                    'location' => [
                        'extraction_method' => 'browser_geolocation',
                        'confidence' => 0.95,
                        'source_type' => 'browser_geolocation',
                    ],
                ],
            ], fn ($value) => $value !== null),
        ], [
            'overwrite_location' => true,
            'append_contact_asked_field' => 'contact_city_state',
            'enquiry_summary_append' => 'Location: '.$cityState,
        ]);

        $conversation->refresh()->loadMissing('lead');

        $qualification = $this->progressiveQualification->processTurn(
            $session->tenant,
            $conversation,
            'Shared location via browser',
            null,
            null,
            [
                'force_activate' => true,
                'location_captured_via_button' => true,
            ],
        );

        $content = 'Thanks for sharing your location.';
        if (filled($qualification['next_question'] ?? null)) {
            $content = $this->progressiveQualification->applyToAssistantReply(
                $content,
                'contact_capture_continue',
                $qualification,
                $qualification['lead'] ?? $conversation->lead,
            );
        } elseif ((bool) ($qualification['contact_ready'] ?? false)) {
            $content = $this->contactDetailsSavedMessage();
        }

        $reply = Message::query()->create([
            'tenant_id' => $session->tenant_id,
            'conversation_id' => $conversation->id,
            'role' => MessageRole::Assistant->value,
            'body' => $content,
            'metadata' => [
                'type' => 'location_capture_continue',
                'location_source' => 'browser_geolocation',
            ],
        ]);

        $this->progressiveQualification->markAskedIfEmitted(
            $qualification['lead'] ?? $conversation->lead,
            $qualification['next_field'] ?? null,
            $qualification['next_question'] ?? null,
            $content,
            $reply,
        );

        return [
            'saved' => true,
            'city' => $city,
            'state' => $state,
            'city_state' => $cityState,
            'reply' => $reply,
            'show_location_chip' => false,
            'visitor_profile' => [
                'resolved_visitor_name' => $qualification['resolved_visitor_name'] ?? null,
                'name_source' => $qualification['name_source'] ?? null,
                'resolved_mobile' => $qualification['resolved_mobile'] ?? null,
                'mobile_source' => $qualification['mobile_source'] ?? null,
                'resolved_city' => $qualification['resolved_city'] ?? $cityState,
                'city_source' => $qualification['city_source'] ?? 'browser_geolocation',
                'next_missing_required_field' => $qualification['next_missing_required_field']
                    ?? $qualification['next_field']
                    ?? null,
                'lead_complete' => (bool) ($qualification['lead_complete'] ?? false),
                'handoff_eligible' => (bool) ($qualification['handoff_eligible'] ?? false),
                'handoff_requested' => (bool) ($qualification['handoff_requested'] ?? false),
            ],
        ];
    }

    public function submitOfflineIntake(
        WidgetSession $session,
        string $message,
        ?string $name = null,
        ?string $email = null,
    ): Message {
        $message = trim($message);

        if ($message === '') {
            throw ValidationException::withMessages(['message' => 'Message cannot be empty.']);
        }

        if (strlen($message) > config('widget.max_offline_message_length', 2000)) {
            throw ValidationException::withMessages(['message' => 'Message is too long.']);
        }

        return DB::transaction(function () use ($session, $message, $name, $email): Message {
            $conversation = $session->conversation;

            $intake = Message::query()->create([
                'tenant_id' => $session->tenant_id,
                'conversation_id' => $conversation->id,
                'role' => MessageRole::OfflineIntake->value,
                'body' => $message,
                'metadata' => array_filter([
                    'name' => $name,
                    'email' => $email,
                ]),
            ]);

            $conversation->update(['last_message_at' => now()]);

            return $intake;
        });
    }

    public function listMessages(Conversation $conversation): array
    {
        return $conversation->messages()
            ->orderBy('created_at')
            ->get()
            ->filter(fn (Message $message) => $message->role->isPublicWidgetVisible())
            ->map(fn (Message $message) => app(ConversationMessageService::class)->serializePublicMessage($message))
            ->all();
    }

    private function safeFallbackMessage(int $tenantId): string
    {
        $settings = TenantSettings::query()->where('tenant_id', $tenantId)->first();
        $handover = trim((string) ($settings?->human_transfer_message ?? ''));

        if ($handover !== '') {
            return Str::limit($handover, (int) config('ai.max_output_chars', 3000), '');
        }

        return 'Our assistant is temporarily unavailable. Please try again shortly or contact our team.';
    }

    private function isConversationalIntentReply(Message $reply): bool
    {
        return ($reply->metadata['type'] ?? null) === 'conversational_intent';
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     * @param  array<string, array<int, array<string, mixed>>>  $byIntent
     * @param  list<string>  $missingIntents
     * @return array<string, mixed>|null
     */
    private function maybeDeterministicKnowledgeReply(
        WidgetSession $session,
        Conversation $conversation,
        string $body,
        \App\Services\Knowledge\KnowledgeQueryUnderstanding $understanding,
        array $knowledge,
        array $byIntent,
        array $missingIntents,
        int $failureCount,
        int $contactThreshold,
        Message $visitorMessage,
        mixed $subscription,
        bool $reserved,
        array $qualification = [],
        ?array $structuredFeeResolution = null,
        ?array $structuredDocumentResolution = null,
        ?string $structuredFeeSkipReason = null,
        array $counsellingAssessment = [],
        array $contactCaptureAssessment = [],
        array $context = [],
    ): ?array {
        $style = $understanding->languageStyle;

        if ($understanding->isAmbiguous()) {
            return $this->finishDeterministicReply(
                $session,
                $conversation,
                $visitorMessage,
                $subscription,
                $reserved,
                $this->evidenceComposer->composeClarification('course', null, $understanding->detectedLocation, $style),
                'clarification',
                $understanding,
                $knowledge,
                true,
                $qualification,
                $counsellingAssessment,
                $contactCaptureAssessment,
                $context,
            );
        }

        // Book / product intent takes precedence over structured course fees.
        if ($this->queryUnderstanding->hasBookProductIntent($understanding->intents)
            && $understanding->resolvedEntity !== null) {
            $bookIntent = in_array('book_price', $understanding->intents, true) ? 'book_price' : 'book_purchase';
            $documentResolution = $structuredDocumentResolution ?? $this->structuredDocuments->resolveForUnderstanding(
                $session->tenant,
                $understanding,
                $session->tenant_site_id,
            );
            $bookKnowledge = array_values(array_filter(
                array_merge(
                    $byIntent['book_purchase'] ?? [],
                    $byIntent['book_price'] ?? [],
                    $knowledge,
                ),
                static function (array $hit): bool {
                    $blob = mb_strtolower(
                        trim(((string) ($hit['title'] ?? '')).' '.((string) ($hit['excerpt'] ?? ''))),
                    );

                    return (bool) preg_match('/\b(book|handbook|manual|shop|store|buy|order|essential drugs)\b/u', $blob);
                },
            ));

            $storeLink = $documentResolution['store_link'] ?? null;
            $entityLabel = $documentResolution['course']?->short_name
                ?: $documentResolution['course']?->name
                ?: $understanding->resolvedEntity;

            $replyBody = $this->evidenceComposer->composeBookAnswer(
                $bookIntent,
                (string) $entityLabel,
                is_array($storeLink) ? $storeLink : null,
                $bookKnowledge,
                $style,
            );

            return $this->finishDeterministicReply(
                $session,
                $conversation,
                $visitorMessage,
                $subscription,
                $reserved,
                $replyBody,
                'knowledge_answer',
                $understanding,
                $knowledge !== [] ? $knowledge : $bookKnowledge,
                false,
                $qualification,
                $counsellingAssessment,
                $contactCaptureAssessment,
                $context,
            );
        }

        // Structured published fees for the explicitly resolved course (no cross-course fallback).
        if ($this->queryUnderstanding->hasCourseFeeIntent($understanding->intents)
            && $understanding->resolvedEntity !== null) {
            $feeResolution = $structuredFeeResolution ?? $this->structuredFees->resolveForUnderstanding(
                $session->tenant,
                $understanding,
                $session->tenant_site_id,
            );

            if (($feeResolution['fees'] ?? []) !== []) {
                $entityLabel = $feeResolution['course']?->short_name
                    ?: $feeResolution['course']?->name
                    ?: $understanding->resolvedEntity;

                $replyBody = $this->evidenceComposer->composeFeeAnswer(
                    (string) $entityLabel,
                    $feeResolution['fees'],
                    $style,
                );

                return $this->finishDeterministicReply(
                    $session,
                    $conversation,
                    $visitorMessage,
                    $subscription,
                    $reserved,
                    $replyBody,
                    'knowledge_answer',
                    $understanding,
                    $knowledge,
                    false,
                    $qualification,
                    $counsellingAssessment,
                    $contactCaptureAssessment,
                    $context,
                );
            }
        } elseif ($structuredFeeSkipReason !== null) {
            // Skip reason retained for debugger / callers; structured fees must not run.
        }

        // Unknown short course abbreviations / hinglish interest ("Mujhe xyz krna h") —
        // not general multi-word questions that should reach the provider.
        if ($knowledge === []
            && $this->looksLikeUnknownCourseAbbreviation($body, $understanding)
            && $understanding->resolvedEntity === null
            && ! $understanding->isAmbiguous()) {
            return $this->finishDeterministicReply(
                $session,
                $conversation,
                $visitorMessage,
                $subscription,
                $reserved,
                $this->evidenceComposer->composeClarification('unresolved_entity', null, null, $style),
                'clarification',
                $understanding,
                $knowledge,
                true,
                $qualification,
                $counsellingAssessment,
                $contactCaptureAssessment,
                $context,
            );
        }

        $locationIntents = array_intersect($understanding->intents, ['location', 'centre', 'address', 'online', 'delivery_mode']);
        $hasLocationPreposition = (bool) preg_match('/\b(in|at|mai|mein|near|from)\b/iu', $body);
        $isBarePlaceQuery = count($understanding->meaningfulTokens) <= 2
            && $understanding->detectedLocation !== null
            && $understanding->missingClarification === 'course';
        if ($understanding->detectedLocation !== null
            && $understanding->resolvedEntity === null
            && ($hasLocationPreposition || $isBarePlaceQuery || ($locationIntents !== [] && $hasLocationPreposition))) {
            return $this->finishDeterministicReply(
                $session,
                $conversation,
                $visitorMessage,
                $subscription,
                $reserved,
                $this->evidenceComposer->composeLocationAnswer(
                    'missing_course',
                    null,
                    $understanding->detectedLocation,
                    null,
                    $style,
                ),
                'clarification',
                $understanding,
                $knowledge,
                true,
                $qualification,
                $counsellingAssessment,
                $contactCaptureAssessment,
                $context,
            );
        }

        if ($understanding->detectedLocation !== null
            && $understanding->resolvedEntity !== null
            && $locationIntents !== []) {
            $locationHits = array_merge(
                $byIntent['location'] ?? [],
                $byIntent['centre'] ?? [],
                $byIntent['address'] ?? [],
            );
            $onlineHits = array_merge($byIntent['online'] ?? [], $byIntent['delivery_mode'] ?? []);
            $locationMentionsCity = $this->knowledgeMentionsToken($locationHits, $understanding->detectedLocation);

            if ($locationMentionsCity) {
                $excerpt = (string) ($locationHits[0]['excerpt'] ?? '');
                $reply = $this->evidenceComposer->composeLocationAnswer(
                    'verified_centre',
                    $understanding->resolvedEntity,
                    $understanding->detectedLocation,
                    ['excerpt' => $excerpt],
                    $style,
                );
            } elseif ($this->knowledgeMentionsOnlineDelivery($onlineHits) || $this->knowledgeMentionsOnlineDelivery($knowledge)) {
                $reply = $this->evidenceComposer->composeLocationAnswer(
                    'online_only',
                    $understanding->resolvedEntity,
                    $understanding->detectedLocation,
                    ['excerpt' => (string) (($onlineHits[0]['excerpt'] ?? $knowledge[0]['excerpt'] ?? ''))],
                    $style,
                );
            } elseif ($this->knowledgeMentionsOnlineAdmissionOnly($knowledge)) {
                $reply = $this->evidenceComposer->composeLocationAnswer(
                    'admission_online_not_study',
                    $understanding->resolvedEntity,
                    $understanding->detectedLocation,
                    null,
                    $style,
                );
            } else {
                $reply = $this->evidenceComposer->composeLocationAnswer(
                    'incomplete_inventory',
                    $understanding->resolvedEntity,
                    $understanding->detectedLocation,
                    null,
                    $style,
                );
            }

            return $this->finishDeterministicReply(
                $session,
                $conversation,
                $visitorMessage,
                $subscription,
                $reserved,
                $reply,
                $locationMentionsCity || $onlineHits !== [] || $knowledge !== [] ? 'partial_answer' : 'clarification',
                $understanding,
                $knowledge,
                $knowledge === [] && ! $locationMentionsCity,
                $qualification,
                $counsellingAssessment,
                $contactCaptureAssessment,
                $context,
            );
        }

        // Partial multi-intent: some intents found, some missing — answer verified parts without contact dump.
        $foundMap = [];
        foreach ($byIntent as $intent => $hits) {
            if ($hits !== []) {
                $foundMap[$intent] = (string) ($hits[0]['excerpt'] ?? $hits[0]['title'] ?? '');
            }
        }
        if ($foundMap !== [] && $missingIntents !== [] && count($understanding->intents) > 1) {
            return $this->finishDeterministicReply(
                $session,
                $conversation,
                $visitorMessage,
                $subscription,
                $reserved,
                $this->evidenceComposer->composePartialAnswer(
                    $foundMap,
                    $missingIntents,
                    $understanding->resolvedEntity,
                    $understanding->detectedLocation,
                    $style,
                ),
                'partial_answer',
                $understanding,
                $knowledge,
                false,
                $qualification,
                $counsellingAssessment,
                $contactCaptureAssessment,
                $context,
            );
        }

        // Empty-knowledge first-miss clarification is applied after the provider path
        // (enhanceReplyIfNeeded / buildKnowledgeFallbackReply) so provider failures,
        // idempotency, and token reservation remain intact.

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     * @return array<string, mixed>
     */
    private function finishDeterministicReply(
        WidgetSession $session,
        Conversation $conversation,
        Message $visitorMessage,
        mixed $subscription,
        bool $reserved,
        string $body,
        string $type,
        \App\Services\Knowledge\KnowledgeQueryUnderstanding $understanding,
        array $knowledge,
        bool $countAsFailure,
        array $qualification = [],
        array $counsellingAssessment = [],
        array $contactCaptureAssessment = [],
        array $context = [],
    ): array {
        if ($subscription !== null && $reserved) {
            $this->usage->releaseReservation($session->tenant, UsageMetric::AiRuns, $subscription);
        }

        // Partial / knowledge answers may append one progressive qualification question.
        // Clarifications must not be overloaded with personal-data questions.
        if (($qualification['active'] ?? false)
            && ($qualification['next_question'] ?? null)
            && ! in_array($type, ['clarification', 'conversational_intent', 'provider_unavailable'], true)
        ) {
            $body = $this->progressiveQualification->applyToAssistantReply(
                $body,
                $type,
                $qualification,
                $qualification['lead'] ?? $conversation->lead,
                null,
            );
        }

        $reply = DB::transaction(function () use ($session, $conversation, $visitorMessage, $body, $type, $understanding, $knowledge, $countAsFailure): Message {
            $conversation->update([
                'last_message_at' => now(),
                'last_visitor_message_at' => now(),
            ]);

            $message = Message::query()->create([
                'tenant_id' => $session->tenant_id,
                'conversation_id' => $conversation->id,
                'role' => MessageRole::Assistant->value,
                'body' => $body,
                'metadata' => [
                    'type' => $type,
                    'triggering_message_uuid' => $visitorMessage->uuid,
                ],
            ]);

            $this->syncKnowledgeContextAfterReply($conversation, $understanding, $knowledge, $type, $countAsFailure);

            return $message;
        });

        if (($qualification['active'] ?? false) && ($qualification['next_question'] ?? null)) {
            $this->progressiveQualification->markAskedIfEmitted(
                $qualification['lead'] ?? $conversation->fresh()->lead,
                $qualification['next_field'] ?? null,
                $qualification['next_question'] ?? null,
                (string) $reply->body,
                $reply,
            );
        }

        $handoff = $this->handoffPromotion->evaluate($conversation->fresh(), (string) $visitorMessage->body, $reply, $knowledge);

        $chipAssessment = $contactCaptureAssessment;
        if (($qualification['active'] ?? false) && ($qualification['next_field'] ?? null)) {
            $chipAssessment = [
                'active' => true,
                'next_field' => $qualification['next_field'],
                'next_question' => $qualification['next_question'] ?? null,
            ];
        }

        $freshContext = $context !== [] ? $context : $this->contextBuilder->build($conversation->fresh()->loadMissing('lead'));

        return $this->widgetTurnPayload(
            $visitorMessage,
            $reply,
            $conversation->fresh()->mode->value,
            $handoff,
            $this->shouldOfferLocationChip($counsellingAssessment, $chipAssessment, $freshContext),
            $qualification,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     */
    private function syncKnowledgeContextAfterReply(
        Conversation $conversation,
        \App\Services\Knowledge\KnowledgeQueryUnderstanding $understanding,
        array $knowledge,
        string $responseType,
        bool $countAsFailure = false,
    ): void {
        $conversation = $conversation->fresh() ?? $conversation;

        if ($countAsFailure || ($knowledge === [] && in_array($responseType, ['clarification', 'knowledge_fallback', 'provider_unavailable'], true))) {
            $this->knowledgeContext->incrementFailure($conversation);
            if ($responseType === 'clarification') {
                $this->knowledgeContext->rememberClarification(
                    $conversation,
                    $understanding->missingClarification ?? 'course',
                );
            }

            return;
        }

        if ($understanding->resolvedEntity !== null
            && ! $understanding->isAmbiguous()
            && ($knowledge !== [] || $responseType === 'knowledge_answer')
        ) {
            $this->knowledgeContext->rememberSuccessfulEntity(
                $conversation,
                $understanding->resolvedEntity,
                $understanding->resolvedKnowledgeItemId,
                $understanding->detectedLocation,
                $understanding->intents[0] ?? null,
                $knowledge[0]['title'] ?? $understanding->resolvedEntity,
                true,
                $understanding->resolvedCourseId,
            );

            return;
        }

        if ($understanding->detectedLocation !== null) {
            $this->knowledgeContext->rememberLocation($conversation, $understanding->detectedLocation);
        }

        if ($knowledge !== []) {
            $this->knowledgeContext->resetFailures($conversation);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $hits
     */
    private function knowledgeMentionsToken(array $hits, string $token): bool
    {
        $needle = mb_strtolower($token);
        foreach ($hits as $hit) {
            $hay = mb_strtolower((string) ($hit['title'] ?? '').' '.(string) ($hit['excerpt'] ?? ''));
            if (str_contains($hay, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True for short unknown-course prompts (e.g. "Mujhe xyz krna h"), not free-form AI questions.
     */
    private function looksLikeUnknownCourseAbbreviation(
        string $body,
        \App\Services\Knowledge\KnowledgeQueryUnderstanding $understanding,
    ): bool {
        if ($understanding->intents !== []) {
            return false;
        }

        $tokens = $understanding->meaningfulTokens;
        if ($tokens === [] || count($tokens) > 2) {
            return false;
        }

        $candidate = $tokens[0];
        if (mb_strlen($candidate) < 2 || mb_strlen($candidate) > 8) {
            return false;
        }

        if (preg_match('/\d/', $candidate)) {
            return false;
        }

        $lower = mb_strtolower($body);
        $interestCue = (bool) preg_match(
            '/\b(mujhe|muje|karna|krna|chahiye|lena|want|interested|course)\b/u',
            $lower,
        );

        // Bare programme-code style messages only (e.g. "xyz"), not ordinary English words.
        $trimmed = trim($body);
        $pureCode = count($tokens) === 1
            && strcasecmp($trimmed, $candidate) === 0
            && (bool) preg_match('/^[a-z0-9]{2,8}$/i', $candidate)
            && ! preg_match('/[aeiou]/i', $candidate);

        return $interestCue || $pureCode;
    }

    /**
     * @param  array<int, array<string, mixed>>  $hits
     */
    private function knowledgeMentionsOnlineDelivery(array $hits): bool
    {
        foreach ($hits as $hit) {
            $hay = mb_strtolower((string) ($hit['title'] ?? '').' '.(string) ($hit['excerpt'] ?? ''));
            if (preg_match('/\b(online\s+(?:learning|classes|course|study|mode)|study\s+online|distance\s+learning|hybrid)\b/', $hay)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $hits
     */
    private function knowledgeMentionsOnlineAdmissionOnly(array $hits): bool
    {
        $admissionOnline = false;
        $studyOnline = false;
        foreach ($hits as $hit) {
            $hay = mb_strtolower((string) ($hit['title'] ?? '').' '.(string) ($hit['excerpt'] ?? ''));
            if (preg_match('/\b(apply\s+online|online\s+admission|online\s+registration|online\s+enquiry)\b/', $hay)) {
                $admissionOnline = true;
            }
            if (preg_match('/\b(online\s+(?:learning|classes|course|study)|study\s+online)\b/', $hay)) {
                $studyOnline = true;
            }
        }

        return $admissionOnline && ! $studyOnline;
    }

    /**
     * @param  array<int, array<string, mixed>>  $knowledge
     */
    private function buildKnowledgeFallbackReply(
        array $knowledge,
        int $failureCount = 0,
        mixed $tenant = null,
        string $languageStyle = 'english',
        bool $providerFailed = false,
    ): ?string {
        if ($knowledge === []) {
            if (! $this->knowledgeFallback->isEnabled()) {
                return null;
            }

            // Provider failures always use the safe knowledge/contact fallback — staged
            // clarification applies to retrieval misses, not transport/provider errors.
            $threshold = (int) config('knowledge.fallback.contact_after_failures', 2);
            if (
                ! $providerFailed
                && $failureCount < $threshold
                && (bool) config('knowledge.fallback.clarification_first', true)
            ) {
                return $this->knowledgeFallback->clarificationReply('course', null, null, $languageStyle);
            }

            return $this->knowledgeFallback->reply(null, $tenant instanceof \App\Models\Tenant ? $tenant : null);
        }

        $excerpt = trim((string) ($knowledge[0]['excerpt'] ?? ''));

        if ($excerpt === '') {
            return null;
        }

        return Str::limit($excerpt, (int) config('ai.max_output_chars', 3000), '')
            .' Would you like to know anything else?';
    }

    private function contactDetailsSavedMessage(): string
    {
        return 'Thanks, I have saved your details. A counsellor can follow up if needed. Would you like to ask another question?';
    }

    private function explicitHandoffOfferMessage(): string
    {
        return 'Sure, I can connect you with a counsellor. Please click the button below.';
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function wasContactCaptured(array $extracted): bool
    {
        if (! empty($extracted['mobile']) || ! empty($extracted['email'])) {
            return true;
        }

        return $this->nameGuard->isValidPersonName($extracted['full_name'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function wasProgressiveFieldCaptured(array $extracted): bool
    {
        if (filled($extracted['location'] ?? null)
            || filled($extracted['full_name'] ?? null)
            || filled($extracted['mobile'] ?? null)
            || filled($extracted['email'] ?? null)
        ) {
            return true;
        }

        $meta = is_array($extracted['metadata'] ?? null) ? $extracted['metadata'] : [];

        return filled($meta['class_12_passing_year'] ?? null)
            || filled($meta['class_12_subjects'] ?? null);
    }

    private function waitingReply(Conversation $conversation): ?Message
    {
        if ($conversation->mode !== ConversationMode::HandoffRequested) {
            return null;
        }

        return $conversation->messages()
            ->where('role', MessageRole::System->value)
            ->where('metadata->type', 'handoff_ack')
            ->latest('id')
            ->first();
    }
}
