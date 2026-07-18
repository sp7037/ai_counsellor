<?php

namespace Tests\Feature\Leads;

use App\Enums\Leads\LeadSource;
use App\Enums\Tenancy\TenantRole;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Visitor;
use App\Models\WidgetSession;
use App\Services\Leads\LeadCreationService;
use App\Services\Leads\LeadDirectoryService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LeadIdorIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_a_cannot_read_tenant_b_lead_by_uuid_or_filter(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant(role: TenantRole::Owner);
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant(role: TenantRole::Owner);

        $this->withTenantContext($ownerB, $tenantB);
        $leadB = app(LeadCreationService::class)->create($tenantB, LeadSource::Manual, [
            'full_name' => 'Tenant B Private Lead',
            'tenant_site_id' => $tenantB->sites()->where('is_default', true)->firstOrFail()->id,
        ], $ownerB);

        $this->actingAs($ownerA);
        $this->withTenantContext($ownerA, $tenantA);

        $this->assertNull(\App\Models\Lead::query()->where('uuid', $leadB->uuid)->first());
        $this->assertSame(0, app(LeadDirectoryService::class)->paginateForTenant($tenantA, filters: [
            'tenant_site_id' => $leadB->tenant_site_id,
        ])->total());
        $this->get(route('tenant.leads.show', [$tenantA, $leadB]))->assertNotFound();
    }

    public function test_foreign_conversation_cannot_be_used_to_create_tenant_a_lead(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createTenantWithMember(role: TenantRole::Owner);
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createTenantWithMember(role: TenantRole::Owner);
        $this->withTenantContext($ownerB, $tenantB);
        $visitorB = Visitor::query()->create(['fingerprint_hash' => hash('sha256', 'tenant-b-visitor')]);
        $conversationB = Conversation::query()->create([
            'tenant_id' => $tenantB->id,
            'visitor_id' => $visitorB->id,
            'channel' => 'widget',
            'status' => 'open',
            'started_at' => now(),
        ]);
        app(TenantContext::class)->clear();

        $this->expectException(ValidationException::class);
        app(LeadCreationService::class)->create($tenantA, LeadSource::Manual, [
            'full_name' => 'Invalid conversion',
            'conversation_id' => $conversationB->id,
        ], $ownerA);
    }

    public function test_proactive_widget_lead_uses_resolved_conversation_tenant_and_site_only(): void
    {
        ['tenant' => $tenantA, 'key' => $keyA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'key' => $keyB] = $this->createWidgetReadyTenant();
        $tokenB = $this->widgetSessionToken($keyB);
        $sessionB = WidgetSession::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $tokenB))
            ->firstOrFail();

        $this->postJson('/widget/v1/messages', [
            'body' => 'I need guidance about course admission.',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$tokenB,
        ])->assertOk();

        $leadB = Lead::withoutGlobalScopes()->where('tenant_id', $tenantB->id)->firstOrFail();
        $this->assertSame($sessionB->conversation_id, $leadB->conversation_id);
        $this->assertSame($sessionB->tenant_site_id, $leadB->tenant_site_id);
        $this->assertSame($tenantB->id, $sessionB->conversation->tenant_id);
        $this->assertSame($keyB->id, $sessionB->widget_key_id);
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->count());

        $tokenA = $this->widgetSessionToken($keyA);
        $this->postJson('/widget/v1/messages', [
            'body' => 'Hello there.',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$tokenA,
        ])->assertOk();

        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $tenantB->id)->count());
        $this->assertSame($leadB->id, Lead::withoutGlobalScopes()->where('tenant_id', $tenantB->id)->firstOrFail()->id);
    }

    public function test_identical_widget_visitor_details_create_separate_tenant_leads(): void
    {
        ['tenant' => $tenantA, 'key' => $keyA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'key' => $keyB] = $this->createWidgetReadyTenant();
        $message = 'My name is Shared Visitor and my mobile number is 9876543210';

        foreach ([[$tenantA, $keyA], [$tenantB, $keyB]] as [$tenant, $key]) {
            $token = $this->widgetSessionToken($key);
            $this->postJson('/widget/v1/messages', [
                'body' => $message,
                'request_id' => (string) str()->uuid(),
            ], [
                'Origin' => 'http://127.0.0.1:8000',
                'Authorization' => 'Bearer '.$token,
            ])->assertOk();

            $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        }

        $leadA = Lead::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->firstOrFail();
        $leadB = Lead::withoutGlobalScopes()->where('tenant_id', $tenantB->id)->firstOrFail();

        $this->assertNotSame($leadA->id, $leadB->id);
        $this->assertSame('9876543210', $leadA->mobile);
        $this->assertSame('9876543210', $leadB->mobile);
        $this->assertNotSame($leadA->conversation_id, $leadB->conversation_id);
        $this->assertNotSame($leadA->tenant_site_id, $leadB->tenant_site_id);
    }
}
