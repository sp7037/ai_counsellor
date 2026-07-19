<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PARENT_INDEX = 'tenant_sites_tenant_id_id_unique';

    /**
     * @var array<string, array{foreign: string, legacy_foreign: string, delete: string, add_index: ?string, site_required: bool}>
     */
    private const CHILDREN = [
        'tenant_site_users' => [
            'foreign' => 'tsu_tenant_site_fk',
            'legacy_foreign' => 'tenant_site_users_tenant_site_id_foreign',
            'delete' => 'cascade',
            'add_index' => 'tsu_tenant_site_idx',
            'site_required' => true,
        ],
        'widget_keys' => [
            'foreign' => 'wk_tenant_site_fk',
            'legacy_foreign' => 'widget_keys_tenant_site_id_foreign',
            'delete' => 'restrict',
            'add_index' => null,
            'site_required' => false,
        ],
        'widget_sessions' => [
            'foreign' => 'ws_tenant_site_fk',
            'legacy_foreign' => 'widget_sessions_tenant_site_id_foreign',
            'delete' => 'restrict',
            'add_index' => null,
            'site_required' => false,
        ],
        'conversations' => [
            'foreign' => 'conv_tenant_site_fk',
            'legacy_foreign' => 'conversations_tenant_site_id_foreign',
            'delete' => 'restrict',
            'add_index' => null,
            'site_required' => false,
        ],
        'leads' => [
            'foreign' => 'leads_tenant_site_fk',
            'legacy_foreign' => 'leads_tenant_site_id_foreign',
            'delete' => 'restrict',
            'add_index' => null,
            'site_required' => false,
        ],
        'knowledge_items' => [
            'foreign' => 'ki_tenant_site_fk',
            'legacy_foreign' => 'knowledge_items_tenant_site_id_foreign',
            'delete' => 'restrict',
            'add_index' => null,
            'site_required' => false,
        ],
    ];

    public function up(): void
    {
        $this->assertSupportedStructure();
        $this->assertNoBlockingRows();

        Schema::table('tenant_sites', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], self::PARENT_INDEX);
        });

        foreach (self::CHILDREN as $tableName => $rules) {
            $this->dropForeignKey($tableName, ['tenant_site_id'], $rules['legacy_foreign']);

            if ($rules['add_index'] !== null) {
                Schema::table($tableName, function (Blueprint $table) use ($rules): void {
                    $table->index(['tenant_id', 'tenant_site_id'], $rules['add_index']);
                });
            }

            Schema::table($tableName, function (Blueprint $table) use ($rules): void {
                $foreign = $table->foreign(['tenant_id', 'tenant_site_id'], $rules['foreign'])
                    ->references(['tenant_id', 'id'])
                    ->on('tenant_sites')
                    ->onUpdate('restrict');

                $rules['delete'] === 'cascade'
                    ? $foreign->cascadeOnDelete()
                    : $foreign->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::CHILDREN, true) as $tableName => $rules) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $this->dropForeignKey($tableName, ['tenant_id', 'tenant_site_id'], $rules['foreign']);
        }

        foreach (self::CHILDREN as $tableName => $rules) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($rules): void {
                $foreign = $table->foreign('tenant_site_id', $rules['legacy_foreign'])
                    ->references('id')
                    ->on('tenant_sites');

                $rules['delete'] === 'cascade'
                    ? $foreign->cascadeOnDelete()
                    : $foreign->nullOnDelete();
            });

            if ($rules['add_index'] !== null && $this->indexExists($tableName, $rules['add_index'])) {
                Schema::table($tableName, function (Blueprint $table) use ($rules): void {
                    $table->dropIndex($rules['add_index']);
                });
            }
        }

        if (Schema::hasTable('tenant_sites') && $this->indexExists('tenant_sites', self::PARENT_INDEX)) {
            Schema::table('tenant_sites', function (Blueprint $table): void {
                $table->dropUnique(self::PARENT_INDEX);
            });
        }
    }

    private function assertSupportedStructure(): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Tenant/site integrity migration supports only MySQL/MariaDB and SQLite test databases.');
        }

        $required = ['tenant_sites' => ['id', 'tenant_id']];

        foreach (self::CHILDREN as $table => $rules) {
            $required[$table] = ['id', 'tenant_id', 'tenant_site_id'];
        }

        foreach ($required as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Tenant/site integrity migration cannot continue: required table '.$table.' is absent.');
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException('Tenant/site integrity migration cannot continue: required column '.$table.'.'.$column.' is absent.');
                }
            }
        }

        if ($this->indexExists('tenant_sites', self::PARENT_INDEX)) {
            throw new RuntimeException('Tenant/site integrity migration cannot continue: parent index already exists outside migration history.');
        }

        foreach (self::CHILDREN as $table => $rules) {
            if ($rules['add_index'] !== null && $this->indexExists($table, $rules['add_index'])) {
                throw new RuntimeException('Tenant/site integrity migration cannot continue: child index '.$rules['add_index'].' already exists outside migration history.');
            }

            if ($this->foreignKeyExists(
                $table,
                $rules['foreign'],
                ['tenant_id', 'tenant_site_id'],
                ['tenant_id', 'id'],
            )) {
                throw new RuntimeException('Tenant/site integrity migration cannot continue: composite key '.$rules['foreign'].' already exists outside migration history.');
            }

            if (! $this->foreignKeyExists($table, $rules['legacy_foreign'], ['tenant_site_id'], ['id'])) {
                throw new RuntimeException('Tenant/site integrity migration cannot continue: expected legacy key '.$rules['legacy_foreign'].' is absent.');
            }
        }

        if ($driver === 'mysql') {
            $this->assertMySqlCompatibility(array_keys($required));
        }
    }

    /**
     * @param  list<string>  $tables
     */
    private function assertMySqlCompatibility(array $tables): void
    {
        $database = DB::connection()->getDatabaseName();
        $engines = DB::table('information_schema.tables')
            ->where('table_schema', $database)
            ->whereIn('table_name', $tables)
            ->pluck('engine', 'table_name');

        foreach ($tables as $table) {
            if (strtolower((string) ($engines[$table] ?? '')) !== 'innodb') {
                throw new RuntimeException('Tenant/site integrity migration requires InnoDB for table '.$table.'.');
            }
        }

        $columns = DB::table('information_schema.columns')
            ->select(['table_name', 'column_name', 'column_type'])
            ->where('table_schema', $database)
            ->whereIn('table_name', $tables)
            ->whereIn('column_name', ['id', 'tenant_id', 'tenant_site_id'])
            ->get()
            ->keyBy(fn (object $column): string => $column->table_name.'.'.$column->column_name);

        foreach ($tables as $table) {
            $requiredColumns = $table === 'tenant_sites'
                ? ['id', 'tenant_id']
                : ['tenant_id', 'tenant_site_id'];

            foreach ($requiredColumns as $column) {
                $type = strtolower((string) ($columns[$table.'.'.$column]->column_type ?? ''));

                if (! str_contains($type, 'bigint') || ! str_contains($type, 'unsigned')) {
                    throw new RuntimeException('Tenant/site integrity migration requires matching unsigned BIGINT columns; '.$table.'.'.$column.' is incompatible.');
                }
            }
        }
    }

    private function assertNoBlockingRows(): void
    {
        $violations = [];

        foreach (self::CHILDREN as $table => $rules) {
            $base = fn (): Builder => DB::table($table.' as audited')
                ->leftJoin('tenant_sites as site', 'site.id', '=', 'audited.tenant_site_id');

            $counts = [
                'tenant_missing_for_site' => $base()->whereNull('audited.tenant_id')->whereNotNull('audited.tenant_site_id')->count('audited.id'),
                'site_missing' => $base()->whereNotNull('audited.tenant_site_id')->whereNull('site.id')->count('audited.id'),
                'tenant_site_mismatch' => $base()
                    ->whereNotNull('audited.tenant_id')
                    ->whereNotNull('audited.tenant_site_id')
                    ->whereNotNull('site.id')
                    ->whereColumn('audited.tenant_id', '<>', 'site.tenant_id')
                    ->count('audited.id'),
            ];

            if ($rules['site_required']) {
                $counts['required_site_missing'] = $base()->whereNull('audited.tenant_site_id')->count('audited.id');
            }

            foreach ($counts as $type => $count) {
                if ($count > 0) {
                    $violations[] = $table.':'.$type.'='.$count;
                }
            }
        }

        if ($violations !== []) {
            throw new RuntimeException(
                'Tenant/site integrity migration aborted before schema changes. Run the read-only tenant-integrity:audit command. Blocking counts: '.implode(', ', $violations),
            );
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))
            ->contains(fn (array $index): bool => ($index['name'] ?? null) === $name);
    }

    /**
     * SQLite does not retain constraint names, so its test guard compares the
     * complete relationship shape. MySQL/MariaDB additionally requires the
     * deterministic deployment name.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $foreignColumns
     */
    private function foreignKeyExists(
        string $table,
        string $name,
        array $columns,
        array $foreignColumns,
    ): bool {
        $driver = DB::connection()->getDriverName();

        return collect(Schema::getForeignKeys($table))
            ->contains(function (array $foreign) use ($driver, $name, $columns, $foreignColumns): bool {
                $shapeMatches = array_values($foreign['columns'] ?? []) === $columns
                    && ($foreign['foreign_table'] ?? null) === 'tenant_sites'
                    && array_values($foreign['foreign_columns'] ?? []) === $foreignColumns;

                return $shapeMatches && ($driver === 'sqlite' || ($foreign['name'] ?? null) === $name);
            });
    }

    /** @param list<string> $columns */
    private function dropForeignKey(string $tableName, array $columns, string $name): void
    {
        $dropTarget = DB::connection()->getDriverName() === 'sqlite' ? $columns : $name;

        Schema::table($tableName, function (Blueprint $table) use ($dropTarget): void {
            $table->dropForeign($dropTarget);
        });
    }
};
