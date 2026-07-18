<?php

namespace Tests\Feature\AI;

use App\Enums\Conversations\ConversationChannel;
use App\Enums\Conversations\ConversationStatus;
use App\Models\Conversation;
use App\Models\Visitor;
use App\Services\AI\AiPromptBuilder;
use App\Services\Configuration\TenantConfigurationResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiPromptTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_prompt_contains_only_current_tenant_identity_and_knowledge(): void
    {
        ['tenant' => $tenantA, 'user' => $userA] = $this->createTenantWithMember(['name' => 'Tenant Alpha']);
        ['tenant' => $tenantB, 'user' => $userB] = $this->createTenantWithMember(['name' => 'Tenant Beta']);
        $resolver = app(TenantConfigurationResolver::class);

        $this->withTenantContext($userA, $tenantA);
        $settingsA = $resolver->settings($tenantA);
        $settingsA->update(['assistant_name' => 'Alpha Assistant']);
        $visitor = Visitor::query()->create(['fingerprint_hash' => hash('sha256', 'alpha-visitor')]);
        $conversation = Conversation::query()->create([
            'tenant_id' => $tenantA->id,
            'visitor_id' => $visitor->id,
            'channel' => ConversationChannel::Widget->value,
            'status' => ConversationStatus::Open->value,
            'started_at' => now(),
        ]);

        $this->withTenantContext($userB, $tenantB);
        $resolver->settings($tenantB)->update(['assistant_name' => 'Beta Secret Assistant']);

        $messages = app(AiPromptBuilder::class)->build(
            $tenantA,
            $settingsA->fresh(),
            $conversation,
            'What is the alpha policy?',
            [[
                'title' => 'Alpha policy',
                'excerpt' => 'Alpha-only published answer.',
                'source_label' => 'FAQ',
            ]],
        );
        $prompt = collect($messages)->pluck('content')->implode("\n");

        $this->assertStringContainsString('Tenant: Tenant Alpha', $prompt);
        $this->assertStringContainsString('Alpha Assistant', $prompt);
        $this->assertStringContainsString('Alpha-only published answer.', $prompt);
        $this->assertStringNotContainsString('Tenant Beta', $prompt);
        $this->assertStringNotContainsString('Beta Secret Assistant', $prompt);
    }
}
