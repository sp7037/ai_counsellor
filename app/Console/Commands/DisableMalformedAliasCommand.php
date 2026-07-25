<?php

namespace App\Console\Commands;

use App\Models\KnowledgeAlias;
use App\Models\Tenant;
use App\Services\BulkImport\TenantSiteResolver;
use Illuminate\Console\Command;
use RuntimeException;

class DisableMalformedAliasCommand extends Command
{
    protected $signature = 'tenant:disable-malformed-alias
        {--tenant= : Tenant external_code, slug, uuid, or name}
        {--site= : Site code}
        {--alias= : Exact alias text to disable}
        {--id= : Exact knowledge_aliases.id}
        {--confirmation= : Must equal --tenant}';

    protected $description = 'Safely disable one selected malformed alias after explicit confirmation.';

    public function handle(TenantSiteResolver $resolver): int
    {
        $tenantOption = (string) ($this->option('tenant') ?? '');
        $siteOption = (string) ($this->option('site') ?? '');
        $aliasText = $this->option('alias');
        $id = $this->option('id');
        $confirmation = (string) ($this->option('confirmation') ?? '');

        if ($tenantOption === '' || $confirmation !== $tenantOption) {
            $this->error('--tenant and matching --confirmation are required.');

            return self::INVALID;
        }

        if (($aliasText === null || $aliasText === '') && ($id === null || $id === '')) {
            $this->error('Provide --alias exact text or --id.');

            return self::INVALID;
        }

        try {
            $tenant = $resolver->resolveTenant($tenantOption, [], false, false);
            $site = $siteOption !== ''
                ? $resolver->resolveSite($tenant, $siteOption, [])
                : null;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $query = KnowledgeAlias::query()->where('tenant_id', $tenant->id);
        if ($site !== null) {
            $query->where('tenant_site_id', $site->id);
        }

        if ($id !== null && $id !== '') {
            $query->whereKey((int) $id);
        } else {
            $query->where('alias', (string) $aliasText);
        }

        $matches = $query->get();
        if ($matches->count() !== 1) {
            $this->error('Expected exactly one alias match; found '.$matches->count().'.');

            return self::FAILURE;
        }

        /** @var KnowledgeAlias $alias */
        $alias = $matches->first();
        $alias->status = KnowledgeAlias::STATUS_DISABLED;
        $alias->save();

        $this->info('Disabled alias id='.$alias->id.' uuid='.$alias->uuid);

        return self::SUCCESS;
    }
}
