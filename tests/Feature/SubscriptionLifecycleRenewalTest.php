<?php

namespace Tests\Feature;

use App\Enums\Billing\OfflinePaymentMethod;
use App\Enums\Billing\PaymentOrderStatus;
use App\Enums\Billing\PaymentProvider;
use App\Enums\Billing\PlanChangeRequestStatus;
use App\Enums\Billing\PlanFeature;
use App\Enums\Billing\SubscriptionPeriodSource;
use App\Enums\Billing\SubscriptionSource;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Tenancy\TenantRole;
use App\Enums\Tenancy\TenantStatus;
use App\Models\Payment;
use App\Models\PaymentOrder;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\EntitlementResolver;
use App\Services\Billing\PaymentOrderService;
use App\Services\Billing\PaymentVerificationService;
use App\Services\Billing\PaymentWebhookService;
use App\Services\Billing\PlanChangeRequestService;
use App\Services\Billing\SubscriptionLifecycleService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

class SubscriptionLifecycleRenewalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlansSeeder::class);
        Http::fake();
    }

    public function test_change_plan_only_does_not_renew_expired_subscription(): void
    {
        $admin = User::factory()->platformSuperAdmin()->create();
        ['tenant' => $tenant, 'subscription' => $subscription] = $this->createTenantWithSubscription('professional');
        $starter = Plan::query()->where('code', 'starter')->firstOrFail();
        $expiredAt = now()->subDay()->startOfSecond();

        $subscription->update([
            'status' => SubscriptionStatus::Expired,
            'expired_at' => $expiredAt,
            'current_period_started_at' => now()->subMonths(2)->startOfSecond(),
            'current_period_ends_at' => $expiredAt,
        ]);

        $this->actingAs($admin);

        Volt::test('platform.tenants.subscription', ['tenant' => $tenant->fresh()])
            ->set('plan_id', $starter->id)
            ->set('reason', 'Move plan after expiry')
            ->call('changePlanOnly')
            ->assertHasNoErrors();

        $subscription->refresh();
        $this->assertSame($starter->id, $subscription->plan_id);
        $this->assertSame(SubscriptionStatus::Expired, $subscription->status);
        $this->assertTrue($subscription->current_period_ends_at->equalTo($expiredAt));
        $this->assertDatabaseCount('subscription_periods', 1);

        $result = app(EntitlementResolver::class)->check($tenant->fresh(), PlanFeature::AiResponses);
        $this->assertSame('subscription_expired', $result->outcome->value);
    }

    public function test_platform_renew_current_plan_extends_from_existing_end(): void
    {
        $this->travelTo(Carbon::parse('2026-07-13 09:00:00'));
        $admin = User::factory()->platformSuperAdmin()->create();
        ['tenant' => $tenant, 'subscription' => $subscription] = $this->createTenantWithSubscription('professional');
        $currentEnd = now()->addDays(12)->startOfSecond();
        $subscription->update([
            'status' => SubscriptionStatus::Active,
            'current_period_started_at' => now()->subDays(18)->startOfSecond(),
            'current_period_ends_at' => $currentEnd,
        ]);

        $this->actingAs($admin);

        Volt::test('platform.tenants.subscription', ['tenant' => $tenant->fresh()])
            ->set('duration', '1')
            ->set('reason', 'Early renewal')
            ->call('renewCurrentPlan')
            ->assertHasNoErrors();

        $subscription->refresh();
        $this->assertTrue($subscription->current_period_started_at->equalTo($currentEnd));
        $this->assertTrue($subscription->current_period_ends_at->greaterThan($currentEnd));
        $this->assertDatabaseHas('subscription_periods', [
            'tenant_id' => $tenant->id,
            'subscription_id' => $subscription->id,
            'period_type' => 'manual_renewal',
            'source' => SubscriptionPeriodSource::LegacyManual->value,
        ]);
    }

    public function test_expired_subscription_renewal_starts_immediately(): void
    {
        $this->travelTo(Carbon::parse('2026-07-13 10:00:00'));
        ['subscription' => $subscription, 'user' => $actor] = $this->createTenantWithSubscription('professional');
        $subscription->update([
            'status' => SubscriptionStatus::Expired,
            'expired_at' => now()->subDay(),
            'current_period_ends_at' => now()->subDay(),
        ]);

        app(SubscriptionLifecycleService::class)->renew($subscription->fresh(), $actor, 1, reason: 'Expired renewal');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame(now()->toDateString(), $subscription->current_period_started_at->toDateString());
        $this->assertDatabaseHas('subscription_periods', [
            'subscription_id' => $subscription->id,
            'period_type' => 'manual_renewal',
        ]);
    }

    public function test_complimentary_access_creates_period_without_payment(): void
    {
        $admin = User::factory()->platformSuperAdmin()->create();
        ['tenant' => $tenant] = $this->createTenantWithMember(withSubscription: false);
        $plan = Plan::query()->where('code', 'professional')->firstOrFail();

        $subscription = app(SubscriptionLifecycleService::class)->grantComplimentaryAccess(
            $tenant,
            $plan,
            $admin,
            now(),
            now()->addMonth(),
            'Scholarship access',
        );

        $this->assertSame(SubscriptionSource::Complimentary, $subscription->source);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('subscription_periods', [
            'tenant_id' => $tenant->id,
            'subscription_id' => $subscription->id,
            'source' => SubscriptionPeriodSource::Complimentary->value,
            'payment_id' => null,
            'payment_order_id' => null,
        ]);
    }

    public function test_offline_payment_activation_records_payment_and_blocks_duplicate_reference(): void
    {
        $admin = User::factory()->platformSuperAdmin()->create();
        ['tenant' => $tenant] = $this->createTenantWithMember(withSubscription: false);
        $plan = Plan::query()->where('code', 'professional')->firstOrFail();
        $lifecycle = app(SubscriptionLifecycleService::class);

        $subscription = $lifecycle->recordOfflinePaymentAndActivate(
            $tenant,
            $plan,
            $admin,
            now(),
            now()->addMonth(),
            125000,
            'INR',
            OfflinePaymentMethod::Upi,
            'UPI-REF-001',
            now(),
            'UPI received',
            'Offline activation',
        );

        $this->assertSame(SubscriptionSource::OfflinePayment, $subscription->source);
        $this->assertDatabaseCount('offline_payments', 1);
        $this->assertDatabaseHas('subscription_periods', [
            'tenant_id' => $tenant->id,
            'source' => SubscriptionPeriodSource::OfflinePayment->value,
            'offline_payment_reference' => 'UPI-REF-001',
        ]);

        try {
            $lifecycle->recordOfflinePaymentAndActivate(
                $tenant,
                $plan,
                $admin,
                now(),
                now()->addMonth(),
                125000,
                'INR',
                OfflinePaymentMethod::Upi,
                'UPI-REF-001',
                now(),
                null,
                'Duplicate offline activation',
            );
            $this->fail('Duplicate offline reference was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('offline_payments', 1);
        }
    }

    public function test_trial_extension_preserves_trial_state_and_records_extension_period(): void
    {
        $admin = User::factory()->platformSuperAdmin()->create();
        ['tenant' => $tenant] = $this->createTenantWithMember(withSubscription: false);
        $trialPlan = Plan::query()->where('code', 'trial')->firstOrFail();
        $lifecycle = app(SubscriptionLifecycleService::class);
        $subscription = $lifecycle->startTrial($tenant, $trialPlan, $admin, 7, 'Initial trial');
        $oldEnd = $subscription->trial_ends_at->copy();

        $subscription = $lifecycle->extendTrial($subscription, 5, $admin, 'More evaluation time');

        $this->assertSame(SubscriptionStatus::Trialing, $subscription->status);
        $this->assertSame(SubscriptionSource::Trial, $subscription->source);
        $this->assertTrue($subscription->trial_ends_at->greaterThan($oldEnd));
        $this->assertNull($subscription->current_period_ends_at);
        $this->assertDatabaseHas('subscription_periods', [
            'subscription_id' => $subscription->id,
            'period_type' => 'trial_extension',
            'source' => SubscriptionPeriodSource::TrialExtension->value,
        ]);
    }

    public function test_suspended_tenant_cannot_be_reactivated_by_billing_renewal(): void
    {
        ['tenant' => $tenant, 'subscription' => $subscription, 'user' => $actor] = $this->createTenantWithSubscription('professional');
        $periodEnd = $subscription->current_period_ends_at->copy();
        $tenant->update(['status' => TenantStatus::Suspended]);

        $this->expectException(ValidationException::class);

        try {
            app(SubscriptionLifecycleService::class)->renew($subscription->fresh(), $actor, 1, reason: 'Billing renewal while suspended');
        } finally {
            $this->assertTrue($subscription->fresh()->current_period_ends_at->equalTo($periodEnd));
            $this->assertDatabaseMissing('subscription_periods', [
                'subscription_id' => $subscription->id,
                'period_type' => 'manual_renewal',
            ]);
        }
    }

    public function test_payment_required_plan_approval_does_not_activate_until_payment(): void
    {
        $admin = User::factory()->platformSuperAdmin()->create();
        ['tenant' => $tenant, 'user' => $owner, 'subscription' => $subscription] = $this->createTenantWithSubscription('professional');
        $starter = Plan::query()->where('code', 'starter')->firstOrFail();
        $request = app(PlanChangeRequestService::class)->submit($tenant, $owner, $starter, 'Change plan');

        app(PlanChangeRequestService::class)->approvePaymentRequired($request, $admin, 'Pay online first');

        $request->refresh();
        $subscription->refresh();
        $this->assertSame(PlanChangeRequestStatus::PaymentRequired, $request->status);
        $this->assertTrue($request->payment_required);
        $this->assertSame('payment_required', $request->fulfillment_mode->value);
        $this->assertSame($subscription->plan_id, $request->current_plan_id);
        $this->assertNotSame($starter->id, $subscription->plan_id);
    }

    public function test_plan_request_can_be_fulfilled_with_complimentary_access(): void
    {
        $admin = User::factory()->platformSuperAdmin()->create();
        ['tenant' => $tenant, 'user' => $owner] = $this->createTenantWithSubscription('professional');
        $starter = Plan::query()->where('code', 'starter')->firstOrFail();
        $request = app(PlanChangeRequestService::class)->submit($tenant, $owner, $starter, 'Temporary downgrade');

        app(PlanChangeRequestService::class)->approveComplimentary($request, $admin, now(), now()->addMonth(), 'Comp approval');

        $request->refresh();
        $subscription = $tenant->subscription()->firstOrFail();
        $this->assertSame(PlanChangeRequestStatus::Fulfilled, $request->status);
        $this->assertSame(SubscriptionSource::Complimentary, $subscription->source);
        $this->assertSame($starter->id, $subscription->plan_id);
        $this->assertNotNull($request->subscription_period_id);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_payment_required_request_is_fulfilled_after_verified_payment(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createTenantWithMember(role: TenantRole::Owner, withSubscription: false);
        $admin = User::factory()->platformSuperAdmin()->create();
        $plan = $this->makePlanPurchasable('professional', 250000, 'INR');
        $request = app(PlanChangeRequestService::class)->submit($tenant, $owner, $plan, 'Subscribe');
        app(PlanChangeRequestService::class)->approvePaymentRequired($request, $admin, 'Pay online');
        $order = $this->createPaidReadyOrder(['tenant' => $tenant, 'user' => $owner], $plan);
        [$paymentId, $signature] = $this->fakeSignature((string) $order->provider_order_id);

        app(PaymentVerificationService::class)->verifyBrowserPayment(
            $tenant,
            $owner,
            (string) $order->provider_order_id,
            $paymentId,
            $signature,
        );

        $request->refresh();
        $this->assertSame(PlanChangeRequestStatus::Fulfilled, $request->status);
        $this->assertFalse($request->payment_required);
        $this->assertSame('online_payment', $request->fulfillment_mode->value);
        $this->assertSame($order->id, $request->payment_order_id);
        $this->assertNotNull($request->subscription_period_id);
    }

    public function test_verified_payment_creates_one_subscription_period_for_duplicate_callback(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createTenantWithMember(role: TenantRole::Owner, withSubscription: false);
        $plan = $this->makePlanPurchasable('professional', 250000, 'INR');
        $order = $this->createPaidReadyOrder(['tenant' => $tenant, 'user' => $owner], $plan);
        [$paymentId, $signature] = $this->fakeSignature((string) $order->provider_order_id);

        app(PaymentVerificationService::class)->verifyBrowserPayment($tenant, $owner, (string) $order->provider_order_id, $paymentId, $signature);
        app(PaymentVerificationService::class)->verifyBrowserPayment($tenant, $owner, (string) $order->provider_order_id, $paymentId, $signature);

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, SubscriptionPeriod::query()->where('payment_order_id', $order->id)->count());
        $this->assertNotNull($order->fresh()->subscription_activation_completed_at);
    }

    public function test_failed_payment_webhook_marks_order_failed_without_activation(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createTenantWithMember(role: TenantRole::Owner, withSubscription: false);
        $plan = $this->makePlanPurchasable('starter', 10000, 'INR');
        $order = $this->createPaidReadyOrder(['tenant' => $tenant, 'user' => $owner], $plan);
        $payload = $this->paymentFailedWebhookPayload((string) $order->provider_order_id, 'pay_failed_1', $order->amount_minor, $order->currency);

        app(PaymentWebhookService::class)->handle(
            PaymentProvider::Fake,
            $payload,
            $this->webhookSignature($payload),
        );

        $this->assertSame(PaymentOrderStatus::Failed, $order->fresh()->status);
        $this->assertNull(Subscription::query()->where('tenant_id', $tenant->id)->first());
        $this->assertDatabaseCount('subscription_periods', 0);
    }

    public function test_duplicate_webhook_does_not_duplicate_subscription_periods(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createTenantWithMember(role: TenantRole::Owner, withSubscription: false);
        $plan = $this->makePlanPurchasable('professional', 10000, 'INR');
        $order = $this->createPaidReadyOrder(['tenant' => $tenant, 'user' => $owner], $plan);
        $payload = $this->webhookPayload((string) $order->provider_order_id, 'pay_dup_period', $order->amount_minor, $order->currency);
        $signature = $this->webhookSignature($payload);
        $service = app(PaymentWebhookService::class);

        $service->handle(PaymentProvider::Fake, $payload, $signature);
        $service->handle(PaymentProvider::Fake, $payload, $signature);

        $this->assertSame(1, SubscriptionPeriod::query()->where('payment_order_id', $order->id)->count());
    }

    public function test_backfill_command_is_dry_run_by_default_and_force_is_idempotent(): void
    {
        $tenant = Tenant::factory()->active()->create();
        $plan = Plan::query()->where('code', 'professional')->firstOrFail();
        Subscription::factory()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'current_period_started_at' => now()->subMonth(),
            'current_period_ends_at' => now()->addMonth(),
        ]);

        Artisan::call('billing:backfill-subscription-periods', ['--tenant' => $tenant->uuid]);
        $this->assertSame(0, SubscriptionPeriod::query()->count());
        $this->assertStringContainsString('Dry run: yes', Artisan::output());

        Artisan::call('billing:backfill-subscription-periods', ['--tenant' => $tenant->uuid, '--force' => true]);
        $this->assertSame(1, SubscriptionPeriod::query()->count());

        Artisan::call('billing:backfill-subscription-periods', ['--tenant' => $tenant->uuid, '--force' => true]);
        $this->assertSame(1, SubscriptionPeriod::query()->count());
    }

    /**
     * @param  array{tenant: Tenant, user: User}  $setup
     */
    private function createPaidReadyOrder(array $setup, Plan $plan): PaymentOrder
    {
        return app(PaymentOrderService::class)->createCheckoutOrder(
            $setup['tenant'],
            $plan,
            $setup['user'],
            (string) Str::uuid(),
        )['order'];
    }

    private function makePlanPurchasable(string $code, int $amountMinor, string $currency): Plan
    {
        $plan = Plan::query()->where('code', $code)->firstOrFail();
        $plan->update([
            'currency' => $currency,
            'amount_minor' => $amountMinor,
            'is_purchasable' => true,
        ]);

        return $plan->fresh();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function fakeSignature(string $providerOrderId): array
    {
        $paymentId = 'pay_test_'.Str::lower(Str::random(10));
        $secret = config('payments.providers.fake.key_secret');
        $signature = hash_hmac('sha256', $providerOrderId.'|'.$paymentId, (string) $secret);

        return [$paymentId, $signature];
    }

    private function webhookPayload(string $orderId, string $paymentId, int $amount, string $currency): string
    {
        return json_encode([
            'id' => 'evt_'.Str::random(10),
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => $paymentId,
                        'order_id' => $orderId,
                        'amount' => $amount,
                        'currency' => $currency,
                        'status' => 'captured',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function paymentFailedWebhookPayload(string $orderId, string $paymentId, int $amount, string $currency): string
    {
        return json_encode([
            'id' => 'evt_'.Str::random(10),
            'event' => 'payment.failed',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => $paymentId,
                        'order_id' => $orderId,
                        'amount' => $amount,
                        'currency' => $currency,
                        'status' => 'failed',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function webhookSignature(string $payload): string
    {
        $secret = config('payments.providers.fake.webhook_secret');

        return hash_hmac('sha256', $payload, (string) $secret);
    }
}
