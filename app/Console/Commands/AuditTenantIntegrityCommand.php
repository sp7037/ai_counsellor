<?php

namespace App\Console\Commands;

use App\Services\Tenancy\TenantIntegrityAuditor;
use Illuminate\Console\Command;

class AuditTenantIntegrityCommand extends Command
{
    protected $signature = 'tenant-integrity:audit
        {--json : Emit machine-readable JSON}
        {--limit=100 : Maximum safe row identifiers reported per table and category (0-1000)}';

    protected $description = 'Read-only audit of direct tenant/site ownership integrity.';

    public function handle(TenantIntegrityAuditor $auditor): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);

        if ($limit === false || $limit < 0 || $limit > 1000) {
            $this->error('The --limit value must be an integer from 0 to 1000.');

            return self::INVALID;
        }

        $result = $auditor->audit($limit);

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $result['blocking_violations'] === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->warn('READ-ONLY tenant/site integrity audit. No records will be changed.');
        $details = [];

        foreach ($result['tables'] as $table) {
            if ($table['status'] === 'skipped') {
                $this->line($table['table'].': skipped ('.$table['skip_reason'].')');

                continue;
            }

            if ($table['violations'] === []) {
                $this->line($table['table'].': clean');

                continue;
            }

            foreach ($table['violations'] as $violation) {
                $this->error($table['table'].': '.$violation['type'].' = '.$violation['count']);

                foreach ($violation['rows'] as $row) {
                    $details[] = [
                        $table['table'],
                        $row['row_id'],
                        $row['tenant_id'] ?? 'NULL',
                        $row['tenant_site_id'] ?? 'NULL',
                        $violation['type'],
                    ];
                }
            }
        }

        if ($details !== []) {
            $this->table(['Table', 'Row ID', 'Tenant ID', 'Tenant Site ID', 'Violation'], $details);
        }

        $this->line(sprintf(
            'Summary: audited=%d skipped=%d blocking=%d',
            $result['audited_tables'],
            $result['skipped_tables'],
            $result['blocking_violations'],
        ));

        return $result['blocking_violations'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
