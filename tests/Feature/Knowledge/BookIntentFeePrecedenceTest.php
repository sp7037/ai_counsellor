<?php

namespace Tests\Feature\Knowledge;

use App\Enums\Configuration\CatalogueStatus;
use App\Enums\Knowledge\KnowledgeFeeType;
use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Models\Course;
use App\Models\KnowledgeAlias;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeFee;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Knowledge\KnowledgeSearchDryRunService;
use App\Services\Knowledge\QueryUnderstandingService;
use App\Services\Knowledge\StructuredFeeResolver;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BookIntentFeePrecedenceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     tenant: Tenant,
     *     owner: \App\Models\User,
     *     key: \App\Models\WidgetKey,
     *     cmsCourse: Course,
     *     token: string
     * }
     */
    private function setupCmsEdBookFixtures(): array
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->withTenantContext($owner, $tenant);

        $cmsCourse = Course::query()->create([
            'tenant_id' => $tenant->id,
            'course_code' => 'CMS-ED',
            'short_name' => 'CMS ED',
            'name' => 'Primary Health Care (CMS ED)',
            'slug' => 'cms-ed',
            'status' => CatalogueStatus::Active->value,
        ]);

        $resolver = app(KnowledgeAliasResolver::class);
        foreach (['CMS ED', 'CMSED', 'Primary Health Care'] as $aliasText) {
            $resolver->createAlias($tenant, [
                'canonical_label' => 'Primary Health Care (CMS ED)',
                'alias' => $aliasText,
                'course_id' => $cmsCourse->id,
                'status' => KnowledgeAlias::STATUS_ACTIVE,
                'priority' => 100,
            ]);
        }

        KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'IRME Institute Direct Programme',
            'variant_label' => 'IRME Institute Direct Programme',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2150000,
            'currency' => 'INR',
            'billing_basis' => 'total',
            'course_id' => $cmsCourse->id,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);
        KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'University Partner Diploma Option',
            'variant_label' => 'University Partner Diploma Option',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 7000000,
            'currency' => 'INR',
            'billing_basis' => 'total',
            'course_id' => $cmsCourse->id,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        KnowledgeDocument::query()->create([
            'tenant_id' => $tenant->id,
            'uuid' => (string) Str::uuid(),
            'display_name' => 'CMS ED Handbook',
            'storage_path' => 'https://irme.in/shop/',
            'source_url' => 'https://irme.in/shop/',
            'mime_type' => 'text/html',
            'size_bytes' => 0,
            'checksum' => hash('sha256', 'cms-ed-book'),
            'status' => 'stored',
            'document_code' => 'CMS-ED-BOOK',
            'course_id' => $cmsCourse->id,
            'document_type' => 'store_link',
        ]);

        $service = app(KnowledgeItemService::class);
        $buy = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => 'From where can I buy the CMS ED book?',
            'body' => 'You can buy the CMS ED handbook from the IRME Institute online store: https://irme.in/shop/',
        ], $owner);
        $service->publish($buy, $owner);

        $price = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => 'What is the cost of the CMS ED handbook or essential drugs book?',
            'body' => 'The CMS ED handbook costs INR 490 including delivery. Payment is secured through Razorpay on the IRME Institute website.',
        ], $owner);
        $service->publish($price, $owner);

        app(TenantContext::class)->clear();
        $token = $this->widgetSessionToken($key);

        return compact('tenant', 'owner', 'key', 'cmsCourse', 'token');
    }

    private function postMessage(string $token, string $body)
    {
        return $this->postJson('/widget/v1/messages', [
            'body' => $body,
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();
    }

    public function test_buy_cms_ed_book_does_not_call_structured_fee_resolver(): void
    {
        ['tenant' => $tenant] = $this->setupCmsEdBookFixtures();

        $understanding = app(QueryUnderstandingService::class)->understand(
            'I want to buy CMS ED book',
            null,
            app(KnowledgeAliasResolver::class)->resolve($tenant, 'I want to buy CMS ED book')['hits'],
        );

        $this->assertContains('book_purchase', $understanding->intents);
        $this->assertNotContains('fee', $understanding->intents);
        $this->assertTrue(app(QueryUnderstandingService::class)->hasBookProductIntent($understanding->intents));
        $this->assertFalse(app(QueryUnderstandingService::class)->hasCourseFeeIntent($understanding->intents));

        $fees = app(StructuredFeeResolver::class)->resolveForUnderstanding($tenant, $understanding);
        // Resolver itself can still resolve if called, but ConversationService / dry-run must skip calling it.
        $this->assertNotEmpty($fees['fees']);

        $dry = app(KnowledgeSearchDryRunService::class)->dryRun($tenant, 'I want to buy CMS ED book');
        $this->assertSame('book_product_intent_override', $dry['structured_fee_resolver_skipped_reason']);
        $this->assertSame('structured_document', $dry['structured_resolver_selected']);
        $this->assertSame([], $dry['structured_fees']);
        $this->assertNotNull($dry['document_store_link_result']);
    }

    public function test_bare_cms_ed_book_detects_book_purchase_and_returns_store_link(): void
    {
        ['tenant' => $tenant, 'token' => $token] = $this->setupCmsEdBookFixtures();

        $understanding = app(QueryUnderstandingService::class)->understand(
            'cms ed book',
            null,
            app(KnowledgeAliasResolver::class)->resolve($tenant, 'cms ed book')['hits'],
        );

        $this->assertContains('book_purchase', $understanding->intents);
        $this->assertNotContains('fee', $understanding->intents);

        $dry = app(KnowledgeSearchDryRunService::class)->dryRun($tenant, 'cms ed book');
        $this->assertSame('book_product_intent_override', $dry['structured_fee_resolver_skipped_reason']);
        $this->assertSame('structured_document', $dry['structured_resolver_selected']);
        $this->assertNotNull($dry['document_store_link_result']);
        $this->assertNotSame('fallback', $dry['proposed_response_type'] ?? null);

        $response = $this->postMessage($token, 'cms ed book');
        $body = (string) $response->json('reply.body');
        $this->assertStringContainsString('irme.in/shop', $body);
        $this->assertStringNotContainsString('21,500', $body);
        $this->assertStringNotContainsString('70,000', $body);
    }

    public function test_order_handbook_returns_store_link_not_course_fee(): void
    {
        ['token' => $token] = $this->setupCmsEdBookFixtures();

        $response = $this->postMessage($token, 'Where can I order CMS ED handbook?');
        $body = (string) $response->json('reply.body');

        $this->assertStringContainsString('irme.in/shop', $body);
        $this->assertStringNotContainsString('21,500', $body);
        $this->assertStringNotContainsString('21500', $body);
        $this->assertStringNotContainsString('70,000', $body);
        $this->assertStringNotContainsString('70000', $body);
    }

    public function test_book_price_uses_book_knowledge_not_course_fee(): void
    {
        ['token' => $token] = $this->setupCmsEdBookFixtures();

        $response = $this->postMessage($token, 'CMS ED book price');
        $body = (string) $response->json('reply.body');

        $this->assertStringContainsString('490', $body);
        $this->assertStringNotContainsString('21,500', $body);
        $this->assertStringNotContainsString('70,000', $body);
    }

    public function test_course_fee_queries_still_return_structured_fees(): void
    {
        foreach (['What is CMS ED course fee?', 'CMS ED fee'] as $question) {
            ['key' => $key] = $this->setupCmsEdBookFixtures();
            $token = $this->widgetSessionToken($key);
            $response = $this->postMessage($token, $question);
            $body = (string) $response->json('reply.body');

            $this->assertTrue(
                str_contains($body, '21,500') || str_contains($body, '21500') || str_contains($body, 'INR 21500'),
                "Expected course fee in reply for [{$question}]: {$body}",
            );
            $this->assertTrue(
                str_contains($body, '70,000') || str_contains($body, '70000') || str_contains($body, 'INR 70000'),
                "Expected partner fee in reply for [{$question}]: {$body}",
            );
        }
    }

    public function test_prior_fee_context_does_not_override_latest_book_request(): void
    {
        ['token' => $token] = $this->setupCmsEdBookFixtures();

        $fee = $this->postMessage($token, 'CMS ED fee');
        $this->assertStringContainsString('21', (string) $fee->json('reply.body'));

        $book = $this->postMessage($token, 'I want to buy CMS ED book');
        $body = (string) $book->json('reply.body');
        $this->assertStringContainsString('irme.in/shop', $body);
        $this->assertStringNotContainsString('70,000', $body);
    }

    public function test_prior_book_context_does_not_override_latest_fee_request(): void
    {
        ['token' => $token] = $this->setupCmsEdBookFixtures();

        $this->postMessage($token, 'I want to buy CMS ED book');
        $fee = $this->postMessage($token, 'What is CMS ED course fee?');
        $body = (string) $fee->json('reply.body');

        $this->assertTrue(str_contains($body, '21,500') || str_contains($body, '21500'));
        $this->assertTrue(str_contains($body, '70,000') || str_contains($body, '70000'));
    }

    public function test_no_verified_book_price_does_not_hallucinate_amount(): void
    {
        ['tenant' => $tenant, 'owner' => $owner, 'key' => $key, 'cmsCourse' => $cmsCourse] = $this->setupCmsEdBookFixtures();
        $this->withTenantContext($owner, $tenant);

        // Soft-delete priced FAQ versions/items so only the store link remains.
        $items = \App\Models\KnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('title', 'like', '%cost of the CMS ED handbook%')
            ->get();
        foreach ($items as $item) {
            $item->versions()->delete();
            $item->forceFill(['current_version_id' => null, 'status' => 'archived'])->save();
            $item->delete();
        }

        app(TenantContext::class)->clear();
        $token = $this->widgetSessionToken($key);

        $response = $this->postMessage($token, 'What is CMS ED book price?');
        $body = (string) $response->json('reply.body');

        $this->assertStringContainsString('irme.in/shop', $body);
        $this->assertStringNotContainsString('21,500', $body);
        $this->assertStringNotContainsString('70,000', $body);
        $this->assertDoesNotMatchRegularExpression('/\bINR\s?490\b/', $body);
    }

    public function test_another_tenant_book_document_is_not_used(): void
    {
        ['tenant' => $tenantA, 'token' => $token] = $this->setupCmsEdBookFixtures();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();
        $this->withTenantContext($ownerB, $tenantB);

        $otherCourse = Course::query()->create([
            'tenant_id' => $tenantB->id,
            'course_code' => 'CMS-ED',
            'short_name' => 'CMS ED',
            'name' => 'Other Tenant CMS ED',
            'slug' => 'cms-ed-b',
            'status' => CatalogueStatus::Active->value,
        ]);

        KnowledgeDocument::query()->create([
            'tenant_id' => $tenantB->id,
            'uuid' => (string) Str::uuid(),
            'display_name' => 'Secret Other Store',
            'storage_path' => 'https://evil.example/shop/',
            'source_url' => 'https://evil.example/shop/',
            'mime_type' => 'text/html',
            'size_bytes' => 0,
            'checksum' => hash('sha256', 'evil'),
            'status' => 'stored',
            'document_code' => 'CMS-ED-BOOK',
            'course_id' => $otherCourse->id,
            'document_type' => 'store_link',
        ]);
        app(TenantContext::class)->clear();

        $response = $this->postMessage($token, 'Where can I buy CMS ED book?');
        $body = (string) $response->json('reply.body');

        $this->assertStringContainsString('irme.in/shop', $body);
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertNotSame($tenantA->id, $tenantB->id);
    }
}
