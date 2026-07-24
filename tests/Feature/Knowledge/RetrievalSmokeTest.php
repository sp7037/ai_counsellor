<?php

namespace Tests\Feature\Knowledge;

use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Knowledge\PublishedKnowledgeSearchService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetrievalSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_aliased_fee_query_finds_canonical_fee_faq(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->withTenantContext($owner, $tenant);
        $service = app(KnowledgeItemService::class);
        $item = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => 'What is the Smoke Course fee?',
            'body' => 'The Smoke Course fee is INR 21500.',
        ], $owner);
        $service->publish($item, $owner);
        app(TenantContext::class)->clear();

        app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => 'Smoke Course',
            'alias' => 'cms ed',
            'status' => 'active',
        ]);

        $results = app(PublishedKnowledgeSearchService::class)->searchPublished($tenant, 'Cms ed fee', 5);
        $this->assertNotEmpty($results);
        $this->assertStringContainsString('21500', (string) ($results[0]['excerpt'] ?? ''));
    }
}
