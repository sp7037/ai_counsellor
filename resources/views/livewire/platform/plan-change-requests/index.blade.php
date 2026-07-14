<?php

use App\Enums\Billing\OfflinePaymentMethod;
use App\Models\TenantPlanChangeRequest;
use App\Services\Billing\PlanChangeRequestService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.platform')] class extends Component {
    public ?int $processing_request_id = null;
    public string $processing_mode = 'payment_required';
    public string $decision_note = '';
    public string $duration = '1';
    public ?string $start_date = null;
    public ?string $custom_end_date = null;
    public string $offline_amount = '';
    public string $offline_currency = 'INR';
    public string $offline_payment_method = 'bank_transfer';
    public string $offline_reference = '';
    public ?string $offline_paid_at = null;

    public function mount(): void
    {
        $this->start_date = now()->toDateString();
        $this->offline_paid_at = now()->toDateString();
    }

    public function with(PlanChangeRequestService $service): array
    {
        return [
            'planChangeRequestsAvailable' => $service->isAvailable(),
            'requests' => $service->pendingRequests(),
            'paymentMethods' => OfflinePaymentMethod::cases(),
        ];
    }

    public function process(int $requestId, string $mode = 'payment_required'): void
    {
        $this->processing_request_id = $requestId;
        $this->processing_mode = $mode;
        $this->decision_note = '';
        $this->start_date = now()->toDateString();
        $this->custom_end_date = null;
        $this->offline_paid_at = now()->toDateString();
    }

    public function approvePaymentRequired(int $requestId, PlanChangeRequestService $service): void
    {
        $request = $this->requestForAction($requestId);
        $service->approvePaymentRequired($request, auth()->user(), $this->decision_note ?: null);
        $this->afterDecision('Plan request approved. Payment is required before activation.');
    }

    public function approveComplimentary(int $requestId, PlanChangeRequestService $service): void
    {
        $this->validatePeriodRules();
        $request = $this->requestForAction($requestId);
        [$start, $end] = $this->periodDates();
        $service->approveComplimentary($request, auth()->user(), $start, $end, $this->decision_note ?: 'Complimentary access granted');
        $this->afterDecision('Plan request approved with complimentary activation.');
    }

    public function approveOfflinePayment(int $requestId, PlanChangeRequestService $service): void
    {
        $this->validatePeriodRules();
        $this->validate([
            'offline_amount' => ['required', 'numeric', 'min:0'],
            'offline_currency' => ['required', 'string', 'size:3'],
            'offline_payment_method' => ['required', 'in:bank_transfer,upi,cash,cheque,other'],
            'offline_reference' => ['required', 'string', 'max:128'],
            'offline_paid_at' => ['required', 'date'],
        ]);

        $request = $this->requestForAction($requestId);
        [$start, $end] = $this->periodDates();
        $service->approveOfflinePayment(
            $request,
            auth()->user(),
            $start,
            $end,
            (int) round(((float) $this->offline_amount) * 100),
            strtoupper($this->offline_currency),
            $this->offline_payment_method,
            $this->offline_reference,
            Carbon::parse($this->offline_paid_at),
            $this->decision_note ?: null,
            $this->decision_note ?: 'Offline payment approval',
        );
        $this->afterDecision('Plan request approved with offline payment activation.');
    }

    public function reject(int $requestId, PlanChangeRequestService $service): void
    {
        $request = $this->requestForAction($requestId);
        $service->reject($request, auth()->user(), $this->decision_note ?: null);
        $this->afterDecision('Plan change request rejected.');
    }

    private function requestForAction(int $requestId): TenantPlanChangeRequest
    {
        $request = TenantPlanChangeRequest::query()->with(['tenant', 'requestedPlan'])->findOrFail($requestId);
        Gate::authorize('update', $request->tenant);

        return $request;
    }

    private function validatePeriodRules(): void
    {
        $this->validate([
            'duration' => ['required', 'in:1,3,6,12,custom'],
            'start_date' => ['required', 'date'],
            'custom_end_date' => ['required_if:duration,custom', 'nullable', 'date', 'after:start_date'],
            'decision_note' => ['required', 'string', 'max:1000'],
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function periodDates(): array
    {
        $start = Carbon::parse($this->start_date)->startOfDay();
        $end = $this->duration === 'custom'
            ? Carbon::parse($this->custom_end_date)->endOfDay()
            : $start->copy()->addMonthsNoOverflow((int) $this->duration);

        return [$start, $end];
    }

    private function afterDecision(string $message): void
    {
        $this->reset('processing_request_id', 'decision_note', 'offline_amount', 'offline_reference');
        $this->start_date = now()->toDateString();
        $this->custom_end_date = null;
        $this->offline_paid_at = now()->toDateString();
        session()->flash('status', $message);
    }
}; ?>

<x-slot:heading>Plan change requests</x-slot:heading>

<div class="grid gap-4">
    @if (session('status'))
        <flux:callout variant="success">{{ session('status') }}</flux:callout>
    @endif

    @if (! $planChangeRequestsAvailable)
        <flux:callout variant="warning">Plan change requests are not enabled on this server yet. Run the latest database migrations to activate this feature.</flux:callout>
    @endif

    <div class="overflow-x-auto rounded-lg border border-zinc-800">
        <table class="min-w-full text-sm">
            <thead class="bg-zinc-900 text-left text-zinc-500">
                <tr>
                    <th class="px-4 py-3">Tenant</th>
                    <th class="px-4 py-3">Current plan</th>
                    <th class="px-4 py-3">Requested plan</th>
                    <th class="px-4 py-3">Reason</th>
                    <th class="px-4 py-3">Requested by</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-800 text-zinc-200">
                @forelse ($requests as $request)
                    <tr wire:key="plan-request-{{ $request->id }}">
                        <td class="px-4 py-3">{{ $request->tenant->displayName() }}</td>
                        <td class="px-4 py-3">{{ $request->currentPlan?->name ?? 'None' }}</td>
                        <td class="px-4 py-3">{{ $request->requestedPlan->name }}</td>
                        <td class="px-4 py-3">{{ $request->reason ?? '-' }}</td>
                        <td class="px-4 py-3">{{ $request->requester->name }}</td>
                        <td class="px-4 py-3 text-right">
                            <div class="flex flex-wrap justify-end gap-2">
                                <flux:button wire:click="process({{ $request->id }}, 'payment_required')" size="sm" variant="primary">Payment required</flux:button>
                                <flux:button wire:click="process({{ $request->id }}, 'complimentary')" size="sm">Complimentary</flux:button>
                                <flux:button wire:click="process({{ $request->id }}, 'offline')" size="sm">Offline payment</flux:button>
                                <flux:button wire:click="process({{ $request->id }}, 'reject')" size="sm" variant="ghost">Reject</flux:button>
                            </div>
                        </td>
                    </tr>
                    @if ($processing_request_id === $request->id)
                        <tr>
                            <td colspan="6" class="bg-zinc-950 px-4 py-4">
                                <div class="grid gap-3">
                                    <flux:textarea wire:model="decision_note" label="Decision note / reason" rows="2" />

                                    @if (in_array($processing_mode, ['complimentary', 'offline'], true))
                                        <div class="grid gap-3 sm:grid-cols-3">
                                            <flux:input type="date" wire:model="start_date" label="Start date" />
                                            <flux:select wire:model.live="duration" label="Duration">
                                                <option value="1">1 month</option>
                                                <option value="3">3 months</option>
                                                <option value="6">6 months</option>
                                                <option value="12">12 months</option>
                                                <option value="custom">Custom end date</option>
                                            </flux:select>
                                            @if ($duration === 'custom')
                                                <flux:input type="date" wire:model="custom_end_date" label="Custom end date" />
                                            @endif
                                        </div>
                                    @endif

                                    @if ($processing_mode === 'offline')
                                        <div class="grid gap-3 sm:grid-cols-3">
                                            <flux:input wire:model="offline_amount" label="Amount" />
                                            <flux:input wire:model="offline_currency" label="Currency" maxlength="3" />
                                            <flux:select wire:model="offline_payment_method" label="Payment method">
                                                @foreach ($paymentMethods as $method)
                                                    <option value="{{ $method->value }}">{{ $method->label() }}</option>
                                                @endforeach
                                            </flux:select>
                                            <flux:input wire:model="offline_reference" label="Reference" />
                                            <flux:input type="date" wire:model="offline_paid_at" label="Payment date" />
                                        </div>
                                    @endif

                                    <div class="flex flex-wrap gap-2">
                                        @if ($processing_mode === 'payment_required')
                                            <flux:button wire:click="approvePaymentRequired({{ $request->id }})" size="sm" variant="primary">Approve - payment required</flux:button>
                                        @elseif ($processing_mode === 'complimentary')
                                            <flux:button wire:click="approveComplimentary({{ $request->id }})" size="sm" variant="primary">Approve complimentary</flux:button>
                                        @elseif ($processing_mode === 'offline')
                                            <flux:button wire:click="approveOfflinePayment({{ $request->id }})" size="sm" variant="primary">Approve with offline payment</flux:button>
                                        @elseif ($processing_mode === 'reject')
                                            <flux:button wire:click="reject({{ $request->id }})" size="sm" variant="danger">Reject request</flux:button>
                                        @endif
                                        <flux:button wire:click="$set('processing_request_id', null)" size="sm" variant="ghost">Cancel</flux:button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="6" class="px-4 py-10 text-center text-zinc-500">No pending plan change requests.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
