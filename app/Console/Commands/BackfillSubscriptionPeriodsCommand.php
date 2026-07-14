<?php

namespace App\Console\Commands;

use App\Enums\Billing\SubscriptionPeriodSource;
use App\Enums\Billing\SubscriptionPeriodStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\Tenant;
use Illuminate\Console\Command;

class BackfillSubscriptionPeriodsCommand extends Command
{
    protected $signature = 'billing:backfill-subscription-periods
        {--tenant= : Tenant id, UUID or slug}
        {--dry-run : Preview without writing}
        {--force : Write legacy records}';

    protected $description = 'Safely backfill immutable subscription period history from existing subscription snapshots.';

    public function handle(): int
    {
        $dryRun = $this->option('dry-run') || ! $this->option('force');
        $query = Subscription::query()->with(['tenant', 'plan']);

        if ($tenantOption = $this->option('tenant')) {
            $tenant = Tenant::query()
                ->where('id', $tenantOption)
                ->orWhere('uuid', $tenantOption)
                ->orWhere('slug', $tenantOption)
                ->first();

            if ($tenant === null) {
                $this->error('Tenant not found.');

                return self::FAILURE;
            }

            $query->where('tenant_id', $tenant->id);
        }

        $created = 0;
        $skipped = 0;
        $wouldCreate = 0;

        $query->orderBy('id')->chunkById(100, function ($subscriptions) use ($dryRun, &$created, &$skipped, &$wouldCreate): void {
            foreach ($subscriptions as $subscription) {
                $period = $this->periodFromSnapshot($subscription);

                if ($period === null) {
                    $skipped++;
                    $this->line('Skipped subscription '.$subscription->uuid.' (insufficient dates).');
                    continue;
                }

                $idempotencyKey = 'legacy-subscription:'.$subscription->uuid.':'.$period['starts_at']->timestamp.':'.$period['ends_at']->timestamp.':'.$subscription->plan_id;

                if (SubscriptionPeriod::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                    $skipped++;
                    continue;
                }

                if ($dryRun) {
                    $wouldCreate++;
                    $this->line('Would create legacy period for '.$subscription->tenant->displayName().' from '.$period['starts_at']->toDateString().' to '.$period['ends_at']->toDateString().'.');
                    continue;
                }

                SubscriptionPeriod::query()->create([
                    'tenant_id' => $subscription->tenant_id,
                    'subscription_id' => $subscription->id,
                    'plan_id' => $subscription->plan_id,
                    'period_type' => $period['period_type'],
                    'source' => $period['source']->value,
                    'starts_at' => $period['starts_at'],
                    'ends_at' => $period['ends_at'],
                    'status' => SubscriptionPeriodStatus::Legacy->value,
                    'reason' => 'Legacy/imported period backfill from existing subscription snapshot.',
                    'idempotency_key' => $idempotencyKey,
                    'metadata' => [
                        'backfill' => true,
                        'subscription_status' => $subscription->status->value,
                        'subscription_source' => $subscription->source->value,
                    ],
                ]);

                $created++;
            }
        });

        $this->info('Backfill complete.');
        $this->line('Dry run: '.($dryRun ? 'yes' : 'no'));
        $this->line('Created: '.$created);
        $this->line('Would create: '.$wouldCreate);
        $this->line('Skipped: '.$skipped);

        return self::SUCCESS;
    }

    /**
     * @return array{period_type:string, source:SubscriptionPeriodSource, starts_at:\Illuminate\Support\Carbon, ends_at:\Illuminate\Support\Carbon}|null
     */
    private function periodFromSnapshot(Subscription $subscription): ?array
    {
        if ($subscription->status === SubscriptionStatus::Trialing && $subscription->trial_started_at !== null && $subscription->trial_ends_at !== null) {
            return [
                'period_type' => 'legacy_trial_snapshot',
                'source' => SubscriptionPeriodSource::Trial,
                'starts_at' => $subscription->trial_started_at,
                'ends_at' => $subscription->trial_ends_at,
            ];
        }

        if ($subscription->current_period_started_at !== null && $subscription->current_period_ends_at !== null) {
            return [
                'period_type' => 'legacy_current_snapshot',
                'source' => SubscriptionPeriodSource::LegacyManual,
                'starts_at' => $subscription->current_period_started_at,
                'ends_at' => $subscription->current_period_ends_at,
            ];
        }

        return null;
    }
}
