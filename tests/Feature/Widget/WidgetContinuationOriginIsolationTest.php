<?php

namespace Tests\Feature\Widget;

use App\Models\TenantSite;
use App\Services\Tenancy\TenantSiteDomainService;
use App\Services\Tenancy\TenantSiteService;
use App\Services\Widget\WidgetKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WidgetContinuationOriginIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_token_and_correct_origin_continue_session(): void
    {
        ['key' => $key] = $this->widgetOnDomain('tenant-a.example');
        $token = $this->startToken($key->public_key, 'https://tenant-a.example');

        $this->getJson('/widget/v1/config', [
            'Origin' => 'https://tenant-a.example',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();
    }

    public function test_foreign_tenant_origin_is_rejected_with_safe_response(): void
    {
        ['key' => $keyA] = $this->widgetOnDomain('tenant-a.example');
        $this->widgetOnDomain('tenant-b.example');
        $token = $this->startToken($keyA->public_key, 'https://tenant-a.example');

        $this->getJson('/widget/v1/config', [
            'Origin' => 'https://tenant-b.example',
            'Authorization' => 'Bearer '.$token,
        ])->assertForbidden()->assertExactJson(['message' => 'Widget request denied.']);
    }

    public function test_another_site_origin_in_same_tenant_is_rejected(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $keyA] = $this->widgetOnDomain('site-a.example');
        $siteB = app(TenantSiteService::class)->create($tenant, [
            'name' => 'Site B',
            'primary_domain' => 'site-b.example',
        ], $owner);
        $domainB = $siteB->domains()->where('normalized_domain', 'site-b.example')->firstOrFail();
        app(TenantSiteDomainService::class)->verify($domainB, $owner);
        app(WidgetKeyService::class)->create($tenant, 'Site B key', $owner, $siteB);
        $token = $this->startToken($keyA->public_key, 'https://site-a.example');

        $this->getJson('/widget/v1/config', [
            'Origin' => 'https://site-b.example',
            'Authorization' => 'Bearer '.$token,
        ])->assertForbidden()->assertExactJson(['message' => 'Widget request denied.']);
    }

    public function test_missing_origin_and_referer_are_rejected(): void
    {
        ['key' => $key] = $this->widgetOnDomain('tenant-a.example');
        $token = $this->startToken($key->public_key, 'https://tenant-a.example');

        $this->getJson('/widget/v1/config', [
            'Authorization' => 'Bearer '.$token,
        ])->assertForbidden()->assertExactJson(['message' => 'Widget request denied.']);
    }

    public function test_malformed_origin_is_rejected_instead_of_falling_back_to_referer(): void
    {
        ['key' => $key] = $this->widgetOnDomain('tenant-a.example');
        $token = $this->startToken($key->public_key, 'https://tenant-a.example');

        $this->getJson('/widget/v1/config', [
            'Origin' => 'not a valid origin',
            'Referer' => 'https://tenant-a.example/page',
            'Authorization' => 'Bearer '.$token,
        ])->assertForbidden()->assertExactJson(['message' => 'Widget request denied.']);
    }

    public function test_expired_and_invalid_tokens_are_rejected(): void
    {
        ['key' => $key] = $this->widgetOnDomain('tenant-a.example');
        $token = $this->startToken($key->public_key, 'https://tenant-a.example');
        \App\Models\WidgetSession::query()->firstOrFail()->update(['expires_at' => now()->subMinute()]);

        foreach ([$token, 'invalid-token'] as $candidate) {
            $this->getJson('/widget/v1/config', [
                'Origin' => 'https://tenant-a.example',
                'Authorization' => 'Bearer '.$candidate,
            ])->assertUnauthorized()->assertJsonPath('message', 'Invalid or expired session.');
        }
    }

    public function test_revoked_widget_key_invalidates_existing_session_token(): void
    {
        ['key' => $key] = $this->widgetOnDomain('tenant-a.example');
        $token = $this->startToken($key->public_key, 'https://tenant-a.example');
        $key->update(['status' => 'revoked', 'revoked_at' => now()]);

        $this->getJson('/widget/v1/config', [
            'Origin' => 'https://tenant-a.example',
            'Authorization' => 'Bearer '.$token,
        ])->assertUnauthorized()->assertJsonPath('message', 'Invalid or expired session.');
    }

    public function test_legitimate_referer_get_and_local_widget_traffic_are_preserved(): void
    {
        ['key' => $key] = $this->widgetOnDomain('tenant-a.example');
        $token = $this->startToken($key->public_key, 'https://tenant-a.example');

        $this->getJson('/widget/v1/config', [
            'Referer' => 'https://tenant-a.example/page',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        config(['widget.allow_local_origins' => true]);
        ['key' => $localKey] = $this->createWidgetReadyTenant();
        $localToken = $this->startToken($localKey->public_key, 'http://127.0.0.1:8000');

        $this->getJson('/widget/v1/config', [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$localToken,
        ])->assertOk();
    }

    private function widgetOnDomain(string $domain): array
    {
        config(['widget.allow_local_origins' => false]);
        $result = $this->createWidgetReadyTenant();
        /** @var TenantSite $site */
        $site = $result['tenant']->sites()->where('is_default', true)->firstOrFail();
        $record = app(TenantSiteDomainService::class)->add($site, $domain, $result['user'], primary: true);
        app(TenantSiteDomainService::class)->verify($record, $result['user']);

        return $result;
    }

    private function startToken(string $publicKey, string $origin): string
    {
        return (string) $this->postJson('/widget/v1/session', [
            'widget_key' => $publicKey,
        ], ['Origin' => $origin])->assertOk()->json('session_token');
    }
}
