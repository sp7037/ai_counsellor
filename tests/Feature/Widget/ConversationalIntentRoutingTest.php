<?php

namespace Tests\Feature\Widget;

use App\Contracts\Knowledge\KnowledgeRetrievalContract;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Services\AI\AiConversationOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class ConversationalIntentRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_greeting_variants_receive_brief_configured_responses_without_ai_runs(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();
        $tenant->settings()->update(['assistant_name' => 'Aster']);
        $token = $this->widgetSessionToken($key);

        foreach ([
            'hi',
            'hello',
            'hey',
            'HI',
            'Hi!',
            'hello there',
            'good morning',
            'good afternoon',
            'good evening',
            'namaste',
            'salaam',
            'assalamualaikum',
            'assalamu alaikum',
        ] as $message) {
            $response = $this->sendWidgetMessage($token, $message);
            $reply = (string) $response->json('reply.body');

            $this->assertStringContainsString('Aster', $reply);
            $this->assertStringContainsStringIgnoringCase('how can I help', $reply);
            $this->assertStringNotContainsStringIgnoringCase('verified details', $reply);
            $this->assertFalse((bool) $response->json('handoff_prominent'));
        }

        $this->assertSame(0, AiRun::withoutGlobalScopes()->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_acknowledgements_closings_and_help_receive_deterministic_responses(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();
        $site = $tenant->sites()->where('is_default', true)->firstOrFail();
        $site->update(['name' => 'North Campus']);
        $token = $this->widgetSessionToken($key);

        foreach (['thanks', 'thank you', 'okay', 'ok', 'got it'] as $message) {
            $reply = (string) $this->sendWidgetMessage($token, $message)->json('reply.body');
            $this->assertStringContainsStringIgnoringCase("you're welcome", $reply);
        }

        foreach (['bye', 'goodbye', 'see you', 'good night'] as $message) {
            $reply = (string) $this->sendWidgetMessage($token, $message)->json('reply.body');
            $this->assertStringContainsStringIgnoringCase('goodbye', $reply);
        }

        foreach (['help', 'what can you help me with?'] as $message) {
            $reply = (string) $this->sendWidgetMessage($token, $message)->json('reply.body');
            $this->assertStringContainsString('North Campus', $reply);
            $this->assertStringContainsStringIgnoringCase('verified information', $reply);
        }

        $this->assertSame(0, AiRun::withoutGlobalScopes()->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_identity_is_tenant_and_site_aware_without_cross_tenant_branding(): void
    {
        ['tenant' => $tenantA, 'key' => $keyA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'key' => $keyB] = $this->createWidgetReadyTenant();
        $tenantA->settings()->update(['assistant_name' => 'Aster A', 'display_name' => 'Tenant A Display']);
        $tenantB->settings()->update(['assistant_name' => 'Beacon B', 'display_name' => 'Tenant B Display']);
        $tenantA->sites()->where('is_default', true)->firstOrFail()->update(['name' => 'Site A']);
        $tenantB->sites()->where('is_default', true)->firstOrFail()->update(['name' => 'Site B']);

        $replyA = (string) $this->sendWidgetMessage($this->widgetSessionToken($keyA), 'Who are you?')->json('reply.body');
        $replyB = (string) $this->sendWidgetMessage($this->widgetSessionToken($keyB), 'Who are you?')->json('reply.body');

        $this->assertStringContainsString('Aster A', $replyA);
        $this->assertStringContainsString('Site A', $replyA);
        $this->assertStringNotContainsString('Beacon B', $replyA);
        $this->assertStringNotContainsString('Site B', $replyA);
        $this->assertStringContainsString('Beacon B', $replyB);
        $this->assertStringContainsString('Site B', $replyB);
        $this->assertStringNotContainsString('Aster A', $replyB);
        $this->assertStringNotContainsString('Site A', $replyB);
    }

    public function test_missing_assistant_name_uses_safe_generic_identity(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();
        $tenant->settings()->update(['assistant_name' => null]);

        $reply = (string) $this->sendWidgetMessage($this->widgetSessionToken($key), 'hi')->json('reply.body');

        $this->assertStringContainsStringIgnoringCase('your admission counsellor', $reply);
        $this->assertStringNotContainsStringIgnoringCase('verified details', $reply);
    }

    public function test_pure_greeting_skips_knowledge_provider_lead_and_handoff_but_is_idempotently_recorded(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();
        $token = $this->widgetSessionToken($key);
        $requestId = (string) str()->uuid();

        $this->mock(KnowledgeRetrievalContract::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('searchPublished');
            $mock->shouldNotReceive('searchWithUnderstanding');
        });
        $this->mock(AiConversationOrchestrator::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('respond');
        });

        $first = $this->sendWidgetMessage($token, 'hi', $requestId);
        $second = $this->sendWidgetMessage($token, 'hi', $requestId);
        $conversation = Conversation::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();

        $this->assertSame($first->json('reply.uuid'), $second->json('reply.uuid'));
        $this->assertFalse((bool) $first->json('handoff_prominent'));
        $this->assertSame(1, Message::withoutGlobalScopes()->where('conversation_id', $conversation->id)->where('role', 'visitor')->count());
        $this->assertSame(1, Message::withoutGlobalScopes()->where('conversation_id', $conversation->id)->where('role', 'assistant')->count());
        $this->assertSame(1, Message::withoutGlobalScopes()->where('conversation_id', $conversation->id)->where('metadata->type', 'conversational_intent')->count());
        $this->assertSame(0, AiRun::withoutGlobalScopes()->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_greeting_or_acknowledgement_prefix_with_substantive_question_uses_factual_path(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();
        $token = $this->widgetSessionToken($key);

        $this->mock(KnowledgeRetrievalContract::class, function (MockInterface $mock) use ($tenant): void {
            $mock->shouldReceive('searchWithUnderstanding')
                ->times(3)
                ->withArgs(fn ($actualTenant, string $query): bool => $actualTenant->is($tenant)
                    && in_array($query, [
                        'Hi, what is the BNYS fee?',
                        'Hello, what documents are required?',
                        'Thanks, what is the admission deadline?',
                    ], true))
                ->andReturnUsing(function ($actualTenant, string $query) {
                    $understanding = app(\App\Services\Knowledge\QueryUnderstandingService::class)
                        ->understand($query);

                    return [
                        'items' => [],
                        'understanding' => $understanding,
                        'by_intent' => [],
                        'missing_intents' => $understanding->intents !== [] ? $understanding->intents : ['overview'],
                    ];
                });
            $mock->shouldReceive('searchPublished')->andReturn([]);
        });

        foreach ([
            'Hi, what is the BNYS fee?',
            'Hello, what documents are required?',
            'Thanks, what is the admission deadline?',
        ] as $message) {
            $response = $this->sendWidgetMessage($token, $message);
            $this->assertSame('assistant', $response->json('reply.role'));
        }

        $this->assertSame(3, AiRun::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, Message::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('metadata->type', 'conversational_intent')->count());
    }

    public function test_unknown_factual_provider_failure_still_uses_existing_safe_fallback(): void
    {
        ['key' => $key] = $this->createWidgetReadyTenant();

        $response = $this->sendWidgetMessage(
            $this->widgetSessionToken($key),
            'trigger timeout What is the unlisted admission deadline?',
        );

        $this->assertStringContainsStringIgnoringCase('verified details', (string) $response->json('reply.body'));
        $this->assertDatabaseHas('messages', [
            'uuid' => $response->json('reply.uuid'),
            'metadata' => json_encode(['type' => 'knowledge_fallback']),
        ]);
        $this->assertDatabaseHas('ai_runs', ['status' => 'failed', 'error_category' => 'timeout']);
    }

    private function sendWidgetMessage(string $token, string $body, ?string $requestId = null)
    {
        return $this->postJson('/widget/v1/messages', array_filter([
            'body' => $body,
            'request_id' => $requestId,
        ]), [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();
    }
}
