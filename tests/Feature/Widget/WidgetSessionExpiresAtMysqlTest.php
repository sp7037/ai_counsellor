<?php

namespace Tests\Feature\Widget;

use App\Models\WidgetSession;
use App\Services\Widget\WidgetSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P4E regression: MySQL/MariaDB must not collapse widget session TTL on touch().
 */
class WidgetSessionExpiresAtMysqlTest extends TestCase
{
    use RefreshDatabase;

    public function test_touch_extends_expiry_and_second_message_remains_authenticated(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $token = $this->widgetSessionToken($key);

        $session = WidgetSession::query()->firstOrFail();
        $beforeExpiry = $session->expires_at?->copy();

        $first = $this->postJson('/widget/v1/messages', [
            'body' => 'Hello counsellor',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ]);
        $first->assertOk();

        $session->refresh();
        $this->assertNotNull($session->expires_at);
        $this->assertTrue(
            $session->expires_at->greaterThan(now()->addMinutes(5)),
            'expires_at should remain in the future after touch(); got '.$session->expires_at,
        );

        if ($beforeExpiry !== null) {
            $this->assertTrue(
                $session->expires_at->greaterThanOrEqualTo($beforeExpiry->subMinute()),
                'expires_at must not collapse to NOW() on touch',
            );
        }

        $found = app(WidgetSessionService::class)->findByToken($token);
        $this->assertNotNull($found, 'Session must still resolve after touch()');

        $second = $this->postJson('/widget/v1/messages', [
            'body' => 'Follow-up question about fees',
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ]);
        $second->assertOk();
    }

    public function test_mysql_expires_at_column_has_no_on_update_current_timestamp(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL/MariaDB-only schema assertion');
        }

        $row = DB::selectOne("SHOW COLUMNS FROM widget_sessions LIKE 'expires_at'");
        $this->assertNotNull($row);
        $extra = strtolower((string) ($row->Extra ?? ''));
        $this->assertStringNotContainsString(
            'on update',
            $extra,
            'expires_at must not use ON UPDATE CURRENT_TIMESTAMP (Extra='.$extra.')',
        );
    }
}
