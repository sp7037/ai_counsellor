<?php

namespace Tests\Feature\Knowledge;

use App\Enums\Configuration\CatalogueStatus;
use App\Enums\Knowledge\KnowledgeFeeType;
use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Models\Course;
use App\Models\KnowledgeFee;
use App\Models\KnowledgeAlias;
use App\Models\WidgetSession;
use App\Services\Knowledge\ConversationKnowledgeContextService;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Knowledge\StructuredFeeResolver;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Structured KnowledgeFee resolution for CMS ED and related course aliases via the widget API.
 */
class StructuredFeeCourseResolutionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     tenant: \App\Models\Tenant,
     *     user: \App\Models\User,
     *     key: \App\Models\WidgetKey,
     *     cmsCourse: Course,
     *     token: string
     * }
     */
    private function setupCmsEdStructuredFees(bool $withPublishedFees = true): array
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

        if ($withPublishedFees) {
            $this->createPublishedFee($tenant, $cmsCourse, 'IRME Institute Direct Programme', 2150000);
            $this->createPublishedFee($tenant, $cmsCourse, 'University Partner Diploma Option', 7000000);
        }

        $token = $this->widgetSessionToken($key);

        app(TenantContext::class)->clear();

        return compact('tenant', 'owner', 'key', 'cmsCourse', 'token');
    }

    private function createPublishedFee($tenant, Course $course, string $variant, int $amountMinor): KnowledgeFee
    {
        return KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => $variant,
            'variant_label' => $variant,
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => $amountMinor,
            'currency' => 'INR',
            'billing_basis' => 'total',
            'course_id' => $course->id,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);
    }

    /**
     * @return array{tenant: \App\Models\Tenant, bnysCourse: Course, bnysFee: KnowledgeFee}
     */
    private function addBnysFixtures($tenant, $owner): array
    {
        $this->withTenantContext($owner, $tenant);

        $bnysCourse = Course::query()->create([
            'tenant_id' => $tenant->id,
            'course_code' => 'BNYS',
            'short_name' => 'BNYS',
            'name' => 'Bachelor of Naturopathy and Yogic Sciences (BNYS)',
            'slug' => 'bnys',
            'status' => CatalogueStatus::Active->value,
        ]);

        $bnysFee = $this->createPublishedFee($tenant, $bnysCourse, 'Standard programme', 3500000);

        app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => 'Bachelor of Naturopathy and Yogic Sciences (BNYS)',
            'alias' => 'bnys',
            'course_id' => $bnysCourse->id,
            'status' => KnowledgeAlias::STATUS_ACTIVE,
            'priority' => 100,
        ]);

        app(TenantContext::class)->clear();

        return compact('bnysCourse', 'bnysFee');
    }

    private function publishFaq($tenant, $owner, string $title, string $body): object
    {
        $this->withTenantContext($owner, $tenant);
        $service = app(KnowledgeItemService::class);
        $item = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => $title,
            'body' => $body,
        ], $owner);
        $published = $service->publish($item, $owner);
        app(TenantContext::class)->clear();

        return $published;
    }

    private function postWidgetMessage(string $token, string $body): string
    {
        $response = $this->postJson('/widget/v1/messages', [
            'body' => $body,
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        return (string) $response->json('reply.body');
    }

    private function seedConversationContext($tenant, string $entity, int $courseId): void
    {
        $sessionConversationId = WidgetSession::query()
            ->where('tenant_id', $tenant->id)
            ->value('conversation_id');

        $conversation = \App\Models\Conversation::query()->findOrFail($sessionConversationId);

        app(ConversationKnowledgeContextService::class)->rememberSuccessfulEntity(
            $conversation,
            $entity,
            null,
            null,
            'fee',
            $entity,
            true,
            $courseId,
        );
    }

    public function test_cms_ed_explicit_fee_message_returns_both_structured_amounts_not_bnys(): void
    {
        $setup = $this->setupCmsEdStructuredFees();
        $this->addBnysFixtures($setup['tenant'], $setup['owner']);

        $body = $this->postWidgetMessage($setup['token'], 'What is the CMS ED fee?');

        $this->assertStringContainsString('21,500', $body);
        $this->assertStringContainsString('70,000', $body);
        $this->assertStringNotContainsString('35,000', $body);
    }

    public function test_cms_ed_alias_variants_resolve_to_same_course(): void
    {
        ['tenant' => $tenant] = $this->setupCmsEdStructuredFees();
        $resolver = app(StructuredFeeResolver::class);

        foreach (['CMSED fee', 'CMS-ED fees', 'Primary Health Care fee'] as $message) {
            $alias = app(KnowledgeAliasResolver::class)->resolve($tenant, $message);
            $this->assertNotSame('none', $alias['status'], "Expected alias hit for: {$message}");

            $understanding = app(\App\Services\Knowledge\QueryUnderstandingService::class)
                ->understand($message, null, $alias['hits']);

            $resolution = $resolver->resolveForUnderstanding($tenant, $understanding);
            $this->assertSame('CMS-ED', $resolution['course']?->course_code);
            $this->assertCount(2, $resolution['fees']);
        }
    }

    public function test_bnys_conversation_context_is_overridden_by_explicit_cms_ed_fee_question(): void
    {
        $setup = $this->setupCmsEdStructuredFees();
        $bnys = $this->addBnysFixtures($setup['tenant'], $setup['owner']);

        $this->seedConversationContext(
            $setup['tenant'],
            'Bachelor of Naturopathy and Yogic Sciences (BNYS)',
            (int) $bnys['bnysCourse']->id,
        );

        $body = $this->postWidgetMessage($setup['token'], 'What is the CMS ED course fee?');

        $this->assertStringContainsString('21,500', $body);
        $this->assertStringContainsString('70,000', $body);
        $this->assertStringNotContainsString('35,000', $body);
    }

    public function test_cms_ed_conversation_context_is_overridden_by_explicit_bnys_fee_question(): void
    {
        $setup = $this->setupCmsEdStructuredFees();
        $bnys = $this->addBnysFixtures($setup['tenant'], $setup['owner']);

        $this->seedConversationContext(
            $setup['tenant'],
            'Primary Health Care (CMS ED)',
            (int) $setup['cmsCourse']->id,
        );

        $body = $this->postWidgetMessage($setup['token'], 'What is the BNYS fee?');

        $this->assertStringContainsString('35,000', $body);
        $this->assertStringNotContainsString('21,500', $body);
        $this->assertStringNotContainsString('70,000', $body);
    }

    public function test_draft_and_archived_fees_are_excluded_from_ai_answer(): void
    {
        $setup = $this->setupCmsEdStructuredFees();

        KnowledgeFee::query()->create([
            'tenant_id' => $setup['tenant']->id,
            'label' => 'Draft option',
            'variant_label' => 'Draft option',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 1111100,
            'currency' => 'INR',
            'course_id' => $setup['cmsCourse']->id,
            'status' => KnowledgePublishableStatus::Draft->value,
        ]);

        KnowledgeFee::query()->create([
            'tenant_id' => $setup['tenant']->id,
            'label' => 'Archived option',
            'variant_label' => 'Archived option',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2222200,
            'currency' => 'INR',
            'course_id' => $setup['cmsCourse']->id,
            'status' => KnowledgePublishableStatus::Archived->value,
        ]);

        $body = $this->postWidgetMessage($setup['token'], 'CMS ED fee please');

        $this->assertStringContainsString('21,500', $body);
        $this->assertStringContainsString('70,000', $body);
        $this->assertStringNotContainsString('11,111', $body);
        $this->assertStringNotContainsString('22,222', $body);
    }

    public function test_no_cross_course_fee_fallback_when_cms_ed_has_no_published_fees(): void
    {
        $setup = $this->setupCmsEdStructuredFees(withPublishedFees: false);
        $this->addBnysFixtures($setup['tenant'], $setup['owner']);

        $body = strtolower($this->postWidgetMessage($setup['token'], 'What is the CMS ED fee?'));

        $this->assertStringNotContainsString('35,000', $body);
        $this->assertStringNotContainsString('35000', $body);
        $this->assertStringNotContainsString('21,500', $body);
        $this->assertStringNotContainsString('21500', $body);
        $this->assertStringNotContainsString('70,000', $body);
        $this->assertStringNotContainsString('70000', $body);
    }

    public function test_lead_collection_follows_factual_fee_answer_not_instead_of_it(): void
    {
        $setup = $this->setupCmsEdStructuredFees();

        $body = $this->postWidgetMessage($setup['token'], 'CMS ED fee kitni hai?');

        $feePos = mb_stripos($body, '21,500') ?: mb_stripos($body, '21500');
        $this->assertNotFalse($feePos, 'Expected CMS ED fee amount in reply: '.$body);
        $this->assertStringContainsString('70,000', $body);

        $namePos = mb_stripos($body, 'naam') ?: mb_stripos($body, 'name');
        if ($namePos !== false) {
            $this->assertLessThan($namePos, $feePos, 'Fee amounts should appear before lead name ask.');
        }
    }

    public function test_bnys_dbys_bpt_alias_faq_fee_path_still_works(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);

        $this->publishFaq($tenant, $owner, 'What is the BNYS fee?', 'The BNYS fee is INR 35000 per year.');
        app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => 'BNYS',
            'alias' => 'bnys',
            'status' => KnowledgeAlias::STATUS_ACTIVE,
            'priority' => 100,
        ]);

        $token = $this->widgetSessionToken($key);
        $body = $this->postWidgetMessage($token, 'BNYS fee');

        $this->assertTrue(
            str_contains(strtolower($body), '35000')
            || str_contains(strtolower($body), '35,000')
            || str_contains(strtolower($body), 'bnys'),
            'Expected BNYS FAQ fee path reply, got: '.$body,
        );
    }
}
