<?php

namespace App\Services\Leads;

use App\Enums\Conversations\MessageRole;
use App\Enums\Leads\LeadQualificationStatus;
use App\Enums\Leads\LeadSource;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\Knowledge\ConversationKnowledgeContextService;
use App\Services\Knowledge\KnowledgeQueryUnderstanding;

/**
 * Progressive, tenant-safe lead qualification (P4C).
 *
 * Answer-first orchestration lives in ConversationService; this service owns
 * activation, extraction merge, next-field selection, deterministic questions,
 * asked-field bookkeeping, and provenance.
 */
class ProgressiveLeadQualificationService
{
    public const META_KEY = 'progressive_qualification';

    public function __construct(
        private readonly LeadNameGuard $nameGuard,
        private readonly LeadMobileNormalizer $mobileNormalizer,
        private readonly LeadIdentityResolver $identity,
        private readonly LeadMetadataUpdateService $metadataUpdate,
        private readonly LeadCreationService $creation,
        private readonly ConversationKnowledgeContextService $knowledgeContext,
        private readonly VisitorProfileResolutionService $visitorProfile,
    ) {}

    public function isEnabled(?Tenant $tenant = null): bool
    {
        $settings = $tenant?->settings;
        $override = is_array($settings?->metadata ?? null)
            ? ($settings->metadata['progressive_qualification']['enabled'] ?? null)
            : null;

        if ($override !== null) {
            return (bool) $override;
        }

        return (bool) config('leads.progressive.enabled', true);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{
     *     active: bool,
     *     activated: bool,
     *     next_field: ?string,
     *     next_question: ?string,
     *     lead: ?Lead,
     *     extracted: array<string, mixed>,
     *     rejected: array<string, mixed>,
     *     known_fields: list<string>,
     *     missing_fields: list<string>,
     *     contact_ready: bool,
     *     invalid_mobile: bool
     * }
     */
    public function processTurn(
        Tenant $tenant,
        Conversation $conversation,
        string $visitorMessage,
        ?Message $visitorMessageModel = null,
        ?KnowledgeQueryUnderstanding $understanding = null,
        array $options = [],
    ): array {
        $inactive = $this->resultSkeleton();

        if (! $this->isEnabled($tenant)) {
            return $inactive;
        }

        $extractedBundle = $this->extractFields($tenant, $conversation, $visitorMessage, $understanding);
        $extracted = $extractedBundle['extracted'];
        $rejected = $extractedBundle['rejected'];

        $lead = $this->resolveLead($tenant, $conversation, $extracted, $visitorMessage);

        if ($lead !== null && $extracted !== []) {
            $lead = $this->mergeIntoLead($lead, $extracted, $visitorMessageModel, $options);
            $conversation->refresh()->loadMissing('lead');
            $lead = $conversation->lead ?? $lead;
        }

        if ($lead !== null && ($rejected['mobile'] ?? false)) {
            $this->recordInvalidAttempt($lead, 'mobile', $visitorMessageModel);
        }

        $profile = $this->visitorProfile->resolve($tenant, $conversation, $lead, $extracted, [
            'handoff_eligible' => (bool) ($options['handoff_eligible'] ?? false),
            'restored_session' => (bool) ($options['restored_session'] ?? false),
            'conversation_restarted' => (bool) ($options['conversation_restarted'] ?? false),
        ]);

        $known = $profile['known_fields'];
        $missing = $this->missingFields($tenant, $known);
        $activated = $this->shouldActivate(
            $tenant,
            $conversation,
            $visitorMessage,
            $understanding,
            $extracted,
            $options,
            $lead,
        );

        if ($lead !== null && $activated) {
            $this->markActivated($lead);
            $lead = $lead->fresh() ?? $lead;
        }

        $nextField = null;
        $nextQuestion = null;

        if ($activated && $lead !== null) {
            $nextField = $this->selectNextField($tenant, $lead, $conversation, $missing);
            if ($nextField !== null) {
                $style = $understanding?->languageStyle ?? $this->inferLanguageStyle($visitorMessage);
                $nextQuestion = $this->questionForField($nextField, $style);
            }
        }

        // Soft correction when mobile was invalid and that is the next logical field.
        $invalidMobile = (bool) ($rejected['mobile'] ?? false);
        if ($invalidMobile && $activated && $lead !== null) {
            $style = $understanding?->languageStyle ?? $this->inferLanguageStyle($visitorMessage);
            $nextField = 'mobile';
            $nextQuestion = $this->invalidMobileQuestion($style);
        }

        if ($lead !== null && $this->isContactReady($tenant, $known)) {
            $this->markContactReady($lead);
            $lead = $lead->fresh() ?? $lead;
        }

        // Never ask for a field the resolved profile already has.
        if ($nextField !== null && in_array($nextField, $known, true)) {
            $missing = $this->missingFields($tenant, $known);
            $nextField = $this->selectNextField($tenant, $lead, $conversation, $missing);
            $nextQuestion = $nextField !== null
                ? $this->questionForField($nextField, $understanding?->languageStyle ?? $this->inferLanguageStyle($visitorMessage))
                : null;
        }

        return [
            'active' => $activated && $nextQuestion !== null,
            'activated' => $activated,
            'next_field' => $nextField,
            'next_question' => $nextQuestion,
            'lead' => $lead,
            'extracted' => $extracted,
            'rejected' => $rejected,
            'known_fields' => $known,
            'missing_fields' => $this->missingFields($tenant, $known),
            'contact_ready' => $lead !== null && $this->isContactReady($tenant, $known),
            'invalid_mobile' => $invalidMobile,
            'location_already_present' => in_array('location', $known, true),
            'location_source' => $profile['location_source'],
            'lead_complete' => $profile['lead_complete'] && $this->missingFields($tenant, $known) === [],
            'resolved_visitor_name' => $profile['full_name'],
            'name_source' => $profile['full_name_source'],
            'resolved_mobile' => $profile['mobile'],
            'mobile_source' => $profile['mobile_source'],
            'resolved_city' => $profile['location'],
            'city_source' => $profile['location_source'],
            'next_missing_required_field' => $profile['next_missing_required_field'],
            'handoff_eligible' => $profile['handoff_eligible'],
            'handoff_requested' => $profile['handoff_requested'],
            'restored_session' => $profile['restored_session'],
            'conversation_restarted' => $profile['conversation_restarted'],
            'visitor_profile' => $profile,
        ];
    }

    /**
     * Append a deterministic qualification question when eligible.
     * Does not mark asked — callers must call markAskedIfEmitted after persistence.
     *
     * @param  array<string, mixed>  $assessment
     */
    public function applyToAssistantReply(
        string $replyBody,
        string $replyType,
        array $assessment,
        ?Lead $lead = null,
        ?Message $assistantMessage = null,
    ): string {
        $question = trim((string) ($assessment['next_question'] ?? ''));
        $field = $assessment['next_field'] ?? null;

        if ($question === '' || $field === null) {
            return $replyBody;
        }

        // Hard guard: never re-ask a confirmed profile field (e.g. name already known).
        $known = is_array($assessment['known_fields'] ?? null)
            ? $assessment['known_fields']
            : $this->knownFields($lead);
        if (in_array((string) $field, $known, true)) {
            return $replyBody;
        }

        if ($field === 'full_name' && filled($assessment['resolved_visitor_name'] ?? null)) {
            return $replyBody;
        }

        $skipTypes = config('leads.progressive.skip_question_on_reply_types', [
            'clarification',
            'conversational_intent',
            'provider_unavailable',
        ]);

        if (in_array($replyType, $skipTypes, true)) {
            return $replyBody;
        }

        $body = rtrim($replyBody);

        if ($this->replyContainsQuestion($body, $question)) {
            return $body;
        }

        return $body."\n\n".$question;
    }

    /**
     * Mark asked only when the exact question text is present in the persisted reply.
     */
    public function markAskedIfEmitted(?Lead $lead, ?string $field, ?string $question, string $persistedBody, ?Message $assistantMessage = null): void
    {
        if ($lead === null || $field === null || $question === null || trim($question) === '') {
            return;
        }

        if (! $this->replyContainsQuestion($persistedBody, $question)) {
            return;
        }

        $this->markFieldAsked($lead, $field, $question, $assistantMessage);
    }

    /**
     * Compatibility assessment shape used by WidgetContactCaptureHelper / ConversationService.
     *
     * @param  array<string, mixed>  $context
     * @return array{active: bool, next_field: ?string, next_question: ?string}
     */
    public function assessCompat(Conversation $conversation, array $context, ?KnowledgeQueryUnderstanding $understanding = null): array
    {
        $conversation->loadMissing(['tenant', 'lead']);
        $tenant = $conversation->tenant;
        if (! $tenant instanceof Tenant || ! $this->isEnabled($tenant)) {
            return ['active' => false, 'next_field' => null, 'next_question' => null];
        }

        $lead = $conversation->lead;
        $known = $this->knownFields($lead);
        $missing = $this->missingFields($tenant, $known);

        $activated = $this->isActivated($lead)
            || $this->shouldActivate(
                $tenant,
                $conversation,
                (string) ($context['latest_visitor_message'] ?? ''),
                $understanding,
                [],
                ['knowledge_answered' => ! empty($context['knowledge_answered'])],
                $lead,
            );

        if (! $activated) {
            return ['active' => false, 'next_field' => null, 'next_question' => null];
        }

        $next = $this->selectNextField($tenant, $lead, $conversation, $missing);
        if ($next === null) {
            return ['active' => false, 'next_field' => null, 'next_question' => null];
        }

        $style = $understanding?->languageStyle ?? 'english';

        return [
            'active' => true,
            'next_field' => $next,
            'next_question' => $this->questionForField($next, $style),
        ];
    }

    public function questionForField(string $field, string $languageStyle = 'english'): string
    {
        $roman = $languageStyle === 'roman_hindi';

        return match ($field) {
            'full_name' => $roman ? 'Aapka naam kya hai?' : 'May I know your name?',
            'mobile' => $roman
                ? 'Counsellor aapse kis mobile number par contact kare?'
                : 'What mobile number can our team use to contact you?',
            'location' => $roman ? 'Aap kis city se hain?' : 'Which city are you currently located in?',
            'class_12_passing_year' => $roman
                ? 'Aapne 12th kis year mein pass kiya tha?'
                : 'In which year did you pass your 12th class?',
            'class_12_subjects' => $roman
                ? '12th mein aapke subjects kya the? (jaise PCB, PCM)'
                : 'What subjects did you take in 12th class? (for example PCB or PCM)',
            'interested_entity' => $roman
                ? 'Aap kis course ya service mein interested hain?'
                : 'Which course or service are you interested in?',
            'preferred_contact_time' => $roman
                ? 'Aapke liye call ka preferred time kya hai?'
                : 'What is your preferred time for a call?',
            'email' => $roman
                ? 'Aapka email address kya hai? (optional)'
                : 'What email address can we use if needed?',
            'start_timeline' => $roman
                ? 'Aap kab shuru karna chahte hain?'
                : 'When are you looking to get started?',
            default => $roman ? 'Aapka naam kya hai?' : 'May I know your name?',
        };
    }

    private function invalidMobileQuestion(string $languageStyle): string
    {
        return $languageStyle === 'roman_hindi'
            ? 'Yeh number valid nahi lag raha. Please sahi mobile number share karein.'
            : 'That does not look like a valid mobile number. Please share a valid contact number.';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function shouldActivate(
        Tenant $tenant,
        Conversation $conversation,
        string $visitorMessage,
        ?KnowledgeQueryUnderstanding $understanding,
        array $extracted,
        array $options,
        ?Lead $lead,
    ): bool {
        if ($this->isActivated($lead)) {
            return true;
        }

        if (! empty($options['force_activate']) || ! empty($options['human_request'])) {
            return (bool) config('leads.progressive.activate_on_human_request', true);
        }

        if (! empty($extracted['full_name']) || ! empty($extracted['mobile']) || ! empty($extracted['email'])) {
            return true;
        }

        if ($understanding?->resolvedEntity) {
            return true;
        }

        $substantiveIntents = array_intersect(
            $understanding?->intents ?? [],
            ['fee', 'eligibility', 'admission', 'duration', 'documents', 'location', 'centre', 'overview', 'intake', 'book_purchase', 'book_price'],
        );
        if ($substantiveIntents !== []) {
            return true;
        }

        if (! empty($options['knowledge_answered']) && config('leads.progressive.activate_after_knowledge_answer', true)) {
            return true;
        }

        if (! empty($extracted['programme_interest']) || ! empty($extracted['service_interest'])) {
            return true;
        }

        $threshold = (int) config('leads.progressive.activation_visitor_messages', 1);
        $visitorCount = $conversation->messages()->where('role', MessageRole::Visitor->value)->count();

        return $visitorCount >= $threshold
            && $this->chatExtractionLooksEngaged($visitorMessage);
    }

    private function chatExtractionLooksEngaged(string $message): bool
    {
        $lower = mb_strtolower($message);

        return (bool) preg_match(
            '/\b(fee|fees|admission|eligibility|brochure|course|apply|registration|duration|documents|counsellor|counselor)\b/u',
            $lower,
        );
    }

    /**
     * @return array{extracted: array<string, mixed>, rejected: array<string, mixed>}
     */
    private function extractFields(
        Tenant $tenant,
        Conversation $conversation,
        string $message,
        ?KnowledgeQueryUnderstanding $understanding,
    ): array {
        $extracted = [];
        $rejected = [];

        $lead = $conversation->lead;
        $nameMissing = $lead === null || $this->nameGuard->isWeakLeadName($lead->full_name);
        $nameWasAsked = $this->fieldWasAsked($lead, 'full_name');
        $allowBareName = $nameMissing || $nameWasAsked;

        $name = $this->nameGuard->extractFromMessage($message, $allowBareName);
        if ($name !== null) {
            $extracted['full_name'] = $name;
            $extracted['metadata']['field_provenance']['full_name'] = $this->provenance(
                $allowBareName && $this->nameGuard->extractBareNameOnlyReply($message) === $name
                    ? 'deterministic_bare_name_reply'
                    : 'deterministic_explicit',
                0.92,
                'visitor_declared',
            );
        }

        $mobile = $this->mobileNormalizer->extractFromMessage($message);
        if ($mobile['valid'] && $mobile['canonical'] !== null) {
            $extracted['mobile'] = $mobile['canonical'];
            $extracted['metadata']['field_provenance']['mobile'] = $this->provenance(
                'deterministic_pattern',
                0.95,
                'visitor_declared',
                ['display' => $mobile['raw'], 'masked' => $this->mobileNormalizer->mask($mobile['canonical'])],
            );
        } elseif ($mobile['rejection'] === 'invalid_format') {
            $rejected['mobile'] = true;
        }

        if (preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $message, $emailMatch)) {
            $email = $this->identity->normalizeEmail($emailMatch[0]);
            if ($email !== null) {
                $extracted['email'] = $email;
                $extracted['metadata']['field_provenance']['email'] = $this->provenance(
                    'deterministic_pattern',
                    0.95,
                    'visitor_declared',
                );
            }
        }

        $residence = $this->extractExplicitResidence($message);
        if ($residence !== null) {
            $extracted['location'] = $residence;
            $extracted['metadata']['city_state'] = $residence;
            $extracted['metadata']['location_provenance'] = 'visitor_declared_residence';
            $extracted['metadata']['field_provenance']['location'] = $this->provenance(
                'deterministic_explicit',
                0.9,
                'visitor_declared_residence',
            );
        } elseif ($understanding?->detectedLocation) {
            $city = $understanding->detectedLocation;
            $extracted['metadata']['requested_service_location'] = $city;
            $extracted['metadata']['location_provenance'] = 'requested_service_location';
            $extracted['metadata']['field_provenance']['requested_service_location'] = $this->provenance(
                'p4b_location_context',
                0.55,
                'requested_service_location',
            );
            // Do not set lead.location from availability questions alone.
        }

        $passingYear = $this->extractClass12PassingYear($message, $lead);
        if ($passingYear !== null) {
            $extracted['metadata']['class_12_passing_year'] = $passingYear;
            $extracted['metadata']['field_provenance']['class_12_passing_year'] = $this->provenance(
                'deterministic_explicit',
                0.9,
                'visitor_declared',
            );
        }

        $subjects = $this->extractClass12Subjects($message, $lead);
        if ($subjects !== null) {
            $extracted['metadata']['class_12_subjects'] = $subjects;
            $extracted['metadata']['field_provenance']['class_12_subjects'] = $this->provenance(
                'deterministic_explicit',
                0.88,
                'visitor_declared',
            );
        }

        if ($understanding?->resolvedEntity && ! $understanding->isAmbiguous()) {
            $extracted['programme_interest'] = $understanding->resolvedEntity;
            $extracted['service_interest'] = $understanding->resolvedEntity;
            $extracted['metadata']['field_provenance']['interested_entity'] = $this->provenance(
                'p4b_entity_context',
                max(0.7, (float) $understanding->entityConfidence),
                'p4b_entity_context',
            );
        } else {
            $knowledgeCtx = $this->knowledgeContext->get($conversation);
            $activeEntity = trim((string) ($knowledgeCtx['active_entity'] ?? ''));
            if ($activeEntity !== '') {
                $extracted['programme_interest'] = $activeEntity;
                $extracted['service_interest'] = $activeEntity;
                $extracted['metadata']['field_provenance']['interested_entity'] = $this->provenance(
                    'p4b_entity_context',
                    0.75,
                    'conversation_context',
                );
            }
        }

        if (preg_match('/\b(?:preferred\s+time|call\s+me\s+(?:at|after|before)|morning|evening|afternoon)\b/iu', $message, $timeMatch)) {
            $extracted['metadata']['preferred_contact_time'] = trim($timeMatch[0]);
            $extracted['metadata']['field_provenance']['preferred_contact_time'] = $this->provenance(
                'deterministic_pattern',
                0.7,
                'visitor_declared',
            );
        }

        if (preg_match('/\b(?:this year|next year|20[2-9]\d\s*(?:intake|session)?|urgent|asap|immediately)\b/iu', $message, $timelineMatch)) {
            $extracted['metadata']['timeline'] = trim($timelineMatch[0]);
            $extracted['metadata']['field_provenance']['start_timeline'] = $this->provenance(
                'deterministic_pattern',
                0.7,
                'visitor_declared',
            );
        }

        if (preg_match('/\b(?:talk to counsellor|talk to counselor|human help|call me|speak to (?:a )?counsellor|speak to (?:a )?counselor|want a counsellor|want a counselor)\b/iu', $message)) {
            $extracted['requested_human_contact'] = true;
        }

        return compact('extracted', 'rejected');
    }

    private function extractExplicitResidence(string $message): ?string
    {
        $patterns = [
            '/\b(?:i am from|i\'m from|i live in|i am based in|i\'m based in|my city is|based in|located in)\s+([A-Za-z\p{L}][\p{L}\s\'.-]{1,40}?)(?:[.,;]|$)/iu',
            '/\b(?:main|mein)\s+([A-Za-z\p{L}][\p{L}\s\'.-]{1,40}?)\s+se\s+(?:hoon|hun|hu|hoon)\b/iu',
            '/\b([A-Za-z\p{L}][\p{L}\s\'.-]{1,40}?)\s+(?:mein|mai)\s+rehta\s+(?:hoon|hun|hu)\b/iu',
            '/\bmera\s+city\s+([A-Za-z\p{L}][\p{L}\s\'.-]{1,40}?)\s+hai\b/iu',
            '/\b([A-Za-z\p{L}][\p{L}]{2,40})\s+se\b(?!\s+(?:hoon|hun|fee|course))/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message, $matches)) {
                $city = trim($matches[1]);
                $city = trim($city, " \t\n\r\0\x0B'\".,;");
                if ($this->isPlausibleCityToken($city)) {
                    return $city;
                }
            }
        }

        return null;
    }

