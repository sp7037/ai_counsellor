<?php

namespace App\Services\Tenancy;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TenantIntegrityAuditor
{
    /**
     * Direct tenant/site relationships. Access logs are audit-only because they
     * intentionally permit partial context when a request cannot be resolved.
     *
     * @var array<string, array{site_required: bool, constraint_planned: bool}>
     */
    public const TABLES = [
        'tenant_site_users' => ['site_required' => true, 'constraint_planned' => true],
        'widget_keys' => ['site_required' => false, 'constraint_planned' => true],
        'widget_sessions' => ['site_required' => false, 'constraint_planned' => true],
        'conversations' => ['site_required' => false, 'constraint_planned' => true],
        'leads' => ['site_required' => false, 'constraint_planned' => true],
        'knowledge_items' => ['site_required' => false, 'constraint_planned' => true],
        'tenant_site_access_logs' => ['site_required' => false, 'constraint_planned' => false],
    ];

    /**
     * @return array{
     *     read_only: true,
     *     blocking_violations: int,
     *     audited_tables: int,
     *     skipped_tables: int,
     *     tables: list<array<string, mixed>>
     * }
     */
    public function audit(int $detailLimit = 100): array
    {
        $detailLimit = max(0, min(1000, $detailLimit));
        $tables = [];
        $blockingViolations = 0;
        $auditedTables = 0;
        $skippedTables = 0;

        foreach (self::TABLES as $table => $rules) {
            $missing = $this->missingSchemaFor($table);

            if ($missing !== null) {
                $tables[] = [
                    'table' => $table,
                    'site_required' => $rules['site_required'],
                    'constraint_planned' => $rules['constraint_planned'],
                    'status' => 'skipped',
                    'skip_reason' => $missing,
                    'violations' => [],
                ];
                $skippedTables++;

                continue;
            }

            $categories = [
                'tenant_missing_for_site' => fn (Builder $query): Builder => $query
                    ->whereNull('audited.tenant_id')
                    ->whereNotNull('audited.tenant_site_id'),
                'site_missing' => fn (Builder $query): Builder => $query
                    ->whereNotNull('audited.tenant_site_id')
                    ->whereNull('site.id'),
                'tenant_site_mismatch' => fn (Builder $query): Builder => $query
                    ->whereNotNull('audited.tenant_id')
                    ->whereNotNull('audited.tenant_site_id')
                    ->whereNotNull('site.id')
                    ->whereColumn('audited.tenant_id', '<>', 'site.tenant_id'),
            ];

            if ($rules['site_required']) {
                $categories['required_site_missing'] = fn (Builder $query): Builder => $query
                    ->whereNull('audited.tenant_site_id');
            }

            $violations = [];

            foreach ($categories as $type => $filter) {
                $result = $this->violationResult($table, $type, $filter, $detailLimit);

                if ($result['count'] === 0) {
                    continue;
                }

                $violations[] = $result;
                $blockingViolations += $result['count'];
            }

            $tables[] = [
                'table' => $table,
                'site_required' => $rules['site_required'],
                'constraint_planned' => $rules['constraint_planned'],
                'status' => 'audited',
                'violations' => $violations,
            ];
            $auditedTables++;
        }

        return [
            'read_only' => true,
            'blocking_violations' => $blockingViolations,
            'audited_tables' => $auditedTables,
            'skipped_tables' => $skippedTables,
            'tables' => $tables,
        ];
    }

    private function missingSchemaFor(string $table): ?string
    {
        if (! Schema::hasTable('tenant_sites')) {
            return 'parent_table_absent';
        }

        if (! Schema::hasTable($table)) {
            return 'table_absent';
        }

        foreach (['id', 'tenant_id', 'tenant_site_id'] as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return 'column_absent:'.$column;
            }
        }

        return null;
    }

    /**
     * @return array{type: string, count: int, rows: list<array{row_id: mixed, tenant_id: mixed, tenant_site_id: mixed}>}
     */
    private function violationResult(
        string $table,
        string $type,
        Closure $filter,
        int $detailLimit,
    ): array {
        $query = DB::table($table.' as audited')
            ->leftJoin('tenant_sites as site', 'site.id', '=', 'audited.tenant_site_id');

        $filter($query);

        $count = (clone $query)->count('audited.id');
        $rows = [];

        if ($count > 0 && $detailLimit > 0) {
            $rows = (clone $query)
                ->select([
                    'audited.id as row_id',
                    'audited.tenant_id',
                    'audited.tenant_site_id',
                ])
                ->orderBy('audited.id')
                ->limit($detailLimit)
                ->get()
                ->map(fn (object $row): array => [
                    'row_id' => $row->row_id,
                    'tenant_id' => $row->tenant_id,
                    'tenant_site_id' => $row->tenant_site_id,
                ])
                ->all();
        }

        return compact('type', 'count', 'rows');
    }
}
