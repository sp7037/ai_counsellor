<?php

namespace App\Services\Billing;

use App\Enums\Audit\AuditAction;
use App\Enums\Billing\OfflinePaymentMethod;
use App\Enums\Billing\PlanChangeFulfillmentMode;
use App\Enums\Billing\PlanChangeRequestStatus;
use App\Enums\Billing\PlanStatus;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantPlanChangeRequest;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PlanChangeRequestService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SubscriptionLifecycleService $subscriptions,
    ) {}

    public function isAvailable(): bool
    {
        return Schema::hasTable('tenant_plan_change_requests');
    }

    public function pendingForTenant(Tenant $tenant): ?TenantPlanChangeRequest
    {
        return $this->activeForTenant($tenant);
    }

    public function activeForTenant(Tenant $tenant): ?TenantPlanChangeRequest
    {
        if (! $this->isAvailable()) {
            return null;
        }

        return TenantPlanChangeRequest::query()
            ->with('requestedPlan')
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', [
                PlanChangeRequestStatus::Pending->value,
                PlanChangeRequestStatus::PaymentRequired->value,
            ])
            ->latest('id')
            ->first();
    }

    /** @return Collection<int, TenantPlanChangeRequest> */
    public function pendingRequests(): Collection
    {
        if (! $this->isAvailable()) {
            return collect();
        }

        return TenantPlanChangeRequest::query()
            ->with(['tenant.subscription.plan', 'requester', 'currentPlan', 'requestedPlan', 'reviewer'])
            ->where('status', PlanChangeRequestStatus::Pending->value)
            ->latest('id')
            ->get();
    }

    public function submit(Tenant $tenant, User $requester, Plan $requestedPlan, ?string $reason = null): TenantPlanChangeRequest
    {
        if (! $this->isAvailable()) {
            throw ValidationException::withMessages([
                'requested_plan_id' => 'Plan change requests are not available yet. Contact the platform administrator.',
            ]);
        }

        $this->assertActivePlan($requestedPlan);

        if (TenantPlanChangeRequest::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', [PlanChangeRequestStatus::Pending->value, PlanChangeRequestStatus::PaymentRequired->value])
            ->exists()) {
            throw ValidationException::withMessages([
                'requested_plan_id' => 'A plan change request is already awaiting review or payment.',
            ]);
        }

        $subscription = $tenant->subscription()->with('plan')->first();
        $currentPlan = $subscription?->plan;

        if ($currentPlan !== null && $currentPlan->id === $requestedPlan->id) {
            throw ValidationException::withMessages([
                'requested_plan_id' => 'Select a different plan from your current plan.',
            ]);
        }

        $direction = $this->directionFor($currentPlan, $requestedPlan);

        return DB::transaction(function () use ($tenant, $requester, $requestedPlan, $reason, $currentPlan, $direction): TenantPlanChangeRequest {
            $request = TenantPlanChangeRequest::query()->create([
                'tenant_id' => $tenant->id,
                'requested_by' => $requester->id,
                'current_plan_id' => $currentPlan?->id,
                'requested_plan_id' => $requestedPlan->id,
                'direction' => $direction,
                'reason' => $reason,
                'status' => PlanChangeRequestStatus::Pending->value,
            ]);

            $this->audit->log(AuditAction::PlanChangeRequested, $request, $tenant->id, [
                'current_plan_id' => $currentPlan?->id,
                'requested_plan_id' => $requestedPlan->id,
                'direction' => $direction,
            ], $requester);

            return $request;
        });
    }

    public function approve(TenantPlanChangeRequest $request, User $reviewer, ?string $adminNote = null): TenantPlanChangeRequest
    {
        return $this->approvePaymentRequired($request, $reviewer, $adminNote);
    }

    public function approvePaymentRequired(TenantPlanChangeRequest $request, User $reviewer, ?string $decisionNote = null): TenantPlanChangeRequest
    {
        $this->ensurePending($request);

        return DB::transaction(function () use ($request, $reviewer, $decisionNote): TenantPlanChangeRequest {
            $request->update([
                'status' => PlanChangeRequestStatus::PaymentRequired->value,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'approved_by' => $reviewer->id,
                'approved_at' => now(),
                'admin_note' => $decisionNote,
                'decision_note' => $decisionNote,
                'fulfillment_mode' => PlanChangeFulfillmentMode::PaymentRequired->value,
                'payment_required' => true,
            ]);

            $this->audit->log(AuditAction::PlanChangeApproved, $request->fresh(), $request->tenant_id, [
                'requested_plan_id' => $request->requested_plan_id,
                'fulfillment_mode' => PlanChangeFulfillmentMode::PaymentRequired->value,
            ], $reviewer);

            return $request->fresh(['requestedPlan', 'tenant']);
        });
    }

    public function approveComplimentary(
        TenantPlanChangeRequest $request,
        User $reviewer,
        Carbon $startsAt,
        Carbon $endsAt,
        string $reason,
    ): TenantPlanChangeRequest {
        $this->ensurePending($request);

        $this->subscriptions->grantComplimentaryAccess(
            $request->tenant,
            $request->requestedPlan,
            $reviewer,
            $startsAt,
            $endsAt,
            $reason,
            $request,
        );

        return $request->fresh(['requestedPlan', 'tenant', 'subscriptionPeriod']);
    }

    public function approveOfflinePayment(
        TenantPlanChangeRequest $request,
        User $reviewer,
        Carbon $startsAt,
        Carbon $endsAt,
        int $amountMinor,
        string $currency,
        OfflinePaymentMethod|string $paymentMethod,
        string $reference,
        Carbon $paidAt,
        ?string $note = null,
        ?string $reason = null,
    ): TenantPlanChangeRequest {
        $this->ensurePending($request);

        $this->subscriptions->recordOfflinePaymentAndActivate(
            $request->tenant,
            $request->requestedPlan,
            $reviewer,
            $startsAt,
            $endsAt,
            $amountMinor,
            $currency,
            $paymentMethod,
            $reference,
            $paidAt,
            $note,
            $reason,
            $request,
        );

        return $request->fresh(['requestedPlan', 'tenant', 'subscriptionPeriod', 'offlinePayment']);
    }

    public function reject(TenantPlanChangeRequest $request, User $reviewer, ?string $adminNote = null): TenantPlanChangeRequest
    {
        if (! in_array($request->status, [PlanChangeRequestStatus::Pending, PlanChangeRequestStatus::PaymentRequired], true)) {
            throw ValidationException::withMessages(['status' => 'Only pending or payment-required requests can be rejected.']);
        }

        $request->update([
            'status' => PlanChangeRequestStatus::Rejected->value,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'rejected_by' => $reviewer->id,
            'rejected_at' => now(),
            'admin_note' => $adminNote,
            'decision_note' => $adminNote,
            'payment_required' => false,
        ]);

        $this->audit->log(AuditAction::PlanChangeRejected, $request->fresh(), $request->tenant_id, ['admin_note' => $adminNote], $reviewer);

        return $request->fresh();
    }

    private function ensurePending(TenantPlanChangeRequest $request): void
    {
        if ($request->status !== PlanChangeRequestStatus::Pending) {
            throw ValidationException::withMessages(['status' => 'Only pending requests can be processed.']);
        }
    }

    private function assertActivePlan(Plan $plan): void
    {
        if ($plan->status !== PlanStatus::Active) {
            throw ValidationException::withMessages(['requested_plan_id' => 'The requested plan must be active.']);
        }
    }

    private function directionFor(?Plan $current, Plan $requested): string
    {
        if ($current === null) {
            return 'assign';
        }

        if ($requested->display_order > $current->display_order
            || ($requested->display_order === $current->display_order && $requested->amount_minor > $current->amount_minor)) {
            return 'upgrade';
        }

        if ($requested->display_order < $current->display_order
            || ($requested->display_order === $current->display_order && $requested->amount_minor < $current->amount_minor)) {
            return 'downgrade';
        }

        return 'change';
    }
}