    private function isPlausibleCityToken(string $city): bool
    {
        $lower = mb_strtolower($city);
        $blocked = ['fee', 'course', 'yes', 'no', 'hai', 'the', 'and', 'mobile', 'name', 'student', 'visitor'];

        if (in_array($lower, $blocked, true) || mb_strlen($city) < 3 || preg_match('/\d/', $city)) {
            return false;
        }

        return (bool) preg_match('/^[\p{L}][\p{L}\s\'.-]{1,40}$/u', $city);
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function resolveLead(Tenant $tenant, Conversation $conversation, array $extracted, string $message): ?Lead
    {
        $conversation->loadMissing('lead');

        if ($conversation->lead !== null) {
            return $conversation->lead;
        }

        $matched = $this->identity->resolve(
            $tenant,
            $extracted['mobile'] ?? null,
            $extracted['email'] ?? null,
            $conversation,
        );

        if ($matched !== null) {
            $conflict = filled($matched->full_name)
                && ! $this->nameGuard->isWeakLeadName($matched->full_name)
                && ! empty($extracted['full_name'])
                && strcasecmp((string) $matched->full_name, (string) $extracted['full_name']) !== 0
                && $matched->conversation_id !== null
                && (int) $matched->conversation_id !== (int) $conversation->id;

            if (! $conflict) {
                if ($conversation->lead_id !== $matched->id) {
                    $this->identity->linkConversation($conversation, $matched);
                }

                return $matched->fresh() ?? $matched;
            }
        }

        if ($extracted === [] && ! $this->chatExtractionLooksEngaged($message)) {
            return null;
        }

        try {
            return $this->creation->create(
                $tenant,
                LeadSource::WidgetConversation,
                array_filter([
                    'conversation_id' => $conversation->id,
                    'full_name' => isset($extracted['full_name'])
                        ? $this->nameGuard->storedName($extracted['full_name'])
                        : null,
                    'mobile' => $extracted['mobile'] ?? null,
                    'email' => $extracted['email'] ?? null,
                    'location' => $extracted['location'] ?? null,
                    'programme_interest' => $extracted['programme_interest'] ?? null,
                    'service_interest' => $extracted['service_interest'] ?? null,
                    'metadata' => $extracted['metadata'] ?? null,
                    'enquiry_summary' => mb_substr(trim($message), 0, 500),
                ], static fn ($v) => $v !== null && $v !== ''),
                sourceReference: 'chat:'.$conversation->uuid,
            );
        } catch (\Throwable) {
            $conversation->refresh()->loadMissing('lead');

            return $conversation->lead;
        }
    }

    /**
     * @param  array<string, mixed>  $extracted
     * @param  array<string, mixed>  $options
     */
    private function mergeIntoLead(Lead $lead, array $extracted, ?Message $visitorMessage, array $options): Lead
    {
        $provenance = is_array($extracted['metadata']['field_provenance'] ?? null)
            ? $extracted['metadata']['field_provenance']
            : [];

        // Protect verified / admin names from weak overwrite (handled in metadataUpdate + nameGuard).
        $merged = $this->metadataUpdate->mergeExtractedData($lead, $extracted, [
            'enquiry_summary_append' => mb_substr(trim((string) ($visitorMessage?->body ?? '')), 0, 180),
            'source' => 'widget_chat_progressive',
        ]);

        $meta = is_array($merged->metadata) ? $merged->metadata : [];
        $pq = is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
        $fields = is_array($pq['fields'] ?? null) ? $pq['fields'] : [];

        foreach ($provenance as $field => $info) {
            if (! is_array($info)) {
                continue;
            }
            $existing = is_array($fields[$field] ?? null) ? $fields[$field] : [];
            $existingVerified = ! empty($existing['verified']) || ($existing['source_type'] ?? null) === 'admin_update';
            $incomingConfidence = (float) ($info['confidence'] ?? 0);
            $existingConfidence = (float) ($existing['confidence'] ?? 0);

            if ($existingVerified && $incomingConfidence < 0.99) {
                continue;
            }
            if ($existingConfidence > $incomingConfidence && ! empty($existing['value'])) {
                continue;
            }

            $fields[$field] = array_merge($existing, $info, [
                'source_message_id' => $visitorMessage?->id,
                'captured_at' => now()->toIso8601String(),
                'verified' => $incomingConfidence >= 0.9,
            ]);
        }

        $pq['fields'] = $fields;
        $meta[self::META_KEY] = $pq;
        $merged->metadata = $meta;
        $merged->save();

        return $merged->fresh() ?? $merged;
    }

    /**
     * @return list<string>
     */
    private function knownFields(?Lead $lead): array
    {
        if ($lead === null) {
            return [];
        }

        // Keep internal helpers consistent with VisitorProfileResolutionService.
        $tenant = $lead->tenant ?? Tenant::query()->find($lead->tenant_id);
        if ($tenant instanceof Tenant) {
            return $this->visitorProfile->resolve($tenant, $lead->conversation, $lead)['known_fields'];
        }

        $known = [];
        $meta = is_array($lead->metadata) ? $lead->metadata : [];

        if (! $this->nameGuard->isWeakLeadName($lead->full_name)) {
            $known[] = 'full_name';
        }
        if (filled($lead->mobile)) {
            $known[] = 'mobile';
        }
        if (filled($lead->email)) {
            $known[] = 'email';
        }
        if (filled($lead->location) || filled($meta['city_state'] ?? null)) {
            $prov = (string) ($meta['location_provenance'] ?? '');
            if (in_array($prov, ['visitor_declared_residence', 'browser_geolocation', ''], true)
                || filled($lead->location)) {
                if ($prov !== 'requested_service_location') {
                    $known[] = 'location';
                }
            }
        }
        if (filled($lead->programme_interest) || filled($lead->service_interest)) {
            $known[] = 'interested_entity';
        }
        if (filled($meta['preferred_contact_time'] ?? null)) {
            $known[] = 'preferred_contact_time';
        }
        if (filled($meta['timeline'] ?? null)) {
            $known[] = 'start_timeline';
        }
        if (filled($meta['class_12_passing_year'] ?? null)) {
            $known[] = 'class_12_passing_year';
        }
        if (filled($meta['class_12_subjects'] ?? null)) {
            $known[] = 'class_12_subjects';
        }

        return array_values(array_unique($known));
    }

    private function fieldWasAsked(?Lead $lead, string $field): bool
    {
        if ($lead === null) {
            return false;
        }
        $pq = $this->qualificationMeta($lead);
        $asked = is_array($pq['asked'][$field] ?? null) ? $pq['asked'][$field] : [];

        return ((int) ($asked['ask_count'] ?? 0)) > 0;
    }

    /**
     * @param  list<string>  $known
     * @return list<string>
     */
    private function missingFields(Tenant $tenant, array $known): array
    {
        $order = $this->fieldOrder($tenant);
        $missing = [];

        foreach ($order as $field) {
            if (! in_array($field, $known, true) && $this->fieldEnabled($tenant, $field)) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    /**
     * @param  list<string>  $missing
     */
    private function selectNextField(Tenant $tenant, ?Lead $lead, Conversation $conversation, array $missing): ?string
    {
        if ($missing === []) {
            return null;
        }

        $visitorTurns = $conversation->messages()->where('role', MessageRole::Visitor->value)->count();
        $reaskAfter = (int) config('leads.progressive.reask_after_visitor_turns', 2);
        $pq = $this->qualificationMeta($lead);

        foreach ($missing as $field) {
            $asked = is_array($pq['asked'][$field] ?? null) ? $pq['asked'][$field] : [];
            if (! empty($asked['declined'])) {
                continue;
            }

            $askCount = (int) ($asked['ask_count'] ?? 0);
            $lastTurn = (int) ($asked['last_asked_turn'] ?? 0);
            $inCooldown = $askCount > 0 && ($visitorTurns - $lastTurn) < $reaskAfter;

            // Required fields must never be skipped during cooldown — resume after factual interruptions.
            if ($inCooldown && ! $this->fieldIsRequired($tenant, $field)) {
                continue;
            }

            return $field;
        }

        return null;
    }

    private function markFieldAsked(Lead $lead, string $field, string $question, ?Message $assistantMessage): void
    {
        $lead = $lead->fresh() ?? $lead;
        $meta = is_array($lead->metadata) ? $lead->metadata : [];
        $pq = is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
        $asked = is_array($pq['asked'] ?? null) ? $pq['asked'] : [];
        $entry = is_array($asked[$field] ?? null) ? $asked[$field] : [];

        $entry['ask_count'] = (int) ($entry['ask_count'] ?? 0) + 1;
        $entry['last_asked_at'] = now()->toIso8601String();
        $entry['last_asked_turn'] = (int) ($lead->conversation?->messages()
            ->where('role', MessageRole::Visitor->value)
            ->count() ?? 0);
        $entry['question'] = $question;
        $entry['assistant_message_id'] = $assistantMessage?->id;
        $entry['answered'] = false;

        $asked[$field] = $entry;
        $pq['asked'] = $asked;
        $pq['last_asked_field'] = $field;
        $meta[self::META_KEY] = $pq;

        // Backward-compatible contact_asked_fields for legacy helpers.
        $legacy = is_array($meta['contact_asked_fields'] ?? null) ? $meta['contact_asked_fields'] : [];
        $legacyKey = match ($field) {
            'full_name' => 'contact_name',
            'mobile' => 'contact_mobile',
            'location' => 'contact_city_state',
            default => $field,
        };
        if (! in_array($legacyKey, $legacy, true)) {
            $legacy[] = $legacyKey;
        }
        $meta['contact_asked_fields'] = $legacy;

        $lead->metadata = $meta;
        $lead->save();
    }

    private function recordInvalidAttempt(Lead $lead, string $field, ?Message $visitorMessage): void
    {
        $meta = is_array($lead->metadata) ? $lead->metadata : [];
        $pq = is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
        $asked = is_array($pq['asked'] ?? null) ? $pq['asked'] : [];
        $entry = is_array($asked[$field] ?? null) ? $asked[$field] : [];
        $entry['invalid'] = true;
        $entry['last_invalid_at'] = now()->toIso8601String();
        $entry['last_invalid_message_id'] = $visitorMessage?->id;
        $asked[$field] = $entry;
        $pq['asked'] = $asked;
        $meta[self::META_KEY] = $pq;
        $lead->metadata = $meta;
        $lead->save();
    }

    private function markActivated(Lead $lead): void
    {
        $meta = is_array($lead->metadata) ? $lead->metadata : [];
        $pq = is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
        if (! empty($pq['activated'])) {
            return;
        }
        $pq['activated'] = true;
        $pq['activated_at'] = now()->toIso8601String();
        $meta[self::META_KEY] = $pq;
        $lead->metadata = $meta;
        $lead->save();
    }

    private function isActivated(?Lead $lead): bool
    {
        if ($lead === null) {
            return false;
        }
        $pq = $this->qualificationMeta($lead);

        return ! empty($pq['activated']);
    }

    private function markContactReady(Lead $lead): void
    {
        $meta = is_array($lead->metadata) ? $lead->metadata : [];
        $pq = is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
        if (! empty($pq['contact_ready'])) {
            return;
        }
        $pq['contact_ready'] = true;
        $pq['contact_ready_at'] = now()->toIso8601String();
        $meta[self::META_KEY] = $pq;
        $lead->metadata = $meta;

        if ($lead->qualification_status === null
            || $lead->qualification_status === LeadQualificationStatus::NotReviewed
        ) {
            $lead->qualification_status = LeadQualificationStatus::Potential;
        }

        $lead->save();
    }

    /**
     * @param  list<string>  $known
     */
    private function isContactReady(Tenant $tenant, array $known): bool
    {
        foreach ($this->contactReadyFields($tenant) as $field) {
            if (! in_array($field, $known, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function fieldOrder(Tenant $tenant): array
    {
        $settingsOrder = $tenant->settings?->metadata['progressive_qualification']['field_order'] ?? null;
        if (is_array($settingsOrder) && $settingsOrder !== []) {
            return array_values(array_map('strval', $settingsOrder));
        }

        return array_values(config('leads.progressive.field_order', [
            'full_name', 'mobile', 'location', 'class_12_passing_year', 'class_12_subjects',
            'interested_entity', 'preferred_contact_time', 'email', 'start_timeline',
        ]));
    }

    private function fieldEnabled(Tenant $tenant, string $field): bool
    {
        $cfg = $this->progressiveConfig($tenant);
        $disabled = array_map('strval', (array) ($cfg['disabled_fields'] ?? []));
        if (in_array($field, $disabled, true)) {
            return false;
        }

        $requiredFields = $this->requiredFields($tenant);
        $optionalFields = array_map('strval', (array) ($cfg['optional_fields'] ?? config('leads.progressive.optional_fields', [])));

        $requiredMap = [
            'email' => (bool) ($cfg['email_required'] ?? config('leads.progressive.email_required', false)),
            'preferred_contact_time' => (bool) ($cfg['preferred_contact_time_required'] ?? config('leads.progressive.preferred_contact_time_required', false)),
            'location' => (bool) ($cfg['location_required'] ?? config('leads.progressive.location_required', false)),
            'interested_entity' => (bool) ($cfg['interested_entity_required'] ?? config('leads.progressive.interested_entity_required', false)),
            'start_timeline' => (bool) ($cfg['start_timeline_required'] ?? config('leads.progressive.start_timeline_required', false)),
        ];

        $always = ['full_name', 'mobile'];
        if (in_array($field, $always, true) || in_array($field, $requiredFields, true)) {
            return true;
        }

        if (array_key_exists($field, $requiredMap)) {
            if (in_array($field, $optionalFields, true) || $requiredMap[$field]) {
                return true;
            }
        }

        return in_array($field, $optionalFields, true)
            || in_array($field, config('leads.progressive.optional_fields', []), true)
            || in_array($field, config('leads.progressive.required_fields', []), true);
    }

    /**
     * @return list<string>
     */
    private function contactReadyFields(Tenant $tenant): array
    {
        $cfg = $this->progressiveConfig($tenant);
        if (is_array($cfg['contact_ready_fields'] ?? null) && $cfg['contact_ready_fields'] !== []) {
            return $this->withEducationClass12Fields(array_values(array_map('strval', $cfg['contact_ready_fields'])));
        }

        // When bulk import / required fields include location/course, treat them as contact-ready too.
        $required = $this->requiredFields($tenant);
        if ($required !== []) {
            return $required;
        }

        $fields = config('leads.progressive.contact_ready_fields', ['full_name', 'mobile']);
        if (config('leads.progressive.email_required', false)) {
            $fields[] = 'email';
        }
        if (config('leads.progressive.preferred_contact_time_required', false)) {
            $fields[] = 'preferred_contact_time';
        }

        return $this->withEducationClass12Fields(array_values(array_unique($fields)));
    }

    /**
     * @return list<string>
     */
    private function requiredFields(Tenant $tenant): array
    {
        $cfg = $this->progressiveConfig($tenant);
        if (is_array($cfg['required_fields'] ?? null) && $cfg['required_fields'] !== []) {
            return $this->withEducationClass12Fields(array_values(array_map('strval', $cfg['required_fields'])));
        }

        return $this->withEducationClass12Fields(array_values(array_map(
            'strval',
            (array) config('leads.progressive.required_fields', ['full_name', 'mobile']),
        )));
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function withEducationClass12Fields(array $fields): array
    {
        $fields = array_values(array_unique(array_map('strval', $fields)));

        if (in_array('location', $fields, true)
            && in_array('interested_entity', $fields, true)
            && ! in_array('class_12_passing_year', $fields, true)
            && ! in_array('class_12_subjects', $fields, true)
        ) {
            $insertAt = array_search('location', $fields, true);
            $insertAt = $insertAt === false ? count($fields) : $insertAt + 1;
            array_splice($fields, $insertAt, 0, ['class_12_passing_year', 'class_12_subjects']);
        }

        return $fields;
    }

    private function fieldIsRequired(Tenant $tenant, string $field): bool
    {
        return in_array($field, $this->requiredFields($tenant), true)
            || in_array($field, ['full_name', 'mobile'], true);
    }

    /**
     * Resolve progressive config, including legacy bulk-import `lead_required_fields`.
     *
     * @return array<string, mixed>
     */
    private function progressiveConfig(Tenant $tenant): array
    {
        $metadata = is_array($tenant->settings?->metadata) ? $tenant->settings->metadata : [];
        $cfg = is_array($metadata['progressive_qualification'] ?? null)
            ? $metadata['progressive_qualification']
            : [];

        $hasExplicitRequired = is_array($cfg['required_fields'] ?? null) && $cfg['required_fields'] !== [];
        if (! $hasExplicitRequired) {
            $mapped = $this->mapLeadRequiredFields($metadata['lead_required_fields'] ?? null);
            if ($mapped !== []) {
                $cfg['required_fields'] = $mapped;
                if (! is_array($cfg['contact_ready_fields'] ?? null) || $cfg['contact_ready_fields'] === []) {
                    $cfg['contact_ready_fields'] = $mapped;
                }
                foreach (['location', 'interested_entity', 'class_12_passing_year', 'class_12_subjects'] as $field) {
                    if (in_array($field, $mapped, true)) {
                        $cfg[$field.'_required'] = true;
                    }
                }
            }
        }

        return $cfg;
    }

    /**
     * @return list<string>
     */
    private function mapLeadRequiredFields(mixed $raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $parts = preg_split('/[|,]+/', $raw) ?: [];
        } else {
            return [];
        }

        $map = [
            'name' => 'full_name',
            'full_name' => 'full_name',
            'fullname' => 'full_name',
            'mobile' => 'mobile',
            'phone' => 'mobile',
            'city' => 'location',
            'location' => 'location',
            'course' => 'interested_entity',
            'interested_entity' => 'interested_entity',
            'programme' => 'interested_entity',
            'email' => 'email',
            'preferred_contact_time' => 'preferred_contact_time',
            'start_timeline' => 'start_timeline',
            'passing_year' => 'class_12_passing_year',
            'class_12_passing_year' => 'class_12_passing_year',
            '12th_year' => 'class_12_passing_year',
            'year' => 'class_12_passing_year',
            'subjects' => 'class_12_subjects',
            'class_12_subjects' => 'class_12_subjects',
            '12th_subjects' => 'class_12_subjects',
            'subject' => 'class_12_subjects',
        ];

        $out = [];
        foreach ($parts as $part) {
            $key = strtolower(trim((string) $part));
            if ($key === '' || ! isset($map[$key])) {
                continue;
            }
            $out[] = $map[$key];
        }

        $out = array_values(array_unique($out));

        // Education counselling flows that require city + course also collect 12th year/subjects.
        if (in_array('location', $out, true)
            && in_array('interested_entity', $out, true)
            && ! in_array('class_12_passing_year', $out, true)
            && ! in_array('class_12_subjects', $out, true)
        ) {
            $insertAt = array_search('location', $out, true);
            $insertAt = $insertAt === false ? count($out) : $insertAt + 1;
            array_splice($out, $insertAt, 0, ['class_12_passing_year', 'class_12_subjects']);
        }

        return $out;
    }

    private function extractClass12PassingYear(string $message, ?Lead $lead): ?string
    {
        $message = trim($message);
        if ($message === '') {
            return null;
        }

        if (preg_match('/\b(?:pass(?:ed)?|passing|12th|class\s*12|intermediate|hs)\b.{0,24}\b((?:19|20)\d{2})\b/iu', $message, $m)) {
            return $m[1];
        }

        if (preg_match('/\b((?:19|20)\d{2})\b.{0,24}\b(?:pass(?:ed)?|passing|12th|class\s*12)\b/iu', $message, $m)) {
            return $m[1];
        }

        // Bare year reply when that field was just asked.
        if ($this->fieldWasAsked($lead, 'class_12_passing_year')
            && preg_match('/^\s*((?:19|20)\d{2})\s*$/u', $message, $m)
        ) {
            $year = (int) $m[1];
            $now = (int) date('Y');
            if ($year >= 1990 && $year <= ($now + 1)) {
                return $m[1];
            }
        }

        return null;
    }

    private function extractClass12Subjects(string $message, ?Lead $lead): ?string
    {
        $message = trim($message);
        if ($message === '') {
            return null;
        }

        $lower = mb_strtolower($message);
        $known = [
            'pcb' => 'PCB',
            'pcm' => 'PCM',
            'pcmb' => 'PCMB',
            'arts' => 'Arts',
            'commerce' => 'Commerce',
            'science' => 'Science',
        ];

        foreach ($known as $needle => $label) {
            if (preg_match('/\b'.preg_quote($needle, '/').'\b/u', $lower)) {
                return $label;
            }
        }

        if (preg_match('/\b(?:subjects?|stream)\b[:\s-]+([a-zA-Z][a-zA-Z\s,&\/]{1,40})/iu', $message, $m)) {
            return trim($m[1]);
        }

        // Short subject-only reply only when that field was asked.
        if ($this->fieldWasAsked($lead, 'class_12_subjects')
            && preg_match('/^\s*([A-Za-z][A-Za-z\s,&\/]{1,40})\s*$/u', $message, $m)
            && ! preg_match('/\b(fee|fees|course|admission|buy|book|live|from|in|year|pass)\b/iu', $message)
        ) {
            $candidate = trim($m[1]);
            if (str_word_count($candidate) <= 6) {
                return $candidate;
            }
        }

        return null;
    }

    private function locationSource(?Lead $lead): ?string
    {
        if ($lead === null) {
            return null;
        }

        $meta = is_array($lead->metadata) ? $lead->metadata : [];
        $source = trim((string) ($meta['location_source'] ?? $meta['location_provenance'] ?? ''));
        if ($source !== '') {
            return $source;
        }

        return filled($lead->location) || filled($meta['city_state'] ?? null) ? 'lead_profile' : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function qualificationMeta(?Lead $lead): array
    {
        if ($lead === null) {
            return [];
        }
        $meta = is_array($lead->metadata) ? $lead->metadata : [];

        return is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function provenance(string $method, float $confidence, string $sourceType, array $extra = []): array
    {
        return array_merge([
            'extraction_method' => $method,
            'confidence' => $confidence,
            'source_type' => $sourceType,
        ], $extra);
    }

    private function replyContainsQuestion(string $body, string $question): bool
    {
        $normalize = static fn (string $text): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));

        return str_contains($normalize($body), $normalize($question));
    }

    private function inferLanguageStyle(string $message): string
    {
        $tokens = preg_split('/\s+/u', mb_strtolower($message)) ?: [];
        $hinglish = ['mujhe', 'mera', 'naam', 'hai', 'hoon', 'kya', 'karna', 'krna', 'mai', 'mein', 'se'];
        $hits = count(array_intersect($tokens, $hinglish));

        return ($hits >= 2) ? 'roman_hindi' : 'english';
    }

    /**
     * @return array{
     *     active: bool,
     *     activated: bool,
     *     next_field: ?string,
     *     next_question: ?string,
     *     lead: ?Lead,
     *     extracted: array<string, mixed>,
     *     rejected: array<string, mixed>,
     *     known_fields: list<string>,
     *     missing_fields: list<string>,
     *     contact_ready: bool,
     *     invalid_mobile: bool
     * }
     */
    private function resultSkeleton(): array
    {
        return [
            'active' => false,
            'activated' => false,
            'next_field' => null,
            'next_question' => null,
            'lead' => null,
            'extracted' => [],
            'rejected' => [],
            'known_fields' => [],
            'missing_fields' => [],
            'contact_ready' => false,
            'invalid_mobile' => false,
            'location_already_present' => false,
            'location_source' => null,
            'lead_complete' => false,
            'resolved_visitor_name' => null,
            'name_source' => null,
            'resolved_mobile' => null,
            'mobile_source' => null,
            'resolved_city' => null,
            'city_source' => null,
            'next_missing_required_field' => null,
            'handoff_eligible' => false,
            'handoff_requested' => false,
            'restored_session' => false,
            'conversation_restarted' => false,
            'visitor_profile' => null,
        ];
    }
}
