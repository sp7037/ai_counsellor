<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P4E: MariaDB/MySQL may attach ON UPDATE CURRENT_TIMESTAMP to non-nullable
 * TIMESTAMP columns created as `$table->timestamp('expires_at')`.
 *
 * That makes WidgetSessionService::touch() (which updates last_used_at) reset
 * expires_at to NOW(), so the next authenticated widget request returns 401.
 *
 * Application code owns session TTL — expires_at must not auto-update.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('widget_sessions') || ! Schema::hasColumn('widget_sessions', 'expires_at')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement('ALTER TABLE widget_sessions MODIFY expires_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }

    public function down(): void
    {
        if (! Schema::hasTable('widget_sessions') || ! Schema::hasColumn('widget_sessions', 'expires_at')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        // Restore prior MariaDB default behaviour (not desirable; for rollback symmetry only).
        DB::statement('ALTER TABLE widget_sessions MODIFY expires_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    }
};
