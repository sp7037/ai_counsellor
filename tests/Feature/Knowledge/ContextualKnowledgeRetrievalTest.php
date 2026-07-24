<?php

namespace Tests\Feature\Knowledge;

use App\Enums\Conversations\MessageRole;
use App\Models\KnowledgeAlias;
use App\Models\Message;
use App\Services\Knowledge\ConversationKnowledgeContextService;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Knowledge\PublishedKnowledgeSearchService;
use App\Services\Tenancy\TenantContext;
use App\Services\Widget\HandoffPromotionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P4B contextual retrieval, aliases, staged fallback, and handoff counting.
 * Course/city names appear only as fixture data.
 */
class ContextualKnowledgeRetrievalTest extends TestCase
{
    use RefreshDatabase;

    private function publishFaq($tenant, $owner, string $title, string $body): object
    {
        $this->withTenantContext($owner, $tenant);
        $service = app(KnowledgeItemService::class);
        $item = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => $title,
            'body' => $body,
        ], $owner);
        $published = $service->publish($item, $owner);
        app(TenantContext::class)->clear();

        return $published;
    }

    private function alias($tenant, string $canonical, string $alias, ?int $itemId = null, ?int $siteId = null, string $status = 'active'): KnowledgeAlias
    {
        return app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => $canonical,
            'alias' => $alias,
            'knowledge_item_id' => $itemId,
            'tenant_site_id' => $siteId,
            'status' => $status,
            'priority' => 100,
        ]);
    }

    public function test_greeting_still_uses_conversational_intent_without_knowledge_fallback(): void
    {
        ['key' => $key] = $this->createWidgetReadyTenant();
        $token = $this->widgetSessionToken($key);

        $response = $this->postJson('/widget/v1/messages', [
            'body' => 'Hi',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $this->assertSame('conversational_intent', $response->json('reply.metadata.type')
            ?? data_get(Message::query()->where('uuid', $response->json('reply.uuid'))->first()?->metadata, 'type'));
        $this->assertStringNotContainsStringIgnoringCase('enquiry form', (string) $response->json('reply.body'));
        $this->assertDatabaseCount('ai_runs', 0);
    }

    public function test_exact_fee_query_retrieves_aliased_course_fee(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->publishFaq($tenant, $owner, 'What is the Alpha Care fee?', 'The Alpha Care fee is INR 21500 total.');
        $this->alias($tenant, 'Alpha Care', 'cms ed');

        $results = app(PublishedKnowledgeSearchService::class)
            ->searchPublished($tenant, 'Cms ed fee', 5);

        $this->assertNotEmpty($results);
        $this->assertStringContainsString('21500', (string) ($results[0]['excerpt'] ?? ''));
    }

    public function test_roman_hindi_course_interest_resolves_alias_without_contact_dump(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'What is the Community Health Certificate (CCH) fee?', 'The CCH fee is INR 10900.');
        $this->alias($tenant, 'CCH', 'cch');

        $token = $this->widgetSessionToken($key);
        $response = $this->postJson('/widget/v1/messages', [
            'body' => 'Mujhe cch krna h',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $body = (string) $response->json('reply.body');
        $this->assertStringNotContainsStringIgnoringCase('whatsapp', $body);
        $this->assertStringNotContainsStringIgnoringCase('enquiry form', $body);
        $this->assertTrue(
            str_contains(strtolower($body), '10900')
            || str_contains(strtolower($body), 'cch')
            || str_contains(strtolower($body), 'community health'),
            'Expected course-aware reply, got: '.$body,
        );
    }

    public function test_unknown_abbreviation_asks_for_full_course_name(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $token = $this->widgetSessionToken($key);

        $response = $this->postJson('/widget/v1/messages', [
            'body' => 'Mujhe xyz krna h',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $body = strtolower((string) $response->json('reply.body'));
        $this->assertTrue(
            str_contains($body, 'full course')
            || str_contains($body, 'abbreviation')
            || str_contains($body, 'poora course')
            || str_contains($body, 'programme'),
        );
        $this->assertStringNotContainsString('whatsapp', $body);
        $this->assertDatabaseMissing('messages', [
            'metadata' => json_encode(['type' => 'knowledge_fallback']),
        ]);
    }

    public function test_contextual_fee_follow_up_uses_active_course(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->publishFaq($tenant, $owner, 'What is the CCH fee?', 'The CCH fee is INR 10900.');
        $this->publishFaq($tenant, $owner, 'What is the Alpha Care fee?', 'The Alpha Care fee is INR 21500.');
        $this->alias($tenant, 'CCH', 'cch');

        $conversation = $this->createTestConversation($tenant);
        app(ConversationKnowledgeContextService::class)->rememberSuccessfulEntity(
            $conversation,
            'CCH',
            null,
            null,
            'overview',
            'CCH',
            true,
        );

        $bundle = app(PublishedKnowledgeSearchService::class)
            ->searchWithUnderstanding($tenant, 'Kya fee hai?', 5, null, $conversation->fresh());

        $this->assertSame('CCH', $bundle['understanding']->resolvedEntity);
        $this->assertNotEmpty($bundle['items']);
        $this->assertStringContainsString('10900', (string) ($bundle['items'][0]['excerpt'] ?? ''));
        $this->assertStringNotContainsString('21500', (string) ($bundle['items'][0]['excerpt'] ?? ''));
    }

    public function test_english_contextual_duration_follow_up(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->publishFaq(
            $tenant,
            $owner,
            'What is the duration of Nursing Assistant course?',
            'Nursing Assistant duration is 6 months.',
        );
        $this->alias($tenant, 'Nursing Assistant', 'nursing assistant');

        $conversation = $this->createTestConversation($tenant);
        app(ConversationKnowledgeContextService::class)->rememberSuccessfulEntity(
            $conversation,
            'Nursing Assistant',
            null,
            null,
            'overview',
            'Nursing Assistant',
            true,
        );

        $bundle = app(PublishedKnowledgeSearchService::class)
            ->searchWithUnderstanding($tenant, 'What is the duration?', 5, null, $conversation->fresh());

        $this->assertNotEmpty($bundle['items']);
        $this->assertStringContainsString('6 months', (string) ($bundle['items'][0]['excerpt'] ?? ''));
    }

    public function test_long_multi_intent_query_retrieves_available_facts(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->publishFaq($tenant, $owner, 'What is the Alpha Care fee?', 'Alpha Care fee is INR 21500.');
        $this->publishFaq($tenant, $owner, 'How do I apply for Alpha Care?', 'Apply online and pay registration fee.');
        $this->publishFaq($tenant, $owner, 'Is Alpha Care available online?', 'Alpha Care study mode is online learning with remote support.');
        $this->alias($tenant, 'Alpha Care', 'cms ed');

        $long = 'I would like to know more about CMS ED COURSE INCLUDES COURSE Fee And admission process and also college address in Riverdale';
        $this->assertGreaterThan(120, mb_strlen($long));

        $bundle = app(PublishedKnowledgeSearchService::class)
            ->searchWithUnderstanding($tenant, $long, 10);

        $this->assertNotEmpty($bundle['items'], 'Expected multi-intent retrieval hits');
        $excerpts = collect($bundle['items'])->pluck('excerpt')->implode(' ');
        $this->assertStringContainsString('21500', $excerpts);
        $this->assertTrue(
            str_contains(strtolower($excerpts), 'apply')
            || str_contains(strtolower($excerpts), 'registration')
            || str_contains(strtolower($excerpts), 'online'),
        );
    }

    public function test_partial_answer_keeps_verified_parts_without_contact_block(): void
    {
        $composer = app(\App\Services\Knowledge\KnowledgeEvidenceComposer::class);
        $reply = $composer->composePartialAnswer(
            [
                'fee' => 'Fee is INR 21500.',
                'admission' => 'Apply online with registration.',
            ],
            ['location', 'centre'],
            'Alpha Care',
            'Riverdale',
            'english',
        );

        $this->assertStringContainsString('21500', $reply);
        $this->assertStringContainsString('Apply online', $reply);
        $this->assertStringContainsStringIgnoringCase('location', $reply);
        $this->assertStringNotContainsStringIgnoringCase('whatsapp', $reply);
        $this->assertStringNotContainsStringIgnoringCase('@', $reply);
    }

    public function test_location_with_active_course_online_only(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Is Alpha Care online?', 'Alpha Care study mode is online learning.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');

        $token = $this->widgetSessionToken($key);
        $sessionConversationId = \App\Models\WidgetSession::query()
            ->where('tenant_id', $tenant->id)
            ->value('conversation_id');
        $conversation = \App\Models\Conversation::query()->findOrFail($sessionConversationId);
        app(ConversationKnowledgeContextService::class)->rememberSuccessfulEntity(
            $conversation,
            'Alpha Care',
            null,
            null,
            'overview',
            'Alpha Care',
            true,
        );

        $response = $this->postJson('/widget/v1/messages', [
            'body' => 'Dhanbad mai available hai?',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $body = strtolower((string) $response->json('reply.body'));
        $this->assertStringContainsString('verified', $body);
        $this->assertTrue(
            str_contains($body, 'physical centre')
            || str_contains($body, 'centre listing')
            || str_contains($body, 'online'),
            'Unexpected reply: '.$body,
        );
        $this->assertStringNotContainsString('there is a centre in dhanbad', $body);
    }

    public function test_location_without_active_course_asks_which_course(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $token = $this->widgetSessionToken($key);

        $response = $this->postJson('/widget/v1/messages', [
            'body' => 'Dibrugarh hai?',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $body = strtolower((string) $response->json('reply.body'));
        $this->assertTrue(
            str_contains($body, 'which course')
            || str_contains($body, 'kaunsa course')
            || str_contains($body, 'clarify the course')
            || str_contains($body, 'course / programme')
            || str_contains($body, 'course ya programme')
            || str_contains($body, 'location check karne'),
            'Unexpected reply: '.$body,
        );
    }

    public function test_first_retrieval_miss_is_clarification_not_contact_dump(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        config([
            'widget.knowledge_fallback.email' => 'help@example.test',
            'widget.knowledge_fallback.whatsapp' => '+91-9000000000',
            'widget.knowledge_fallback.inquiry_form_url' => 'https://example.test/enquiry',
        ]);

        $token = $this->widgetSessionToken($key);
        $response = $this->postJson('/widget/v1/messages', [
            'body' => 'Fee, college place',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $body = strtolower((string) $response->json('reply.body'));
        $this->assertStringNotContainsString('help@example.test', $body);
        $this->assertStringNotContainsString('9000000000', $body);
        $this->assertStringNotContainsString('example.test/enquiry', $body);
    }

    public function test_handoff_counts_assistant_fallback_metadata_not_normal_answers(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant();
        $conversation = $this->createTestConversation($tenant);

        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => MessageRole::Assistant->value,
            'body' => 'Here is the verified fee.',
            'metadata' => ['type' => 'knowledge_answer'],
        ]);
        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => MessageRole::Assistant->value,
            'body' => 'Which course are you asking about?',
            'metadata' => ['type' => 'clarification'],
        ]);
        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => MessageRole::Assistant->value,
            'body' => 'I do not have verified details. Contact our team.',
            'metadata' => ['type' => 'knowledge_fallback'],
        ]);
        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => MessageRole::Assistant->value,
            'body' => 'Still unavailable.',
            'metadata' => ['type' => 'provider_unavailable'],
        ]);

        $service = app(HandoffPromotionService::class);
        $this->assertSame(2, $service->repeatedFallbackCount($conversation->fresh()));
    }

    public function test_tenant_alias_isolation_and_disabled_alias(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();

        $this->publishFaq($tenantA, $ownerA, 'Tenant A secret fee', 'Tenant A fee is INR 111.');
        $this->publishFaq($tenantB, $ownerB, 'Tenant B secret fee', 'Tenant B fee is INR 999.');
        $this->alias($tenantA, 'Secret Course', 'zzcourse');
        $this->alias($tenantB, 'Other Course', 'zzcourse');

        $resolver = app(KnowledgeAliasResolver::class);
        $a = $resolver->resolve($tenantA, 'zzcourse fee');
        $b = $resolver->resolve($tenantB, 'zzcourse fee');
        $this->assertSame('Secret Course', $a['hits'][0]['canonical_label'] ?? null);
        $this->assertSame('Other Course', $b['hits'][0]['canonical_label'] ?? null);

        $disabled = $this->alias($tenantA, 'Disabled Course', 'disabledalias', null, null, KnowledgeAlias::STATUS_DISABLED);
        $this->assertSame('disabled', $disabled->status);
        $none = $resolver->resolve($tenantA, 'disabledalias');
        $this->assertSame('none', $none['status']);
    }

    public function test_ambiguous_alias_triggers_clarification_status(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->alias($tenant, 'Course One', 'shared');
        $this->alias($tenant, 'Course Two', 'shared');

        $result = app(KnowledgeAliasResolver::class)->resolve($tenant, 'shared');
        $this->assertSame('ambiguous', $result['status']);
    }

    public function test_conversation_context_does_not_cross_tenants(): void
    {
        ['tenant' => $tenantA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB] = $this->createWidgetReadyTenant();
        $conversationA = $this->createTestConversation($tenantA);
        $conversationB = $this->createTestConversation($tenantB);

        app(ConversationKnowledgeContextService::class)->rememberSuccessfulEntity(
            $conversationA,
            'Private Course',
            null,
            null,
            'fee',
            'Private Course',
            true,
        );

        $ctxB = app(ConversationKnowledgeContextService::class)->get($conversationB);
        $this->assertNull($ctxB['active_entity']);
    }
}
