<?php

use App\Enums\Billing\OfflinePaymentMethod;
use App\Enums\Billing\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Billing\EntitlementResolver;
use App\Services\Billing\SubscriptionLifecycleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.platform')] class extends Component {
    public Tenant $tenant;

    public ?int $plan_id = null;
    public string $reason = '';
    public string $selected_action = 'change_plan_only';
    public string $duration = '1';
    public ?string $start_date = null;
    public ?string $custom_end_date = null;
    public int $trial_extension_days = 7;
    public string $offline_amount = '';
    public string $offline_currency = 'INR';
    public string $offline_payment_method = 'bank_transfer';
    public string $offline_reference = '';
    public ?string $offline_paid_at = null;
    public string $internal_note = '';
    public string $confirmation = '';

    public function mount(Tenant $tenant): void
    {
        Gate::authorize('view', $tenant);
        $this->tenant = $tenant->load('subscription.plan');
        $this->plan_id = $this->tenant->subscription?->plan_id;
        $this->start_date = now()->toDateString();
        $this->offline_paid_at = now()->toDateString();
    }

    public function with(EntitlementResolver $entitlements): array
    {
        $subscription = $entitlements->subscriptionFor($this->tenant)?->load([
            'plan.entitlements',
            'events' => fn ($q) => $q->latest('created_at')->limit(15),
            'periods' => fn ($q) => $q->with(['plan', 'creator', 'paymentOrder', 'offlinePayment'])->latest('starts_at')->limit(20),
        ]);

        return [
            'subscription' => $subscription,
            'effectiveStatus' => $subscription?->effectiveStatus(),
            'hasOperationalAccess' => $subscription !== null && $subscription->effectiveStatus()->allowsOperationalAccess(),
            'plans' => Plan::query()->where('status', 'active')->orderBy('display_order')->get(),
            'usage' => $entitlements->usageSummary($this->tenant),
            'paymentMethods' => OfflinePaymentMethod::cases(),
        ];
    }

    public function assignTrial(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validateAssignmentRules();

        if ($this->tenant->subscription !== null) {
            $this->addError('subscription', 'Tenant already has a subscription. Use extend trial or renewal actions.');
            return;
        }

        $lifecycle->startTrial($this->tenant, Plan::query()->findOrFail($this->plan_id), auth()->user(), reason: $this->reason);
        $this->afterMutation('Trial subscription assigned.');
    }

    public function assignPlan(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validateAssignmentRules();

        if ($this->tenant->subscription()->exists()) {
            $this->addError('subscription', 'Use explicit renewal, upgrade, complimentary or offline payment actions for existing subscriptions.');
            return;
        }

        $lifecycle->assignPlan($this->tenant, Plan::query()->findOrFail($this->plan_id), auth()->user(), $this->reason);
        $this->afterMutation('Subscription assigned and activated.');
    }

    public function changePlan(SubscriptionLifecycleService $lifecycle): void
    {
        $this->changePlanOnly($lifecycle);
    }

    public function changePlanOnly(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validateAssignmentRules();
        $subscription = $this->subscriptionOrError();
        if (! $subscription) {
            return;
        }

        $plan = Plan::query()->findOrFail($this->plan_id);
        if ($subscription->plan_id === $plan->id) {
            $this->addError('plan_id', 'Select a different plan to change the subscription.');
            return;
        }

        $lifecycle->changePlanOnly($subscription, $plan, auth()->user(), $this->reason);
        $this->afterMutation('Plan changed only. Subscription time and access status were not renewed.');
    }

    public function renewCurrentPlan(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validatePeriodRules(requirePlan: false);
        $subscription = $this->subscriptionOrError();
        if (! $subscription) {
            return;
        }

        [$months, $start, $end] = $this->periodInputs();
        if ($start !== null && $start->isSameDay(now())) {
            $start = null;
        }
        if ($start !== null && $subscription->current_period_ends_at !== null && $subscription->current_period_ends_at->isFuture() && $start->lessThanOrEqualTo($subscription->current_period_ends_at)) {
            $start = null;
        }
        $lifecycle->renew($subscription, auth()->user(), $months, $start, $end, $this->reason);
        $this->afterMutation('Subscription renewed.');
    }

    public function upgradeAndRenew(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validatePeriodRules(requirePlan: true);
        $subscription = $this->subscriptionOrError();
        if (! $subscription) {
            return;
        }

        [$months, $start, $end] = $this->periodInputs();
        $plan = Plan::query()->findOrFail($this->plan_id);
        $lifecycle->upgradeAndRenew($subscription, $plan, auth()->user(), $months, $start, $end, $this->reason);
        $this->afterMutation('Plan upgraded and subscription renewed.');
    }

    public function extendTrial(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validate([
            'trial_extension_days' => ['required', 'integer', 'min:1', 'max:365'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $subscription = $this->subscriptionOrError();
        if (! $subscription) {
            return;
        }

        $lifecycle->extendTrial($subscription, $this->trial_extension_days, auth()->user(), $this->reason);
        $this->afterMutation('Trial extended.');
    }

    public function grantComplimentary(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validatePeriodRules(requirePlan: true);
        [$months, $start, $end] = $this->periodInputs(requireExplicitStart: true);
        $lifecycle->grantComplimentaryAccess($this->tenant, Plan::query()->findOrFail($this->plan_id), auth()->user(), $start ?? now(), $end ?? now()->addMonthsNoOverflow($months), $this->reason);
        $this->afterMutation('Complimentary access granted. No payment record was created.');
    }

    public function recordOfflinePayment(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validatePeriodRules(requirePlan: true);
        $this->validate([
            'offline_amount' => ['required', 'numeric', 'min:0'],
            'offline_currency' => ['required', 'string', 'size:3'],
            'offline_payment_method' => ['required', 'in:bank_transfer,upi,cash,cheque,other'],
            'offline_reference' => ['required', 'string', 'max:128'],
            'offline_paid_at' => ['required', 'date'],
            'internal_note' => ['nullable', 'string', 'max:1000'],
        ]);

        [$months, $start, $end] = $this->periodInputs(requireExplicitStart: true);
        $amountMinor = (int) round(((float) $this->offline_amount) * 100);
        $lifecycle->recordOfflinePaymentAndActivate(
            $this->tenant,
            Plan::query()->findOrFail($this->plan_id),
            auth()->user(),
            $start ?? now(),
            $end ?? now()->addMonthsNoOverflow($months),
            $amountMinor,
            strtoupper($this->offline_currency),
            $this->offline_payment_method,
            $this->offline_reference,
            Carbon::parse($this->offline_paid_at),
            $this->internal_note ?: null,
            $this->reason,
        );
        $this->afterMutation('Offline payment recorded and subscription activated.');
    }

    public function adminCorrection(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validatePeriodRules(requirePlan: true);
        $this->validate(['confirmation' => ['required', 'string', 'in:CONFIRM CORRECTION']]);
        $subscription = $this->subscriptionOrError();
        if (! $subscription) {
            return;
        }

        [$months, $start, $end] = $this->periodInputs(requireExplicitStart: true);
        $lifecycle->adminCorrection($subscription, Plan::query()->findOrFail($this->plan_id), auth()->user(), $start ?? now(), $end ?? now()->addMonthsNoOverflow($months), $this->reason, $this->confirmation);
        $this->afterMutation('Administrative correction applied.');
    }

    public function cancelAtPeriodEnd(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validate(['reason' => ['required', 'string', 'max:1000']]);
        $subscription = $this->subscriptionOrError();
        if ($subscription) {
            $lifecycle->scheduleCancelAtPeriodEnd($subscription, auth()->user(), $this->reason);
            $this->afterMutation('Cancellation scheduled at period end.');
        }
    }

    public function cancelSubscription(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validate(['reason' => ['required', 'string', 'max:1000']]);
        $subscription = $this->subscriptionOrError();
        if ($subscription) {
            $lifecycle->cancelImmediately($subscription, auth()->user(), $this->reason);
            $this->afterMutation('Subscription cancelled immediately.');
        }
    }

    public function activate(SubscriptionLifecycleService $lifecycle): void
    {
        $this->renewCurrentPlan($lifecycle);
    }

    public function enterGrace(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validate(['reason' => ['required', 'string', 'max:1000']]);
        $subscription = $this->subscriptionOrError();
        if ($subscription) {
            $lifecycle->enterGrace($subscription, auth()->user(), reason: $this->reason);
            $this->afterMutation('Grace period applied.');
        }
    }

    public function expire(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validate(['reason' => ['required', 'string', 'max:1000']]);
        $subscription = $this->subscriptionOrError();
        if ($subscription) {
            $lifecycle->expire($subscription, auth()->user(), $this->reason);
            $this->afterMutation('Subscription expired.');
        }
    }

    public function restore(SubscriptionLifecycleService $lifecycle): void
    {
        Gate::authorize('manage', Subscription::class);
        $this->validate(['reason' => ['required', 'string', 'max:1000']]);
        $subscription = $this->subscriptionOrError();
        if ($subscription) {
            $lifecycle->reactivate($subscription, auth()->user(), reason: $this->reason);
            $this->afterMutation('Subscription reactivated.');
        }
    }

    private function validateAssignmentRules(): void
    {
        $this->validate([
            'plan_id' => ['required', 'exists:plans,id'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
    }

    private function validatePeriodRules(bool $requirePlan): void
    {
        $rules = [
            'duration' => ['required', 'in:1,3,6,12,custom'],
            'start_date' => ['nullable', 'date'],
            'custom_end_date' => ['required_if:duration,custom', 'nullable', 'date', 'after:start_date'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
        if ($requirePlan) {
            $rules['plan_id'] = ['required', 'exists:plans,id'];
        }
        $this->validate($rules);
    }

    private function subscriptionOrError(): ?Subscription
    {
        $subscription = $this->tenant->subscription()->first();
        if ($subscription === null) {
            $this->addError('subscription', 'No subscription exists for this action.');
        }

        return $subscription;
    }

    /** @return array{0:int,1:?Carbon,2:?Carbon} */
    private function periodInputs(bool $requireExplicitStart = false): array
    {
        $months = $this->duration === 'custom' ? 1 : (int) $this->duration;
        $start = $this->start_date ? Carbon::parse($this->start_date)->startOfDay() : null;
        if ($requireExplicitStart && $start === null) {
            $start = now();
        }
        $end = $this->duration === 'custom' && $this->custom_end_date
            ? Carbon::parse($this->custom_end_date)->endOfDay()
            : null;

        return [$months, $start, $end];
    }

    private function afterMutation(string $message): void
    {
        $this->tenant->refresh()->load('subscription.plan');
        $this->plan_id = $this->tenant->subscription?->plan_id;
        $this->reset('reason', 'offline_amount', 'offline_reference', 'internal_note', 'confirmation');
        $this->start_date = now()->toDateString();
        $this->custom_end_date = null;
        $this->offline_paid_at = now()->toDateString();
        session()->flash('status', $message);
    }
}; ?>

<x-slot:heading>{{ $tenant->name }} - Subscription</x-slot:heading>
<x-slot:actions>
    <flux:button href="{{ route('platform.tenants.show', $tenant) }}" wire:navigate variant="ghost" size="sm">Back to tenant</flux:button>
</x-slot:actions>

<div class="grid gap-6">
    @if (session('status'))
        <x-subscription-notice variant="info">{{ session('status') }}</x-subscription-notice>
    @endif

    @error('subscription')
        <x-subscription-notice variant="danger">{{ $message }}</x-subscription-notice>
    @enderror

    <div class="grid gap-6 lg:grid-cols-2">
        <flux:card class="grid gap-4">
            <flux:heading size="md">Current subscription</flux:heading>

            @if ($subscription)
                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div><dt class="text-zinc-500">Stored status</dt><dd class="font-medium text-white">{{ $subscription->status->label() }}</dd></div>
                    <div><dt class="text-zinc-500">Effective status</dt><dd class="font-medium text-white">{{ $effectiveStatus?->label() }}</dd></div>
                    <div><dt class="text-zinc-500">Plan</dt><dd class="font-medium text-white">{{ $subscription->plan->name }}</dd></div>
                    <div><dt class="text-zinc-500">Source</dt><dd>{{ $subscription->source->label() }}</dd></div>
                    <div><dt class="text-zinc-500">Trial start</dt><dd>{{ $subscription->trial_started_at?->format('d M Y H:i') ?? '-' }}</dd></div>
                    <div><dt class="text-zinc-500">Trial end</dt><dd>{{ $subscription->trial_ends_at?->format('d M Y H:i') ?? '-' }}</dd></div>
                    <div><dt class="text-zinc-500">Period start</dt><dd>{{ $subscription->current_period_started_at?->format('d M Y H:i') ?? '-' }}</dd></div>
                    <div><dt class="text-zinc-500">Period end</dt><dd>{{ $subscription->current_period_ends_at?->format('d M Y H:i') ?? '-' }}</dd></div>
                    <div><dt class="text-zinc-500">Grace end</dt><dd>{{ $subscription->grace_ends_at?->format('d M Y H:i') ?? '-' }}</dd></div>
                    <div><dt class="text-zinc-500">Expired at</dt><dd>{{ $subscription->expired_at?->format('d M Y H:i') ?? '-' }}</dd></div>
                    <div><dt class="text-zinc-500">Cancellation</dt><dd>{{ $subscription->cancel_at_period_end ? 'At period end' : ($subscription->cancelled_at?->format('d M Y H:i') ?? '-') }}</dd></div>
                    <div><dt class="text-zinc-500">Next renewal/expiry</dt><dd>{{ ($subscription->current_period_ends_at ?? $subscription->trial_ends_at)?->format('d M Y H:i') ?? '-' }}</dd></div>
                    <div class="sm:col-span-2">
                        <dt class="text-zinc-500">Operational entitlements</dt>
                        <dd>@if ($hasOperationalAccess)<flux:badge color="green" size="sm">Active</flux:badge>@else<flux:badge color="red" size="sm">Restricted</flux:badge>@endif</dd>
                    </div>
                </dl>

                @if ($usage !== [])
                    <div class="mt-2 grid gap-2 border-t border-zinc-800 pt-4 text-sm">
                        <p class="text-xs uppercase tracking-wide text-zinc-500">Usage this period</p>
                        @foreach ($usage as $row)
                            <div class="flex justify-between text-zinc-300"><span>{{ $row['label'] }}</span><span>{{ $row['used'] }} / {{ $row['limit'] }}</span></div>
                        @endforeach
                    </div>
                @endif
            @else
                <flux:text class="text-zinc-400">No subscription assigned. Assign a trial or plan below.</flux:text>
            @endif
        </flux:card>

        <flux:card class="grid gap-4">
            <flux:heading size="md">{{ $subscription ? 'Subscription action' : 'Assign subscription' }}</flux:heading>

            @if (! $subscription)
                <flux:select wire:model="plan_id" label="Plan">
                    <option value="">Select plan</option>
                    @foreach ($plans as $plan)
                        <option value="{{ $plan->id }}">{{ $plan->name }} ({{ ucfirst($plan->billing_interval) }})</option>
                    @endforeach
                </flux:select>
                <flux:textarea wire:model="reason" label="Reason" rows="3" />
                <div class="flex flex-wrap gap-2">
                    <flux:button wire:click="assignTrial" size="sm" variant="primary">Assign trial</flux:button>
                    <flux:button wire:click="assignPlan" size="sm">Assign plan</flux:button>
                </div>
            @else
                <flux:select wire:model.live="selected_action" label="Action">
                    <option value="change_plan_only">Change plan only</option>
                    <option value="renew_current">Renew current plan</option>
                    <option value="upgrade_renew">Upgrade and renew</option>
                    <option value="extend_trial">Extend trial</option>
                    <option value="complimentary">Grant complimentary access</option>
                    <option value="offline_payment">Record offline payment and activate</option>
                    <option value="cancel_period_end">Cancel at period end</option>
                    <option value="cancel_now">Cancel immediately</option>
                    <option value="grace">Enter grace</option>
                    <option value="expire">Expire</option>
                    <option value="correction">Restore/correct lifecycle</option>
                </flux:select>

                @if (in_array($selected_action, ['change_plan_only', 'upgrade_renew', 'complimentary', 'offline_payment', 'correction'], true))
                    <flux:select wire:model="plan_id" label="Plan">
                        <option value="">Select plan</option>
                        @foreach ($plans as $plan)
                            <option value="{{ $plan->id }}">{{ $plan->name }} ({{ ucfirst($plan->billing_interval) }})</option>
                        @endforeach
                    </flux:select>
                @endif

                @if (in_array($selected_action, ['renew_current', 'upgrade_renew', 'complimentary', 'offline_payment', 'correction'], true))
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:input type="date" wire:model="start_date" label="Start date" />
                        <flux:select wire:model.live="duration" label="Duration">
                            <option value="1">1 month</option>
                            <option value="3">3 months</option>
                            <option value="6">6 months</option>
                            <option value="12">12 months</option>
                            <option value="custom">Custom end date</option>
                        </flux:select>
                    </div>
                    @if ($duration === 'custom')
                        <flux:input type="date" wire:model="custom_end_date" label="Custom end date" />
                    @endif
                @endif

                @if ($selected_action === 'extend_trial')
                    <flux:input type="number" min="1" max="365" wire:model="trial_extension_days" label="Extension days" />
                @endif

                @if ($selected_action === 'offline_payment')
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:input wire:model="offline_amount" label="Amount" />
                        <flux:input wire:model="offline_currency" label="Currency" maxlength="3" />
                        <flux:select wire:model="offline_payment_method" label="Payment method">
                            @foreach ($paymentMethods as $method)
                                <option value="{{ $method->value }}">{{ $method->label() }}</option>
                            @endforeach
                        </flux:select>
                        <flux:input type="date" wire:model="offline_paid_at" label="Payment date" />
                    </div>
                    <flux:input wire:model="offline_reference" label="Transaction/reference number" />
                    <flux:textarea wire:model="internal_note" label="Internal note" rows="2" />
                @endif

                @if ($selected_action === 'correction')
                    <flux:input wire:model="confirmation" label="Confirmation" placeholder="CONFIRM CORRECTION" />
                @endif

                <flux:textarea wire:model="reason" label="Reason (required for audit trail)" rows="3" />

                @if ($selected_action === 'change_plan_only')
                    <x-subscription-notice>Changing the plan does not renew an expired subscription.</x-subscription-notice>
                    <flux:button wire:click="changePlanOnly" size="sm" variant="primary">Change plan only</flux:button>
                @elseif ($selected_action === 'renew_current')
                    <x-subscription-notice>This will extend the current plan without changing plan.</x-subscription-notice>
                    <flux:button wire:click="renewCurrentPlan" size="sm" variant="primary">Renew current plan</flux:button>
                @elseif ($selected_action === 'upgrade_renew')
                    <x-subscription-notice>This changes the plan and activates access for the selected period.</x-subscription-notice>
                    <flux:button wire:click="upgradeAndRenew" size="sm" variant="primary">Upgrade and renew</flux:button>
                @elseif ($selected_action === 'extend_trial')
                    <flux:button wire:click="extendTrial" size="sm" variant="primary">Extend trial</flux:button>
                @elseif ($selected_action === 'complimentary')
                    <x-subscription-notice>No payment record will be created.</x-subscription-notice>
                    <flux:button wire:click="grantComplimentary" size="sm" variant="primary">Grant complimentary access</flux:button>
                @elseif ($selected_action === 'offline_payment')
                    <x-subscription-notice>This records an offline payment and activates the subscription.</x-subscription-notice>
                    <flux:button wire:click="recordOfflinePayment" size="sm" variant="primary">Record offline payment</flux:button>
                @elseif ($selected_action === 'cancel_period_end')
                    <flux:button wire:click="cancelAtPeriodEnd" size="sm" variant="danger">Cancel at period end</flux:button>
                @elseif ($selected_action === 'cancel_now')
                    <flux:button wire:click="cancelSubscription" size="sm" variant="danger">Cancel immediately</flux:button>
                @elseif ($selected_action === 'grace')
                    <flux:button wire:click="enterGrace" size="sm">Enter grace</flux:button>
                @elseif ($selected_action === 'expire')
                    <flux:button wire:click="expire" size="sm" variant="danger">Expire</flux:button>
                @elseif ($selected_action === 'correction')
                    <flux:button wire:click="adminCorrection" size="sm" variant="danger">Apply correction</flux:button>
                @endif
            @endif
        </flux:card>
    </div>

    @if ($subscription && $subscription->periods?->isNotEmpty())
        <flux:card>
            <flux:heading size="md" class="mb-3">Subscription periods</flux:heading>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-zinc-500">
                        <tr><th class="py-2 pr-4">Date</th><th class="py-2 pr-4">Type</th><th class="py-2 pr-4">Plan</th><th class="py-2 pr-4">Period</th><th class="py-2 pr-4">Source</th><th class="py-2 pr-4">Amount</th><th class="py-2 pr-4">Reference</th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800 text-zinc-300">
                        @foreach ($subscription->periods as $period)
                            <tr>
                                <td class="py-2 pr-4">{{ $period->created_at?->format('d M Y H:i') }}</td>
                                <td class="py-2 pr-4">{{ str($period->period_type)->replace('_', ' ')->title() }}</td>
                                <td class="py-2 pr-4">{{ $period->plan->name }}</td>
                                <td class="py-2 pr-4">{{ $period->starts_at->format('d M Y') }} - {{ $period->ends_at->format('d M Y') }}</td>
                                <td class="py-2 pr-4">{{ $period->source->label() }}</td>
                                <td class="py-2 pr-4">{{ $period->amount_minor !== null ? $period->currency.' '.number_format($period->amount_minor / 100, 2) : '-' }}</td>
                                <td class="py-2 pr-4">{{ $period->offline_payment_reference ?? $period->paymentOrder?->internal_reference ?? '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </flux:card>
    @endif

    @if ($subscription && $subscription->events?->isNotEmpty())
        <flux:card>
            <flux:heading size="md" class="mb-3">Subscription events</flux:heading>
            <ul class="grid gap-2 text-sm text-zinc-300">
                @foreach ($subscription->events as $event)
                    <li>{{ $event->event_type->label() }} - {{ $event->created_at?->format('d M Y H:i') }} @if ($event->reason)<span class="text-zinc-500">({{ $event->reason }})</span>@endif</li>
                @endforeach
            </ul>
        </flux:card>
    @endif
</div>
