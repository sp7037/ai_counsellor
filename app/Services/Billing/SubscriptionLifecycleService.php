<?php

namespace App\Services\Billing;

use App\Enums\Audit\AuditAction;
use App\Enums\Billing\OfflinePaymentMethod;
use App\Enums\Billing\PlanChangeFulfillmentMode;
use App\Enums\Billing\PlanChangeRequestStatus;
use App\Enums\Billing\PlanStatus;
use App\Enums\Billing\SubscriptionEventType;
use App\Enums\Billing\SubscriptionPeriodSource;
use App\Enums\Billing\SubscriptionPeriodStatus;
use App\Enums\Billing\SubscriptionSource;
use App\Enums\Billing\SubscriptionStatus;
use App\Models\OfflinePayment;
use App\Models\Payment;
use App\Models\PaymentOrder;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\SubscriptionPeriod;
use App\Models\Tenant;
use App\Models\TenantPlanChangeRequest;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SubscriptionLifecycleService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EntitlementResolver $entitlements,
        private readonly BillingPeriodCalculator $periods,
    ) {}

    public function assignPlan(Tenant $tenant, Plan $plan, User $actor, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($tenant, $plan, $actor, $reason): Subscription {
            $this->assertActivePlan($plan);
            $existing = Subscription::query()->where('tenant_id', $tenant->id)->lockForUpdate()->first();

            if ($existing !== null) {
                return $this->changePlanOnly($existing, $plan, $actor, $reason);
            }

            $start = now();
            $end = $start->copy()->addMonthNoOverflow();
            $subscription = Subscription::query()->create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
                'source' => SubscriptionSource::Manual,
                'current_period_started_at' => $start,
                'current_period_ends_at' => $end,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->recordEvent($subscription, SubscriptionEventType::Created, null, $subscription->status, $actor, $reason);
            $this->recordEvent($subscription, SubscriptionEventType::Activated, null, $subscription->status, $actor, $reason, [
                'period_start' => $start->toIso8601String(),
                'period_end' => $end->toIso8601String(),
            ]);
            $this->recordPeriod($subscription, $plan, 'initial_assignment', SubscriptionPeriodSource::LegacyManual, $start, $end, createdBy: $actor, reason: $reason, idempotencyKey: 'subscription:'.$subscription->uuid.':initial_assignment');

            $this->audit->log(AuditAction::SubscriptionAssigned, $subscription, $tenant->id, [
                'plan_code' => $plan->code,
                'status' => $subscription->status->value,
                'period_start' => $start->toIso8601String(),
                'period_end' => $end->toIso8601String(),
            ], $actor);
            $this->entitlements->clearCache();

            return $subscription->load('plan.entitlements');
        });
    }

    public function startTrial(Tenant $tenant, Plan $plan, User $actor, ?int $days = null, ?string $reason = null): Subscription
    {
        $days ??= (int) config('subscriptions.default_trial_days', 14);

        return DB::transaction(function () use ($tenant, $plan, $actor, $days, $reason): Subscription {
            $this->assertActivePlan($plan);
            $this->assertDayRange($days, 'trial_days');

            if (Subscription::query()->where('tenant_id', $tenant->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['subscription' => 'Tenant already has a subscription.']);
            }

            $start = now();
            $end = $start->copy()->addDays($days);
            $subscription = Subscription::query()->create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Trialing,
                'source' => SubscriptionSource::Trial,
                'trial_started_at' => $start,
                'trial_ends_at' => $end,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->recordEvent($subscription, SubscriptionEventType::Created, null, $subscription->status, $actor, $reason);
            $this->recordEvent($subscription, SubscriptionEventType::TrialStarted, null, $subscription->status, $actor, $reason, ['trial_days' => $days]);
            $this->recordPeriod($subscription, $plan, 'trial', SubscriptionPeriodSource::Trial, $start, $end, createdBy: $actor, reason: $reason, idempotencyKey: 'subscription:'.$subscription->uuid.':trial', metadata: ['trial_days' => $days]);

            $this->audit->log(AuditAction::SubscriptionTrialStarted, $subscription, $tenant->id, [
                'plan_code' => $plan->code,
                'trial_ends_at' => $end->toIso8601String(),
            ], $actor);
            $this->entitlements->clearCache();

            return $subscription->load('plan.entitlements');
        });
    }

    public function extendTrial(Subscription $subscription, int $days, User $actor, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $days, $actor, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $this->assertDayRange($days, 'trial_days');

            if ($locked->status !== SubscriptionStatus::Trialing) {
                throw ValidationException::withMessages(['subscription' => 'Only trial subscriptions can be extended.']);
            }

            $previous = $locked->status;
            $start = $locked->trial_ends_at?->greaterThan(now()) ? $locked->trial_ends_at->copy() : now();
            $end = $start->copy()->addDays($days);
            $locked->update([
                'status' => SubscriptionStatus::Trialing,
                'source' => SubscriptionSource::Trial,
                'trial_ends_at' => $end,
                'updated_by' => $actor->id,
            ]);

            $this->recordEvent($locked, SubscriptionEventType::TrialExtended, $previous, $locked->status, $actor, $reason, [
                'trial_extension_days' => $days,
                'trial_ends_at' => $end->toIso8601String(),
            ]);
            $this->recordPeriod($locked, $locked->plan, 'trial_extension', SubscriptionPeriodSource::TrialExtension, $start, $end, createdBy: $actor, reason: $reason, metadata: ['trial_extension_days' => $days]);
            $this->audit->log(AuditAction::SubscriptionTrialExtended, $locked, $locked->tenant_id, ['trial_ends_at' => $end->toIso8601String()], $actor);
            $this->entitlements->clearCache();

            return $locked->fresh(['plan.entitlements']);
        });
    }

    public function activate(Subscription $subscription, User $actor, ?Carbon $periodEnd = null, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $actor, $periodEnd, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $this->assertTenantCanReceiveBillingActivation($locked->tenant);
            $this->assertPlanCanBeActivated($locked->plan);

            $start = now();
            $end = $periodEnd ?? $start->copy()->addMonthNoOverflow();

            return $this->activateSnapshot(
                $locked->tenant,
                $locked,
                $locked->plan,
                SubscriptionSource::Manual,
                $start,
                $end,
                $actor,
                $reason,
                'manual_activation',
                SubscriptionPeriodSource::LegacyManual,
                SubscriptionEventType::Activated,
                AuditAction::SubscriptionActivated,
            );
        });
    }

    public function renew(Subscription $subscription, User $actor, int $months = 1, ?Carbon $startAt = null, ?Carbon $endAt = null, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $actor, $months, $startAt, $endAt, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $this->assertTenantCanReceiveBillingActivation($locked->tenant);
            $this->assertPlanCanBeActivated($locked->plan);
            [$start, $end] = $this->resolveRenewalPeriod($locked, $months, $startAt, $endAt);

            return $this->activateSnapshot(
                $locked->tenant,
                $locked,
                $locked->plan,
                SubscriptionSource::Manual,
                $start,
                $end,
                $actor,
                $reason,
                'manual_renewal',
                SubscriptionPeriodSource::LegacyManual,
                SubscriptionEventType::Renewed,
                AuditAction::SubscriptionRenewed,
            );
        });
    }

    public function upgradeAndRenew(Subscription $subscription, Plan $plan, User $actor, int $months = 1, ?Carbon $startAt = null, ?Carbon $endAt = null, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $plan, $actor, $months, $startAt, $endAt, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $this->assertTenantCanReceiveBillingActivation($locked->tenant);
            $this->assertPlanCanBeActivated($plan);
            $start = $startAt?->copy() ?? now();
            $end = $endAt?->copy() ?? $start->copy()->addMonthsNoOverflow($this->safeMonths($months));

            return $this->activateSnapshot(
                $locked->tenant,
                $locked,
                $plan,
                SubscriptionSource::Manual,
                $start,
                $end,
                $actor,
                $reason,
                'upgrade_and_renewal',
                SubscriptionPeriodSource::LegacyManual,
                SubscriptionEventType::Renewed,
                AuditAction::SubscriptionRenewed,
            );
        });
    }

    public function grantComplimentaryAccess(Tenant $tenant, Plan $plan, User $actor, Carbon $startAt, Carbon $endAt, string $reason, ?TenantPlanChangeRequest $planRequest = null): Subscription
    {
        return DB::transaction(function () use ($tenant, $plan, $actor, $startAt, $endAt, $reason, $planRequest): Subscription {
            $this->assertTenantCanReceiveBillingActivation($tenant);
            $this->assertPlanCanBeActivated($plan);
            $subscription = Subscription::query()->where('tenant_id', $tenant->id)->lockForUpdate()->first();
            $result = $this->activateSnapshotWithPeriod(
                $tenant,
                $subscription,
                $plan,
                SubscriptionSource::Complimentary,
                $startAt,
                $endAt,
                $actor,
                $reason,
                'complimentary_access',
                SubscriptionPeriodSource::Complimentary,
                SubscriptionEventType::ComplimentaryGranted,
                AuditAction::SubscriptionComplimentaryGranted,
                metadata: ['plan_request_uuid' => $planRequest?->uuid],
            );

            if ($planRequest !== null) {
                $this->fulfillPlanRequest($planRequest, $actor, PlanChangeFulfillmentMode::Complimentary, $result['period']);
            }

            return $result['subscription']->fresh(['plan.entitlements']);
        });
    }

    public function recordOfflinePaymentAndActivate(
        Tenant $tenant,
        Plan $plan,
        User $actor,
        Carbon $startAt,
        Carbon $endAt,
        int $amountMinor,
        string $currency,
        OfflinePaymentMethod|string $paymentMethod,
        string $reference,
        Carbon $paidAt,
        ?string $note = null,
        ?string $reason = null,
        ?TenantPlanChangeRequest $planRequest = null,
    ): Subscription {
        return DB::transaction(function () use ($tenant, $plan, $actor, $startAt, $endAt, $amountMinor, $currency, $paymentMethod, $reference, $paidAt, $note, $reason, $planRequest): Subscription {
            $this->assertTenantCanReceiveBillingActivation($tenant);
            $this->assertPlanCanBeActivated($plan);
            $method = $paymentMethod instanceof OfflinePaymentMethod ? $paymentMethod : OfflinePaymentMethod::from($paymentMethod);
            $currency = strtoupper($currency);
            $reference = trim($reference);

            if ($amountMinor < 0 || strlen($currency) !== 3 || $reference === '' || strlen($reference) > 128) {
                throw ValidationException::withMessages(['payment' => 'Offline payment amount, currency and reference are required.']);
            }

            if (OfflinePayment::query()->where('tenant_id', $tenant->id)->where('payment_method', $method->value)->where('reference', $reference)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['reference' => 'An offline payment with this method and reference already exists for this tenant.']);
            }

            $subscription = Subscription::query()->where('tenant_id', $tenant->id)->lockForUpdate()->first();
            $result = $this->activateSnapshotWithPeriod(
                $tenant,
                $subscription,
                $plan,
                SubscriptionSource::OfflinePayment,
                $startAt,
                $endAt,
                $actor,
                $reason ?: 'Offline payment recorded',
                'offline_payment_activation',
                SubscriptionPeriodSource::OfflinePayment,
                SubscriptionEventType::OfflinePaymentRecorded,
                AuditAction::SubscriptionOfflinePaymentRecorded,
                amountMinor: $amountMinor,
                currency: $currency,
                offlineReference: $reference,
                paymentMethod: $method->value,
                note: $note,
                idempotencyKey: 'offline:'.$tenant->uuid.':'.$method->value.':'.sha1($reference),
                metadata: ['plan_request_uuid' => $planRequest?->uuid],
            );

            $offlinePayment = OfflinePayment::query()->create([
                'tenant_id' => $tenant->id,
                'subscription_id' => $result['subscription']->id,
                'subscription_period_id' => $result['period']->id,
                'plan_id' => $plan->id,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'payment_method' => $method->value,
                'reference' => $reference,
                'paid_at' => $paidAt,
                'note' => $note,
                'recorded_by' => $actor->id,
                'metadata' => $planRequest ? ['plan_request_uuid' => $planRequest->uuid] : null,
            ]);
            $result['period']->update(['offline_payment_id' => $offlinePayment->id]);

            if ($planRequest !== null) {
                $this->fulfillPlanRequest($planRequest, $actor, PlanChangeFulfillmentMode::OfflinePayment, $result['period'], $offlinePayment);
            }

            return $result['subscription']->fresh(['plan.entitlements']);
        });
    }

    public function adminCorrection(Subscription $subscription, Plan $plan, User $actor, Carbon $startAt, Carbon $endAt, string $reason, string $confirmation): Subscription
    {
        if ($confirmation !== 'CONFIRM CORRECTION') {
            throw ValidationException::withMessages(['confirmation' => 'Type CONFIRM CORRECTION to apply an administrative correction.']);
        }

        return DB::transaction(function () use ($subscription, $plan, $actor, $startAt, $endAt, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $this->assertTenantCanReceiveBillingActivation($locked->tenant);
            $this->assertPlanCanBeActivated($plan);

            return $this->activateSnapshot(
                $locked->tenant,
                $locked,
                $plan,
                SubscriptionSource::AdminCorrection,
                $startAt,
                $endAt,
                $actor,
                $reason,
                'admin_correction',
                SubscriptionPeriodSource::AdminCorrection,
                SubscriptionEventType::AdminCorrected,
                AuditAction::SubscriptionAdminCorrected,
                metadata: ['before' => $this->snapshotValues($locked)],
            );
        });
    }

    public function enterGrace(Subscription $subscription, User $actor, ?int $days = null, ?string $reason = null): Subscription
    {
        $days ??= (int) config('subscriptions.default_grace_days', 7);

        return DB::transaction(function () use ($subscription, $actor, $days, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $previous = $locked->status;
            $locked->update(['status' => SubscriptionStatus::Grace, 'grace_ends_at' => now()->addDays($days), 'updated_by' => $actor->id]);
            $this->recordEvent($locked, SubscriptionEventType::GraceStarted, $previous, $locked->status, $actor, $reason);
            $this->audit->log(AuditAction::SubscriptionGraceApplied, $locked, $locked->tenant_id, ['grace_ends_at' => $locked->grace_ends_at?->toIso8601String()], $actor);
            $this->entitlements->clearCache();

            return $locked->fresh(['plan.entitlements']);
        });
    }

    public function recoverFromGrace(Subscription $subscription, User $actor, ?string $reason = null): Subscription
    {
        return $this->activate($subscription, $actor, $subscription->current_period_ends_at, $reason);
    }

    public function markPastDue(Subscription $subscription, ?User $actor = null, ?string $reason = null): Subscription
    {
        return $this->statusOnlyTransition($subscription, SubscriptionStatus::PastDue, SubscriptionEventType::PastDue, AuditAction::SubscriptionPastDue, $actor, $reason);
    }

    public function expire(Subscription $subscription, ?User $actor = null, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $actor, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $previous = $locked->status;
            $locked->update(['status' => SubscriptionStatus::Expired, 'expired_at' => now(), 'updated_by' => $actor?->id]);
            $this->recordEvent($locked, SubscriptionEventType::Expired, $previous, $locked->status, $actor, $reason ?? 'Subscription expired');
            $this->audit->log(AuditAction::SubscriptionExpired, $locked, $locked->tenant_id, [], $actor);
            $this->entitlements->clearCache();

            return $locked->fresh(['plan.entitlements']);
        });
    }

    public function scheduleCancelAtPeriodEnd(Subscription $subscription, User $actor, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $actor, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $locked->update(['cancel_at_period_end' => true, 'updated_by' => $actor->id]);
            $this->recordEvent($locked, SubscriptionEventType::CancelScheduled, $locked->status, $locked->status, $actor, $reason);
            $this->audit->log(AuditAction::SubscriptionCancelScheduled, $locked, $locked->tenant_id, [], $actor);
            $this->entitlements->clearCache();

            return $locked->fresh(['plan.entitlements']);
        });
    }

    public function applyPeriodEndCancellation(Subscription $subscription, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $previous = $locked->status;
            $locked->update(['status' => SubscriptionStatus::Cancelled, 'cancel_at_period_end' => false, 'cancelled_at' => now()]);
            $this->recordEvent($locked, SubscriptionEventType::Cancelled, $previous, $locked->status, null, $reason ?? 'Period ended');
            $this->audit->log(AuditAction::SubscriptionCancelled, $locked, $locked->tenant_id, ['scheduled' => true]);
            $this->entitlements->clearCache();

            return $locked->fresh(['plan.entitlements']);
        });
    }

    public function cancelImmediately(Subscription $subscription, User $actor, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $actor, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $previous = $locked->status;
            $locked->update(['status' => SubscriptionStatus::Cancelled, 'cancel_at_period_end' => false, 'cancelled_at' => now(), 'updated_by' => $actor->id]);
            $this->recordEvent($locked, SubscriptionEventType::Cancelled, $previous, $locked->status, $actor, $reason);
            $this->audit->log(AuditAction::SubscriptionCancelled, $locked, $locked->tenant_id, [], $actor);
            $this->entitlements->clearCache();

            return $locked->fresh(['plan.entitlements']);
        });
    }

    public function restore(Subscription $subscription, User $actor, ?string $reason = null): Subscription
    {
        return $this->activate($subscription, $actor, now()->addMonthNoOverflow(), $reason);
    }

    public function reactivate(Subscription $subscription, User $actor, int $months = 1, ?string $reason = null): Subscription
    {
        return $this->renew($subscription, $actor, $months, reason: $reason);
    }

    public function changePlan(Subscription $subscription, Plan $plan, User $actor, ?string $reason = null): Subscription
    {
        return $this->changePlanOnly($subscription, $plan, $actor, $reason);
    }

    public function changePlanOnly(Subscription $subscription, Plan $plan, User $actor, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $plan, $actor, $reason): Subscription {
            $this->assertActivePlan($plan);
            $locked = $this->lockSubscription($subscription);
            $previousPlanId = $locked->plan_id;
            $locked->update(['plan_id' => $plan->id, 'updated_by' => $actor->id]);
            $this->recordEvent($locked, SubscriptionEventType::PlanChanged, $locked->status, $locked->status, $actor, $reason, [
                'previous_plan_id' => $previousPlanId,
                'new_plan_id' => $plan->id,
                'effective_status_after_change' => $locked->fresh()->effectiveStatus()->value,
                'renewed' => false,
            ]);
            $this->audit->log(AuditAction::SubscriptionPlanChanged, $locked, $locked->tenant_id, [
                'previous_plan_id' => $previousPlanId,
                'new_plan_id' => $plan->id,
                'plan_code' => $plan->code,
                'renewed' => false,
            ], $actor);
            $this->entitlements->clearCache();

            return $locked->fresh(['plan.entitlements']);
        });
    }

    public function applyVerifiedPayment(Tenant $tenant, Plan $plan, PaymentOrder $order, ?User $actor = null, ?Payment $payment = null): Subscription
    {
        return DB::transaction(function () use ($tenant, $plan, $order, $actor, $payment): Subscription {
            $this->assertPlanCanBeActivated($plan);
            $subscription = Subscription::query()->where('tenant_id', $tenant->id)->lockForUpdate()->first();
            $now = now();
            $previousStatus = $subscription?->status;
            $previousPlanId = $subscription?->plan_id;
            $samePlan = $subscription !== null && $subscription->plan_id === $plan->id;
            $stillActive = $subscription !== null && $samePlan && in_array($subscription->effectiveStatus($now), [SubscriptionStatus::Active, SubscriptionStatus::Grace], true);

            if ($subscription === null) {
                $start = $now;
                $end = $this->periods->periodEnd($start, $plan->billing_interval, (int) ($plan->billing_interval_count ?? 1));
                $subscription = Subscription::query()->create([
                    'tenant_id' => $tenant->id,
                    'plan_id' => $plan->id,
                    'status' => SubscriptionStatus::Active,
                    'source' => SubscriptionSource::Payment,
                    'current_period_started_at' => $start,
                    'current_period_ends_at' => $end,
                    'provider_name' => $order->provider->value,
                    'created_by' => $actor?->id,
                    'updated_by' => $actor?->id,
                ]);
                $this->recordEvent($subscription, SubscriptionEventType::Created, null, $subscription->status, $actor, 'Payment activation', ['payment_order_uuid' => $order->uuid]);
                $this->recordEvent($subscription, SubscriptionEventType::Activated, null, $subscription->status, $actor, 'Payment activation', ['payment_order_uuid' => $order->uuid, 'period_end' => $end->toIso8601String()]);
                $source = SubscriptionPeriodSource::OnlinePayment;
                $type = 'online_payment_activation';
            } elseif ($subscription->status === SubscriptionStatus::Trialing) {
                $start = $now;
                $end = $this->periods->periodEnd($start, $plan->billing_interval, (int) ($plan->billing_interval_count ?? 1));
                $subscription->update($this->activeSnapshotPayload($plan, SubscriptionSource::Payment, $start, $end, $actor, ['provider_name' => $order->provider->value]));
                $this->recordEvent($subscription, SubscriptionEventType::Activated, $previousStatus, $subscription->status, $actor, 'Trial converted via payment', ['payment_order_uuid' => $order->uuid, 'period_end' => $end->toIso8601String()]);
                $source = SubscriptionPeriodSource::OnlinePayment;
                $type = 'trial_conversion_payment';
            } elseif ($samePlan && $stillActive) {
                $start = $this->periods->renewalStart($now, $subscription->current_period_ends_at, true);
                $end = $this->periods->periodEnd($start, $plan->billing_interval, (int) ($plan->billing_interval_count ?? 1));
                $payload = $this->activeSnapshotPayload($plan, SubscriptionSource::Payment, $subscription->current_period_started_at ?? $start, $end, $actor, ['provider_name' => $order->provider->value]);
                $subscription->update($payload);
                $this->recordEvent($subscription, SubscriptionEventType::PaymentRenewed, $previousStatus, $subscription->status, $actor, 'Renewal via payment', ['payment_order_uuid' => $order->uuid, 'period_start' => $start->toIso8601String(), 'period_end' => $end->toIso8601String()]);
                $source = SubscriptionPeriodSource::VerifiedPaymentRenewal;
                $type = 'verified_payment_renewal';
            } else {
                $start = $now;
                $end = $this->periods->periodEnd($start, $plan->billing_interval, (int) ($plan->billing_interval_count ?? 1));
                $subscription->update($this->activeSnapshotPayload($plan, SubscriptionSource::Payment, $start, $end, $actor, ['provider_name' => $order->provider->value]));
                if ($previousPlanId !== $plan->id) {
                    $this->recordEvent($subscription, SubscriptionEventType::PlanChanged, $previousStatus, $subscription->status, $actor, 'Plan changed via payment', ['previous_plan_id' => $previousPlanId, 'new_plan_id' => $plan->id, 'payment_order_uuid' => $order->uuid]);
                }
                $this->recordEvent($subscription, SubscriptionEventType::Activated, $previousStatus, $subscription->status, $actor, 'Activated via payment', ['payment_order_uuid' => $order->uuid, 'period_end' => $end->toIso8601String()]);
                $source = SubscriptionPeriodSource::OnlinePayment;
                $type = 'online_payment_activation';
            }

            $period = $this->recordPeriod(
                $subscription,
                $plan,
                $type,
                $source,
                $start,
                $end,
                amountMinor: (int) $order->amount_minor,
                currency: strtoupper((string) $order->currency),
                payment: $payment,
                paymentOrder: $order,
                reason: 'Verified payment',
                idempotencyKey: 'payment_order:'.$order->uuid,
                externalReference: $order->provider_order_id,
                metadata: ['provider' => $order->provider->value, 'provider_mode' => $order->provider_mode->value, 'payment_uuid' => $payment?->uuid],
            );

            $this->audit->log(AuditAction::SubscriptionActivated, $subscription, $tenant->id, [
                'source' => SubscriptionSource::Payment->value,
                'payment_order_uuid' => $order->uuid,
                'payment_uuid' => $payment?->uuid,
                'subscription_period_uuid' => $period->uuid,
                'plan_code' => $plan->code,
            ], $actor);
            $this->markPaymentRequiredRequestsFulfilled($tenant, $plan, $order, $period);
            $this->entitlements->clearCache();

            return $subscription->fresh(['plan.entitlements']);
        });
    }

    public function transition(Subscription $subscription, SubscriptionStatus $to, ?User $actor = null, ?string $reason = null): Subscription
    {
        return match ($to) {
            SubscriptionStatus::Active => $this->activate($subscription, $actor ?? throw ValidationException::withMessages(['actor' => 'Actor required.']), reason: $reason),
            SubscriptionStatus::Grace => $this->enterGrace($subscription, $actor ?? throw ValidationException::withMessages(['actor' => 'Actor required.']), reason: $reason),
            SubscriptionStatus::PastDue => $this->markPastDue($subscription, $actor, $reason),
            SubscriptionStatus::Expired => $this->expire($subscription, $actor, $reason),
            SubscriptionStatus::Cancelled => $this->cancelImmediately($subscription, $actor ?? throw ValidationException::withMessages(['actor' => 'Actor required.']), $reason),
            default => throw ValidationException::withMessages(['status' => 'Transition not supported directly.']),
        };
    }

    public function recordEvent(Subscription $subscription, SubscriptionEventType $type, ?SubscriptionStatus $previous, ?SubscriptionStatus $new, ?User $actor, ?string $reason = null, array $metadata = []): SubscriptionEvent
    {
        return SubscriptionEvent::query()->create([
            'subscription_id' => $subscription->id,
            'tenant_id' => $subscription->tenant_id,
            'event_type' => $type->value,
            'previous_status' => $previous?->value,
            'new_status' => $new?->value,
            'effective_at' => now(),
            'actor_user_id' => $actor?->id,
            'reason' => $reason,
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);
    }

    /** @return array{subscription: Subscription, period: SubscriptionPeriod} */
    private function activateSnapshotWithPeriod(
        Tenant $tenant,
        ?Subscription $subscription,
        Plan $plan,
        SubscriptionSource $snapshotSource,
        Carbon $start,
        Carbon $end,
        ?User $actor,
        ?string $reason,
        string $periodType,
        SubscriptionPeriodSource $periodSource,
        SubscriptionEventType $eventType,
        AuditAction $auditAction,
        ?int $amountMinor = null,
        ?string $currency = null,
        ?string $offlineReference = null,
        ?string $paymentMethod = null,
        ?string $note = null,
        ?string $idempotencyKey = null,
        array $metadata = [],
    ): array {
        $this->assertValidPeriod($start, $end);
        $previousStatus = $subscription?->status;
        $previousPlanId = $subscription?->plan_id;

        if ($subscription === null) {
            $subscription = Subscription::query()->create($this->activeSnapshotPayload($plan, $snapshotSource, $start, $end, $actor, ['tenant_id' => $tenant->id, 'created_by' => $actor?->id]));
            $this->recordEvent($subscription, SubscriptionEventType::Created, null, $subscription->status, $actor, $reason);
        } else {
            $subscription->update($this->activeSnapshotPayload($plan, $snapshotSource, $start, $end, $actor));
        }

        if ($previousPlanId !== null && $previousPlanId !== $plan->id) {
            $this->recordEvent($subscription, SubscriptionEventType::PlanChanged, $previousStatus, $subscription->status, $actor, $reason, ['previous_plan_id' => $previousPlanId, 'new_plan_id' => $plan->id, 'period_type' => $periodType]);
        }

        $this->recordEvent($subscription, $eventType, $previousStatus, $subscription->status, $actor, $reason, array_merge($metadata, [
            'period_start' => $start->toIso8601String(),
            'period_end' => $end->toIso8601String(),
            'period_source' => $periodSource->value,
        ]));
        $period = $this->recordPeriod($subscription, $plan, $periodType, $periodSource, $start, $end, amountMinor: $amountMinor, currency: $currency, offlineReference: $offlineReference, paymentMethod: $paymentMethod, createdBy: $actor, reason: $reason, note: $note, idempotencyKey: $idempotencyKey, metadata: $metadata);
        $this->audit->log($auditAction, $subscription, $tenant->id, [
            'plan_code' => $plan->code,
            'source' => $snapshotSource->value,
            'period_type' => $periodType,
            'period_start' => $start->toIso8601String(),
            'period_end' => $end->toIso8601String(),
            'subscription_period_uuid' => $period->uuid,
            'previous_plan_id' => $previousPlanId,
            'new_plan_id' => $plan->id,
            'previous_status' => $previousStatus?->value,
            'new_status' => $subscription->status->value,
        ], $actor);
        $this->entitlements->clearCache();

        return ['subscription' => $subscription, 'period' => $period];
    }

    private function activateSnapshot(Tenant $tenant, Subscription $subscription, Plan $plan, SubscriptionSource $snapshotSource, Carbon $start, Carbon $end, ?User $actor, ?string $reason, string $periodType, SubscriptionPeriodSource $periodSource, SubscriptionEventType $eventType, AuditAction $auditAction, array $metadata = []): Subscription
    {
        return $this->activateSnapshotWithPeriod($tenant, $subscription, $plan, $snapshotSource, $start, $end, $actor, $reason, $periodType, $periodSource, $eventType, $auditAction, metadata: $metadata)['subscription']->fresh(['plan.entitlements']);
    }

    private function recordPeriod(Subscription $subscription, Plan $plan, string $periodType, SubscriptionPeriodSource $source, Carbon $startsAt, Carbon $endsAt, SubscriptionPeriodStatus $status = SubscriptionPeriodStatus::Active, ?int $amountMinor = null, ?string $currency = null, ?Payment $payment = null, ?PaymentOrder $paymentOrder = null, ?string $offlineReference = null, ?string $paymentMethod = null, ?User $createdBy = null, ?string $reason = null, ?string $note = null, ?string $idempotencyKey = null, ?string $externalReference = null, array $metadata = []): SubscriptionPeriod
    {
        if ($idempotencyKey !== null) {
            $existing = SubscriptionPeriod::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return SubscriptionPeriod::query()->create([
            'tenant_id' => $subscription->tenant_id,
            'subscription_id' => $subscription->id,
            'plan_id' => $plan->id,
            'period_type' => $periodType,
            'source' => $source->value,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => $status->value,
            'amount_minor' => $amountMinor,
            'currency' => $currency !== null ? strtoupper($currency) : null,
            'payment_id' => $payment?->id,
            'payment_order_id' => $paymentOrder?->id,
            'offline_payment_reference' => $offlineReference,
            'payment_method' => $paymentMethod,
            'reason' => $reason,
            'note' => $note,
            'created_by' => $createdBy?->id,
            'idempotency_key' => $idempotencyKey,
            'external_reference' => $externalReference,
            'metadata' => $metadata === [] ? null : $metadata,
        ]);
    }

    /** @return array<string, mixed> */
    private function activeSnapshotPayload(Plan $plan, SubscriptionSource $source, Carbon $start, Carbon $end, ?User $actor, array $extra = []): array
    {
        return array_merge([
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'source' => $source,
            'current_period_started_at' => $start,
            'current_period_ends_at' => $end,
            'trial_started_at' => null,
            'trial_ends_at' => null,
            'grace_ends_at' => null,
            'cancel_at_period_end' => false,
            'cancelled_at' => null,
            'expired_at' => null,
            'updated_by' => $actor?->id,
        ], $extra);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function resolveRenewalPeriod(Subscription $subscription, int $months, ?Carbon $startAt, ?Carbon $endAt): array
    {
        $now = now();
        $effective = $subscription->effectiveStatus($now);
        $stillActive = in_array($effective, [SubscriptionStatus::Active, SubscriptionStatus::Grace], true)
            && $subscription->current_period_ends_at !== null
            && $subscription->current_period_ends_at->greaterThan($now);
        $start = $startAt?->copy() ?? $this->periods->renewalStart($now, $subscription->current_period_ends_at, $stillActive);
        $end = $endAt?->copy() ?? $start->copy()->addMonthsNoOverflow($this->safeMonths($months));
        $this->assertValidPeriod($start, $end);

        return [$start, $end];
    }

    private function statusOnlyTransition(Subscription $subscription, SubscriptionStatus $status, SubscriptionEventType $event, AuditAction $auditAction, ?User $actor, ?string $reason): Subscription
    {
        return DB::transaction(function () use ($subscription, $status, $event, $auditAction, $actor, $reason): Subscription {
            $locked = $this->lockSubscription($subscription);
            $previous = $locked->status;
            $locked->update(['status' => $status, 'updated_by' => $actor?->id]);
            $this->recordEvent($locked, $event, $previous, $locked->status, $actor, $reason);
            $this->audit->log($auditAction, $locked, $locked->tenant_id, [], $actor);
            $this->entitlements->clearCache();

            return $locked->fresh(['plan.entitlements']);
        });
    }

    private function fulfillPlanRequest(TenantPlanChangeRequest $request, User $actor, PlanChangeFulfillmentMode $mode, SubscriptionPeriod $period, ?OfflinePayment $offlinePayment = null): void
    {
        $request->update([
            'status' => PlanChangeRequestStatus::Fulfilled->value,
            'reviewed_by' => $actor->id,
            'reviewed_at' => $request->reviewed_at ?? now(),
            'approved_by' => $request->approved_by ?? $actor->id,
            'approved_at' => $request->approved_at ?? now(),
            'fulfillment_mode' => $mode->value,
            'payment_required' => false,
            'activated_at' => now(),
            'offline_payment_id' => $offlinePayment?->id,
            'subscription_period_id' => $period->id,
        ]);
        $this->audit->log(AuditAction::PlanChangeApproved, $request->fresh(), $request->tenant_id, [
            'requested_plan_id' => $request->requested_plan_id,
            'fulfillment_mode' => $mode->value,
            'subscription_period_uuid' => $period->uuid,
        ], $actor);
    }

    private function markPaymentRequiredRequestsFulfilled(Tenant $tenant, Plan $plan, PaymentOrder $order, SubscriptionPeriod $period): void
    {
        if (! Schema::hasTable('tenant_plan_change_requests') || ! Schema::hasColumn('tenant_plan_change_requests', 'payment_required')) {
            return;
        }

        TenantPlanChangeRequest::query()
            ->where('tenant_id', $tenant->id)
            ->where('requested_plan_id', $plan->id)
            ->where('status', PlanChangeRequestStatus::PaymentRequired->value)
            ->where('payment_required', true)
            ->lockForUpdate()
            ->get()
            ->each(function (TenantPlanChangeRequest $request) use ($order, $period): void {
                $request->update([
                    'status' => PlanChangeRequestStatus::Fulfilled->value,
                    'fulfillment_mode' => PlanChangeFulfillmentMode::OnlinePayment->value,
                    'payment_required' => false,
                    'activated_at' => now(),
                    'payment_order_id' => $order->id,
                    'subscription_period_id' => $period->id,
                ]);
            });
    }

    private function lockSubscription(Subscription $subscription): Subscription
    {
        return Subscription::query()->whereKey($subscription->id)->with(['tenant', 'plan'])->lockForUpdate()->firstOrFail();
    }

    private function assertActivePlan(Plan $plan): void
    {
        if ($plan->status !== PlanStatus::Active) {
            throw ValidationException::withMessages(['plan' => 'Selected plan must be active.']);
        }
    }

    private function assertPlanCanBeActivated(Plan $plan): void
    {
        $this->assertActivePlan($plan);
        if ($plan->code === 'trial') {
            throw ValidationException::withMessages(['plan' => 'Use the trial action for the Trial plan.']);
        }
    }

    private function assertTenantCanReceiveBillingActivation(Tenant $tenant): void
    {
        if (! $tenant->allowsTenantAccess()) {
            throw ValidationException::withMessages(['tenant' => 'Billing renewal does not reactivate suspended, archived or deleted tenants. Restore the tenant lifecycle first.']);
        }
    }

    private function assertValidPeriod(Carbon $start, Carbon $end): void
    {
        if ($end->lessThanOrEqualTo($start)) {
            throw ValidationException::withMessages(['period' => 'The subscription end date must be after the start date.']);
        }
        if ($start->lessThan(now()->subYear()) || $start->greaterThan(now()->addYear())) {
            throw ValidationException::withMessages(['period' => 'The subscription start date is outside the allowed correction window.']);
        }
        if ($end->greaterThan($start->copy()->addYearsNoOverflow(5))) {
            throw ValidationException::withMessages(['period' => 'Subscription periods cannot exceed five years.']);
        }
    }

    private function assertDayRange(int $days, string $field): void
    {
        if ($days < 1 || $days > 365) {
            throw ValidationException::withMessages([$field => 'Days must be between 1 and 365.']);
        }
    }

    private function safeMonths(int $months): int
    {
        if (! in_array($months, [1, 3, 6, 12], true)) {
            throw ValidationException::withMessages(['duration' => 'Choose 1, 3, 6 or 12 months, or provide a custom end date.']);
        }

        return $months;
    }

    /** @return array<string, mixed> */
    private function snapshotValues(Subscription $subscription): array
    {
        return [
            'plan_id' => $subscription->plan_id,
            'status' => $subscription->status->value,
            'source' => $subscription->source->value,
            'trial_started_at' => $subscription->trial_started_at?->toIso8601String(),
            'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'current_period_started_at' => $subscription->current_period_started_at?->toIso8601String(),
            'current_period_ends_at' => $subscription->current_period_ends_at?->toIso8601String(),
            'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
            'cancel_at_period_end' => $subscription->cancel_at_period_end,
            'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
            'expired_at' => $subscription->expired_at?->toIso8601String(),
        ];
    }
}
