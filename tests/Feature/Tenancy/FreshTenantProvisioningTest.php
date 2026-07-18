<?php

namespace Tests\Feature\Tenancy;

use App\Enums\Tenancy\TenantRole;
use App\Enums\Tenancy\TenantStatus;
use App\Enums\Widget\WidgetKeyStatus;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\KnowledgeItem;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Visitor;
use App\Services\Tenancy\FreshTenantProvisioningService;
use App\Services\Tenancy\TenantLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class FreshTenantProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_fresh_tenant_is_fully_and_neutrally_provisioned(): void
    {
        $this->seedPlans();
        $admin = User::factory()->platformSuperAdmin()->create();
        $owner = User::factory()->create();
        $this->actingAs($admin);

        $tenant = app(TenantLifecycleService::class)->createTenant([
            'name' => 'Neutral Organisation',
        ], $owner, $admin);

        $site = $tenant->sites()->where('is_default', true)->firstOrFail();
        $key = $tenant->widgetKeys()->where('status', WidgetKeyStatus::Active->value)->firstOrFail();

        $this->assertNotEmpty($tenant->uuid);
        $this->assertSame('neutral-organisation', $tenant->slug);
        $this->assertSame(TenantStatus::Active, $tenant->status);
        $this->assertDatabaseHas('tenant_user', [
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'role' => TenantRole::Owner->value,
            'is_owner' => true,
        ]);
        $this->assertSame(1, $tenant->sites()->where('is_default', true)->count());
        $this->assertSame(1, $tenant->widgetKeys()->where('status', WidgetKeyStatus::Active->value)->count());
        $this->assertSame($site->id, $key->tenant_site_id);
        $this->assertNotNull($tenant->settings()->first());
        $this->assertNotNull($tenant->widgetSettings()->first());
        $this->assertSame(7, $tenant->officeHours()->count());
        $this->assertNotNull($tenant->subscription()->first());
        $this->assertNull($tenant->aiConfig()->first());

        $this->assertSame(0, KnowledgeItem::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, Visitor::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, Conversation::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, Message::query()->whereHas('conversation', fn ($query) => $query->withoutGlobalScopes()->where('tenant_id', $tenant->id))->count());
        $this->assertSame(0, AiRun::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
    }

    public function test_provisioning_is_idempotent_and_preserves_customization_and_keys(): void
    {
        $admin = User::factory()->platformSuperAdmin()->create();
        $tenant = app(TenantLifecycleService::class)->createTenant([
            'name' => 'Idempotent Tenant',
            'slug' => 'idempotent-tenant',
        ], actor: $admin);

        $settings = $tenant->settings()->firstOrFail();
        $settings->update(['primary_color' => '#123456']);
        $key = $tenant->widgetKeys()->where('status', WidgetKeyStatus::Active->value)->firstOrFail();
        $monday = $tenant->officeHours()->where('day_of_week', 1)->firstOrFail();
        $monday->update(['opens_at' => '10:30:00']);

        $provisioning = app(FreshTenantProvisioningService::class);
        $provisioning->provision($tenant, $admin);
        $provisioning->provision($tenant, $admin);

        $this->assertSame(1, $tenant->sites()->where('is_default', true)->count());
        $this->assertSame(1, $tenant->widgetKeys()->where('status', WidgetKeyStatus::Active->value)->count());
        $this->assertSame($key->id, $tenant->widgetKeys()->where('status', WidgetKeyStatus::Active->value)->firstOrFail()->id);
        $this->assertSame('#123456', $settings->fresh()->primary_color);
        $this->assertSame('10:30:00', $monday->fresh()->opens_at);
        $this->assertSame(7, $tenant->officeHours()->count());
    }

    public function test_failed_provisioning_rolls_back_tenant_creation(): void
    {
        $admin = User::factory()->platformSuperAdmin()->create();
        $this->mock(FreshTenantProvisioningService::class)
            ->shouldReceive('provision')
            ->once()
            ->andThrow(new RuntimeException('Provisioning failed'));

        try {
            app(TenantLifecycleService::class)->createTenant([
                'name' => 'Must Roll Back',
                'slug' => 'must-roll-back',
            ], actor: $admin);
            $this->fail('Expected provisioning failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Provisioning failed', $exception->getMessage());
        }

        $this->assertFalse(Tenant::query()->where('slug', 'must-roll-back')->exists());
    }
}
