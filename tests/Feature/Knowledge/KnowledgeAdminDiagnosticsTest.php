<?php

namespace Tests\Feature\Knowledge;

use App\Enums\Conversations\MessageRole;
use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Leads\LeadSource;
use App\Enums\Tenancy\TenantRole;
use App\Models\KnowledgeAlias;
use App\Models\Lead;
use App\Models\Message;
use App\Models\TenantEntitlementOverride;
use App\Enums\Billing\PlanFeature;
use App\Services\Knowledge\CounsellorSettingsService;
use App\Services\Knowledge\KnowledgeAliasAdminService;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeDiagnosticsService;
use App\Services\Knowledge\KnowledgeExportService;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Knowledge\KnowledgeSearchDryRunService;
use App\Services\Knowledge\UnansweredQuestionReviewService;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantSiteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * P4D knowledge admin diagnostics: inventory, aliases, export, health,
 * unanswered review, search debugger, counsellor settings, and auth gates.
 */
class KnowledgeAdminDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private function publishFaq($tenant, $owner, string $title, string $body, ?int $siteId = null): object
    {
        $this->withTenantContext($owner, $tenant);
        $service = app(KnowledgeItemService::class);
        $item = $service->createDraft($tenant, array_filter([
            'type' => 'faq',
            'title' => $title,
            'body' => $body,
            'tenant_site_id' => $siteId,
        ], fn ($v) => $v !== null), $owner);
        $published = $service->publish($item, $owner);
        app(TenantContext::class)->clear();

        return $published;
    }

    private function createFallbackPair(
        $tenant,
        string $visitorQuestion,
        string $assistantBody = 'I do not have verified details yet.',
        ?int $siteId = null,
        array $assistantMeta = ['type' => 'knowledge_fallback'],
    ): array {
        $conversation = $this->createTestConversation($tenant, array_filter([
            'tenant_site_id' => $siteId,
        ], fn ($v) => $v !== null));

        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => MessageRole::Visitor->value,
            'body' => $visitorQuestion,
        ]);

        $assistant = Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => MessageRole::Assistant->value,
            'body' => $assistantBody,
            'metadata' => $assistantMeta,
        ]);

        return compact('conversation', 'assistant');
    }

    // --- A. Inventory ---

    public function test_inventory_tenant_isolation_site_filter_pagination_and_empty_state(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();

        $siteA = $tenantA->sites()->where('is_default', true)->firstOrFail();
        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenantA->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 5,
            'created_by' => $ownerA->id,
        ]);
        $siteBLocal = app(TenantSiteService::class)->create($tenantA, [
            'name' => 'Site A Secondary',
            'primary_domain' => 'site-a-secondary.example',
        ], $ownerA);

        $this->publishFaq($tenantA, $ownerA, 'Alpha Care global policy', 'Shared answer for all sites at Alpha Care.');
        $this->publishFaq($tenantA, $ownerA, 'Site A only policy', 'Answer visible only on Site A.', $siteA->id);
        $this->publishFaq($tenantA, $ownerA, 'Site B local secret', 'Hidden from Site A filter.', $siteBLocal->id);
        $this->publishFaq($tenantB, $ownerB, 'Tenant B secret inventory item', 'Must never appear in tenant A diagnostics.');

        $diagnostics = app(KnowledgeDiagnosticsService::class);

        $inventoryA = $diagnostics->inventory($tenantA);
        $titlesA = collect($inventoryA->items())->pluck('title');
        $this->assertTrue($titlesA->contains('Alpha Care global policy'));
        $this->assertTrue($titlesA->contains('Site A only policy'));
        $this->assertFalse($titlesA->contains('Tenant B secret inventory item'));

        $foreignSiteFilter = $diagnostics->inventory($tenantA, ['tenant_site_id' => $tenantB->sites()->value('id')]);
        $this->assertSame(0, $foreignSiteFilter->total());

        $siteAFilter = $diagnostics->inventory($tenantA, ['tenant_site_id' => $siteA->id]);
        $filteredTitles = collect($siteAFilter->items())->pluck('title');
        $this->assertTrue($filteredTitles->contains('Alpha Care global policy'));
        $this->assertTrue($filteredTitles->contains('Site A only policy'));
        $this->assertFalse($filteredTitles->contains('Site B local secret'));

        for ($i = 1; $i <= 6; $i++) {
            $this->publishFaq($tenantA, $ownerA, "Pagination item {$i}", "Body for pagination item {$i} with enough content.");
        }
        $page1 = $diagnostics->inventory($tenantA, ['per_page' => 5]);
        $this->assertCount(5, $page1->items());
        $this->assertGreaterThan(5, $page1->total());
        $this->assertSame(2, $page1->lastPage());

        ['tenant' => $emptyTenant, 'user' => $emptyOwner] = $this->createWidgetReadyTenant();
        $empty = $diagnostics->inventory($emptyTenant);
        $this->assertSame(0, $empty->total());
        $this->assertSame([], $empty->items());
    }

    // --- B. Aliases ---

    public function test_alias_create_normalisation_duplicate_ambiguity_disabled_and_cross_tenant_rejection(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();

        $admin = app(KnowledgeAliasAdminService::class);

        $this->actingAs($ownerA);
        $this->withTenantContext($ownerA, $tenantA);

        $result = $admin->create($tenantA, [
            'alias' => 'Cms-ED',
            'canonical_label' => 'Alpha Care',
            'status' => KnowledgeAlias::STATUS_ACTIVE,
        ], $ownerA);

        $this->assertSame('cms ed', $result['alias']->alias_normalized);
        $this->assertSame('cms ed', $admin->normalizePreview('Cms-ED'));

        $this->expectException(ValidationException::class);
        $admin->create($tenantA, [
            'alias' => 'CMS ED',
            'canonical_label' => 'Alpha Care',
            'status' => KnowledgeAlias::STATUS_ACTIVE,
        ], $ownerA);
    }

    public function test_alias_ambiguity_warning_when_same_normalised_maps_to_different_canonicals(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $admin = app(KnowledgeAliasAdminService::class);

        $admin->create($tenant, [
            'alias' => 'shared alias',
            'canonical_label' => 'Course One',
            'status' => KnowledgeAlias::STATUS_ACTIVE,
        ], $owner);

        $result = $admin->create($tenant, [
            'alias' => 'Shared Alias',
            'canonical_label' => 'Course Two',
            'status' => KnowledgeAlias::STATUS_ACTIVE,
        ], $owner);

        $this->assertNotNull($result['ambiguity_warning']);
        $this->assertStringContainsString('Ambiguity warning', (string) $result['ambiguity_warning']);
        $this->assertSame('ambiguous', app(KnowledgeAliasResolver::class)->resolve($tenant, 'shared alias')['status']);
    }

    public function test_disabled_alias_no_longer_resolves(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $admin = app(KnowledgeAliasAdminService::class);
        $resolver = app(KnowledgeAliasResolver::class);

        $created = $admin->create($tenant, [
            'alias' => 'alpha care',
            'canonical_label' => 'Alpha Care',
            'status' => KnowledgeAlias::STATUS_ACTIVE,
        ], $owner);

        $this->assertSame('alias', $resolver->resolve($tenant, 'alpha care fee')['status']);

        $admin->setStatus($tenant, $created['alias'], KnowledgeAlias::STATUS_DISABLED, $owner);
        $this->assertSame('none', $resolver->resolve($tenant, 'alpha care fee')['status']);
    }

    public function test_alias_cross_tenant_knowledge_item_id_rejected(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();
        $itemB = $this->publishFaq($tenantB, $ownerB, 'Foreign item', 'Foreign item body with sufficient length.');

        $this->expectException(ValidationException::class);
        app(KnowledgeAliasAdminService::class)->create($tenantA, [
            'alias' => 'foreign link',
            'canonical_label' => 'Alpha Care',
            'knowledge_item_id' => $itemB->id,
            'status' => KnowledgeAlias::STATUS_ACTIVE,
        ], $ownerA);
    }

    public function test_alias_unauthorised_staff_cannot_manage(): void
    {
        ['tenant' => $tenant, 'user' => $staff] = $this->createTenantWithMember(role: TenantRole::Staff);
        $this->actingAs($staff);

        $this->assertTrue(Gate::forUser($staff)->allows('viewKnowledgeDiagnostics', $tenant));
        $this->assertTrue(Gate::forUser($staff)->denies('manageKnowledgeAliases', $tenant));

        $this->get(route('tenant.knowledge.aliases', $tenant))->assertOk();

        Volt::test('tenant.knowledge.aliases', ['tenant' => $tenant])
            ->call('openCreate')
            ->assertForbidden();
    }

    // --- C. Export ---

    public function test_export_csv_json_zip_are_tenant_scoped_without_secrets_and_use_private_path(): void
    {
        Storage::fake('local');

        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();

        $this->configureTenantAi($tenantA, $ownerA, [
            'credential_mode' => 'tenant_key_required',
            'api_key' => 'sk-export-secret-never-leak',
        ]);

        $this->publishFaq($tenantA, $ownerA, 'Alpha Care export FAQ', 'Alpha Care fee is INR 15000 for export testing.');
        $this->publishFaq($tenantB, $ownerB, 'Tenant B export secret', 'Tenant B must not appear in tenant A export payload.');

        app(KnowledgeAliasAdminService::class)->create($tenantA, [
            'alias' => 'alpha care',
            'canonical_label' => 'Alpha Care',
        ], $ownerA);

        $exportService = app(KnowledgeExportService::class);
        $forbiddenNeedles = ['sk-export-secret-never-leak', 'encrypted_api_key', 'api_key', 'system prompt', 'embedding'];

        foreach (['csv', 'json', 'zip'] as $format) {
            $result = $exportService->export($tenantA, $format, null, $ownerA);

            $this->assertSame('local', $result['disk']);
            $this->assertStringStartsWith('private/knowledge-exports/'.$tenantA->uuid.'/', $result['path']);
            $this->assertStringNotContainsString('public/', $result['path']);
            $this->assertMatchesRegularExpression('/^knowledge-export-[a-z0-9\-]+-\d{8}-\d{6}/', $result['filename']);

            Storage::disk('local')->assertExists($result['path']);
            $raw = Storage::disk('local')->get($result['path']);

            $this->assertStringNotContainsString('Tenant B export secret', $raw);
            foreach ($forbiddenNeedles as $needle) {
                $this->assertStringNotContainsStringIgnoringCase($needle, $raw, "Export {$format} leaked forbidden string: {$needle}");
            }

            if ($format === 'json') {
                $payload = json_decode($raw, true);
                $this->assertSame($tenantA->uuid, $payload['tenant_uuid']);
                $titles = collect($payload['datasets']['knowledge_records'])->pluck('title');
                $this->assertTrue($titles->contains('Alpha Care export FAQ'));
                $this->assertFalse($titles->contains('Tenant B export secret'));
            }
        }
    }

    public function test_export_site_filter_excludes_other_site_only_records(): void
    {
        Storage::fake('local');

        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $siteA = $tenant->sites()->where('is_default', true)->firstOrFail();
        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 5,
            'created_by' => $owner->id,
        ]);
        $siteB = app(TenantSiteService::class)->create($tenant, [
            'name' => 'Site B',
            'primary_domain' => 'site-b-export.example',
        ], $owner);

        $this->publishFaq($tenant, $owner, 'Global export item', 'Global export body with enough characters.');
        $this->publishFaq($tenant, $owner, 'Site B only export', 'Site B only export body with enough characters.', $siteB->id);

        $result = app(KnowledgeExportService::class)->export($tenant, 'json', $siteA->id, $owner);
        $payload = json_decode(Storage::disk('local')->get($result['path']), true);
        $titles = collect($payload['datasets']['knowledge_records'])->pluck('title');

        $this->assertTrue($titles->contains('Global export item'));
        $this->assertFalse($titles->contains('Site B only export'));
        $this->assertStringContainsString('-site'.$siteA->id.'-', $result['filename']);
    }

    // --- D. Health ---

    public function test_health_report_counts_issues_and_scopes_conflicts_by_entity(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();

        $this->publishFaq($tenantA, $ownerA, 'What is the Alpha Care (Alpha Care) fee?', 'The Alpha Care fee is INR 12000 total for the programme.');
        $this->publishFaq($tenantA, $ownerA, 'What is the Beta Care (Beta Care) fee?', 'The Beta Care fee is INR 18000 total for the programme.');
        $this->publishFaq($tenantA, $ownerA, 'Alpha Care admission steps', 'Apply online with registration documents and photo ID.');
        $this->publishFaq($tenantA, $ownerA, 'Alpha Care admission steps', 'Apply online with registration documents and valid photo ID copy.');
        $this->publishFaq($tenantA, $ownerA, 'Thin Alpha Care answer', 'Short.');
        $this->publishFaq($tenantA, $ownerA, 'No alias published item', 'This published item intentionally has no aliases linked yet.');

        app(KnowledgeAliasAdminService::class)->create($tenantA, [
            'alias' => 'dup alias',
            'canonical_label' => 'Entity One',
        ], $ownerA);
        app(KnowledgeAliasAdminService::class)->create($tenantA, [
            'alias' => 'Dup Alias',
            'canonical_label' => 'Entity Two',
        ], $ownerA);

        $this->createFallbackPair($tenantA, 'Unknown question about fees?', siteId: null);

        $healthA = app(KnowledgeDiagnosticsService::class)->healthReport($tenantA);
        $healthB = app(KnowledgeDiagnosticsService::class)->healthReport($tenantB);

        $this->assertGreaterThanOrEqual(1, $healthA['without_aliases']);
        $this->assertGreaterThanOrEqual(1, $healthA['thin_or_empty_answers']);
        $this->assertGreaterThanOrEqual(1, $healthA['duplicate_canonical_questions']);
        $this->assertGreaterThanOrEqual(1, $healthA['ambiguous_aliases']);
        $this->assertSame(0, $healthA['conflicts']['fee'], 'Different entities with different fees must not count as conflict.');
        $this->assertGreaterThanOrEqual(1, $healthA['unanswered_question_count']);
        $this->assertArrayHasKey('knowledge_fallback', $healthA['fallback_frequency']);
        $this->assertSame(0, $healthB['unanswered_question_count']);
    }

    public function test_health_detects_same_entity_fee_conflict(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();

        $this->publishFaq($tenant, $owner, 'What is the Alpha Care (Alpha Care) fee?', 'The Alpha Care fee is INR 12000.');
        $this->publishFaq($tenant, $owner, 'Alpha Care (Alpha Care) updated fee', 'The Alpha Care fee is INR 15000 after revision.');

        $health = app(KnowledgeDiagnosticsService::class)->healthReport($tenant);
        $this->assertGreaterThanOrEqual(1, $health['conflicts']['fee']);
    }

    // --- E. Unanswered ---

    public function test_unanswered_lists_fallback_without_pii_and_supports_review_and_draft_faq(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $site = $tenant->sites()->where('is_default', true)->firstOrFail();

        $pair = $this->createFallbackPair(
            $tenant,
            'What is the Alpha Care weekend batch fee?',
            'I could not find verified Alpha Care weekend batch details.',
            $site->id,
            ['type' => 'knowledge_fallback', 'fallback_stage' => 'knowledge_fallback'],
        );

        Lead::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $pair['conversation']->id,
            'source' => LeadSource::WidgetConversation->value,
            'full_name' => 'Test Visitor',
            'mobile' => '+919876543210',
            'email' => 'visitor-secret@example.test',
        ]);

        $rows = app(KnowledgeDiagnosticsService::class)->unansweredQuestions($tenant)->items();
        $this->assertNotEmpty($rows);

        $encoded = json_encode($rows);
        $this->assertStringNotContainsString('+919876543210', (string) $encoded);
        $this->assertStringNotContainsString('visitor-secret@example.test', (string) $encoded);
        $this->assertSame('pending', $rows[0]['review_status']);
        $this->assertSame('knowledge_fallback', $rows[0]['assistant_response_type']);

        $review = app(UnansweredQuestionReviewService::class);
        $review->markReviewed($tenant, $pair['assistant']->uuid, $owner);
        $reviewed = app(KnowledgeDiagnosticsService::class)->unansweredQuestions($tenant, ['review_status' => 'reviewed'])->items();
        $this->assertNotEmpty($reviewed);
        $this->assertSame('reviewed', $reviewed[0]['review_status']);

        $draft = $review->createDraftFaqFromQuestion(
            $tenant,
            $pair['assistant']->uuid,
            'What is the Alpha Care weekend batch fee?',
            'Draft human answer for weekend batch enquiry.',
            $owner,
            $site->id,
        );

        $this->assertSame(KnowledgeItemStatus::Draft->value, $draft->status->value ?? $draft->status);
        $this->assertSame($tenant->id, $draft->tenant_id);
        $this->assertNull($draft->published_at);
        $this->assertDatabaseMissing('knowledge_items', [
            'id' => $draft->id,
            'status' => KnowledgeItemStatus::Published->value,
        ]);
    }

    // --- F. Debugger ---

    public function test_search_debugger_dry_run_writes_nothing_and_resolves_aliases(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantOther, 'user' => $ownerOther] = $this->createWidgetReadyTenant();

        $this->publishFaq($tenant, $owner, 'What is the Alpha Care fee?', 'The Alpha Care fee is INR 21500 total.');
        $this->publishFaq($tenantOther, $ownerOther, 'Other tenant secret course fee', 'Other tenant fee is INR 99999.');
        app(KnowledgeAliasAdminService::class)->create($tenant, [
            'alias' => 'cms ed',
            'canonical_label' => 'Alpha Care',
        ], $owner);

        $before = [
            'leads' => DB::table('leads')->where('tenant_id', $tenant->id)->count(),
            'conversations' => DB::table('conversations')->where('tenant_id', $tenant->id)->count(),
            'messages' => DB::table('messages')->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
                ->where('conversations.tenant_id', $tenant->id)->count(),
            'ai_runs' => DB::table('ai_runs')->where('tenant_id', $tenant->id)->count(),
        ];

        $result = app(KnowledgeSearchDryRunService::class)->dryRun($tenant, 'Cms ed fee', []);

        $this->assertSame([], $result['database_writes_detected']);
        $this->assertSame('alias', $result['alias_resolution']['status']);
        $this->assertNotEmpty($result['alias_resolution']['hits']);
        $this->assertFalse(collect($result['candidates'])->pluck('title')->contains('Other tenant secret course fee'));

        $after = [
            'leads' => DB::table('leads')->where('tenant_id', $tenant->id)->count(),
            'conversations' => DB::table('conversations')->where('tenant_id', $tenant->id)->count(),
            'messages' => DB::table('messages')->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
                ->where('conversations.tenant_id', $tenant->id)->count(),
            'ai_runs' => DB::table('ai_runs')->where('tenant_id', $tenant->id)->count(),
        ];
        $this->assertSame($before, $after);
    }

    public function test_search_debugger_unauthorised_staff_gets_forbidden_on_manage_routes(): void
    {
        ['tenant' => $tenant] = $this->createTenantWithMember(role: TenantRole::Staff);
        ['tenant' => $tenantOwner, 'user' => $owner] = $this->createTenantWithMember(role: TenantRole::Owner);

        $staff = \App\Models\User::factory()->create();
        \App\Models\TenantMembership::factory()->create([
            'tenant_id' => $tenantOwner->id,
            'user_id' => $staff->id,
            'role' => TenantRole::Staff->value,
            'status' => \App\Enums\Tenancy\MembershipStatus::Active->value,
        ]);

        $this->actingAs($staff);
        $this->get(route('tenant.knowledge.search-debugger', $tenantOwner))->assertOk();

        $this->get(route('tenant.knowledge.export.download', $tenantOwner).'?format=csv')
            ->assertForbidden();
    }

    // --- G. Settings ---

    public function test_counsellor_settings_save_contact_and_reject_invalid_values(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $service = app(CounsellorSettingsService::class);

        $saved = $service->updateTenant($tenant, [
            CounsellorSettingsService::META_CONTACT => [
                'support_email' => 'help@alpha-care.example',
                'whatsapp' => '+919900112233',
                'enquiry_url' => 'https://alpha-care.example/enquiry',
                'contact_after_failures' => 3,
                'channels' => ['email' => true, 'whatsapp' => false, 'enquiry_url' => true],
            ],
        ], $owner);

        $this->assertSame('help@alpha-care.example', $saved['knowledge_contact']['support_email']);

        $public = $service->publicContactPayload($tenant);
        $this->assertSame('help@alpha-care.example', $public['email']);
        $this->assertNull($public['whatsapp']);

        $invalidCases = [
            ['enquiry_url' => 'javascript:alert(1)'],
            ['support_email' => 'not-an-email'],
            ['contact_after_failures' => 0],
            ['contact_after_failures' => 99],
        ];
        foreach ($invalidCases as $contactPatch) {
            try {
                $service->validatedContact(array_merge([
                    'support_email' => '',
                    'whatsapp' => '',
                    'enquiry_url' => '',
                    'contact_after_failures' => 2,
                ], $contactPatch));
                $this->fail('Expected ValidationException for '.json_encode($contactPatch));
            } catch (ValidationException) {
                // expected
            }
        }

        try {
            $service->validatedProgressive([
                'field_order' => ['full_name', 'full_name'],
                'required_fields' => [],
                'optional_fields' => [],
                'disabled_fields' => [],
            ]);
            $this->fail('Expected duplicate field_order rejection.');
        } catch (ValidationException) {
            // expected
        }

        try {
            $service->validatedProgressive([
                'field_order' => ['full_name', 'mobile'],
                'required_fields' => ['mobile'],
                'optional_fields' => [],
                'disabled_fields' => ['mobile'],
            ]);
            $this->fail('Expected required+disabled conflict rejection.');
        } catch (ValidationException) {
            // expected
        }
    }

    public function test_counsellor_settings_cannot_be_updated_for_another_tenant(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();

        $this->actingAs($ownerA);
        $this->assertTrue(Gate::forUser($ownerA)->denies('manageCounsellorSettings', $tenantB));

        $this->actingAs($ownerB);
        $updated = app(CounsellorSettingsService::class)->updateTenant($tenantB, [
            CounsellorSettingsService::META_CONTACT => [
                'support_email' => 'owner-b@alpha-care.example',
                'whatsapp' => '',
                'enquiry_url' => '',
                'contact_after_failures' => 2,
            ],
        ], $ownerB);
        $this->assertSame('owner-b@alpha-care.example', $updated['knowledge_contact']['support_email']);

        $this->actingAs($ownerA);
        $this->assertTrue(Gate::forUser($ownerA)->denies('manageCounsellorSettings', $tenantB));

        $effectiveB = app(CounsellorSettingsService::class)->effective($tenantB->fresh(['settings']));
        $this->assertSame('owner-b@alpha-care.example', $effectiveB['knowledge_contact']['support_email']);
    }

    // --- H. Auth ---

    public function test_auth_staff_can_view_inventory_but_not_export_download_guest_redirects(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $staff = \App\Models\User::factory()->create();
        \App\Models\TenantMembership::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'role' => TenantRole::Staff->value,
            'status' => \App\Enums\Tenancy\MembershipStatus::Active->value,
        ]);

        $this->actingAs($staff);
        $this->get(route('tenant.knowledge.inventory', $tenant))->assertOk();
        $this->get(route('tenant.knowledge.export.download', $tenant).'?format=csv')->assertForbidden();

        auth()->logout();
        $this->get(route('tenant.knowledge.inventory', $tenant))->assertRedirect(route('login'));
    }
}
