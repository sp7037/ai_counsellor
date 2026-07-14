# Subscription Renewal Lifecycle Deployment

Use PHP 8.3 for every command. These changes add ledger/payment tables and fulfillment fields, so run the migration before using the updated billing screens.

## cPanel Production Commands

```bash
cd /home2/irmein/ai.srworlds.in
/opt/cpanel/ea-php83/root/usr/bin/php artisan down --render="errors::503" || true
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate --force
/opt/cpanel/ea-php83/root/usr/bin/php artisan billing:backfill-subscription-periods --dry-run
/opt/cpanel/ea-php83/root/usr/bin/php artisan optimize:clear
/opt/cpanel/ea-php83/root/usr/bin/php artisan config:cache
/opt/cpanel/ea-php83/root/usr/bin/php artisan route:cache
/opt/cpanel/ea-php83/root/usr/bin/php artisan view:cache
/opt/cpanel/ea-php83/root/usr/bin/php artisan up
```

Review the dry-run output before writing legacy ledger records. After review, run:

```bash
cd /home2/irmein/ai.srworlds.in
/opt/cpanel/ea-php83/root/usr/bin/php artisan billing:backfill-subscription-periods --force
```

For a single tenant preview or write:

```bash
/opt/cpanel/ea-php83/root/usr/bin/php artisan billing:backfill-subscription-periods --tenant=TENANT_UUID_OR_SLUG --dry-run
/opt/cpanel/ea-php83/root/usr/bin/php artisan billing:backfill-subscription-periods --tenant=TENANT_UUID_OR_SLUG --force
```

## Verification Checklist

- Platform subscription screen shows explicit actions for change-plan-only, renew current plan, upgrade and renew, trial extension, complimentary access, offline payment, and admin correction.
- Tenant subscription screen shows payment-required plan requests without activating access.
- Razorpay/payment webhook endpoint still verifies signatures and now records `payment.failed` without activating subscriptions.
- `subscription_periods` contains one immutable row per new activation/renewal/payment event.
- `offline_payments` contains only manually recorded payments, never Razorpay checkout payments.
- Scheduler/cron remains enabled for subscription maintenance:

```bash
* * * * * cd /home2/irmein/ai.srworlds.in && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```
