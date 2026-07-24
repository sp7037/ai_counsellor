<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Visitor;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P4A safety tests for the read-only ai:knowledge-audit command.
 * These tests cover audit-tool safety only; they do not change any
 * retrieval, fallback, or lead behaviour.
 */
class KnowledgeAuditCommandTest extends TestCase
{
    use RefreshDatabase;

    private function exportDir(): string
    {
        $dir = storage_path('app/testing/p4a-audit-'.uniqid());
        register_shutdown_function(function () use ($dir): void {
            if (is_dir($dir)) {
                foreach (glob($dir.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        });

        return $dir;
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

    public function test_command_refuses_to_run_without_read_only_flag(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant();
        $dir = $this->exportDir();

        $this->artisan('ai:knowledge-audit', [
            '--tenant' => (string) $tenant->id,
            '--export' => $dir,
        ])->assertFailed();

        $this->assertFileDoesNotExist($dir.DIRECTORY_SEPARATOR.'audit-summary.json');
    }

    public function test_command_refuses_to_run_in_production_environment(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant();
        $dir = $this->exportDir();

        $this->app['env'] = 'production';

        try {
            $this->artisan('ai:knowledge-audit', [
                '--tenant' => (string) $tenant->id,
                '--export' => $dir,
                '--read-only' => true,
            ])->assertFailed();
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertFileDoesNotExist($dir.DIRECTORY_SEPARATOR.'audit-summary.json');
    }

    public function test_export_is_tenant_scoped_and_excludes_cross_tenant_records(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();

        $this->publishFaq($tenantA, $ownerA, 'Tenant A course fee', 'Tenant A fee is INR 21500.');
        $this->publishFaq($tenantB, $ownerB, 'Tenant B secret fee', 'Tenant B private fee is INR 99999.');

        $dir = $this->exportDir();

        $this->artisan('ai:knowledge-audit', [
            '--tenant' => (string) $tenantA->id,
            '--export' => $dir,
            '--read-only' => true,
        ])->assertSuccessful();

        $records = (string) file_get_contents($dir.DIRECTORY_SEPARATOR.'knowledge-records.csv');

        $this->assertStringContainsString('Tenant A course fee', $records);
        $this->assertStringNotContainsString('Tenant B secret fee', $records);
        $this->assertStringNotContainsString('99999', $records);
    }

    public function test_command_performs_no_database_writes(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->publishFaq($tenant, $owner, 'Fee FAQ', 'The course fee is INR 21500.');

        $visitor = Visitor::query()->create([
            'tenant_id' => $tenant->id,
            'fingerprint_hash' => 'test',
        ]);
        $conversation = Conversation::query()->create([
            'tenant_id' => $tenant->id,
            'visitor_id' => $visitor->id,
            'status' => 'open',
        ]);
        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => 'visitor',
            'body' => 'Kya fee h',
        ]);
        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'body' => 'I do not have verified details on this topic in our chat knowledge base.',
            'metadata' => ['type' => 'knowledge_fallback'],
        ]);

        $tables = ['knowledge_items', 'knowledge_versions', 'conversations', 'messages', 'leads', 'audit_logs', 'ai_runs'];
        $before = [];

        foreach ($tables as $table) {
            $before[$table] = [
                'count' => DB::table($table)->count(),
                'max_updated' => DB::table($table)->max('id'),
            ];
        }

        $dir = $this->exportDir();

        $this->artisan('ai:knowledge-audit', [
            '--tenant' => (string) $tenant->id,
            '--export' => $dir,
            '--read-only' => true,
        ])->assertSuccessful();

        foreach ($tables as $table) {
            $this->assertSame($before[$table]['count'], DB::table($table)->count(), $table.' row count changed');
            $this->assertSame($before[$table]['max_updated'], DB::table($table)->max('id'), $table.' rows were added');
        }
    }

    public function test_personal_data_is_masked_and_secrets_are_never_exported(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->publishFaq($tenant, $owner, 'Fee FAQ', 'The course fee is INR 21500.');

        $visitor = Visitor::query()->create([
            'tenant_id' => $tenant->id,
            'fingerprint_hash' => 'test',
        ]);
        $conversation = Conversation::query()->create([
            'tenant_id' => $tenant->id,
            'visitor_id' => $visitor->id,
            'status' => 'open',
        ]);
        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => 'visitor',
            'body' => 'My number is 9876543210 and email test@example.com, fee kya h',
        ]);
        Message::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'body' => 'Fallback reply',
            'metadata' => ['type' => 'knowledge_fallback'],
        ]);

        $dir = $this->exportDir();

        $this->artisan('ai:knowledge-audit', [
            '--tenant' => (string) $tenant->id,
            '--from' => now()->subDay()->toDateString(),
            '--to' => now()->addDay()->toDateString(),
            '--export' => $dir,
            '--read-only' => true,
        ])->assertSuccessful();

        $unanswered = (string) file_get_contents($dir.DIRECTORY_SEPARATOR.'unanswered-questions.csv');

        $this->assertStringContainsString('[mobile]', $unanswered);
        $this->assertStringContainsString('[email]', $unanswered);
        $this->assertStringNotContainsString('9876543210', $unanswered);
        $this->assertStringNotContainsString('test@example.com', $unanswered);

        foreach (glob($dir.'/*.csv') ?: [] as $csv) {
            $header = strtolower((string) fgets(fopen($csv, 'rb')));

            foreach (['api_key', 'secret', 'token_hash', 'key_hash', 'embedding'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $header, basename($csv).' exposes '.$forbidden);
            }
        }
    }

    public function test_exports_are_deterministic_across_runs(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->publishFaq($tenant, $owner, 'Fee FAQ', 'The course fee is INR 21500.');
        $this->publishFaq($tenant, $owner, 'Admission FAQ', 'Admission is open online.');

        $dirOne = $this->exportDir();
        $dirTwo = $this->exportDir();

        $this->artisan('ai:knowledge-audit', [
            '--tenant' => (string) $tenant->id,
            '--export' => $dirOne,
            '--read-only' => true,
        ])->assertSuccessful();

        $this->artisan('ai:knowledge-audit', [
            '--tenant' => (string) $tenant->id,
            '--export' => $dirTwo,
            '--read-only' => true,
        ])->assertSuccessful();

        foreach (['knowledge-records.csv', 'knowledge-aliases.csv', 'knowledge-sources.csv', 'lead-capture-gaps.csv'] as $file) {
            $this->assertSame(
                file_get_contents($dirOne.DIRECTORY_SEPARATOR.$file),
                file_get_contents($dirTwo.DIRECTORY_SEPARATOR.$file),
                $file.' differs between identical runs',
            );
        }
    }

    public function test_full_conversation_bodies_export_requires_explicit_flag(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $this->publishFaq($tenant, $owner, 'Fee FAQ', 'The course fee is INR 21500.');

        $dir = $this->exportDir();

        $this->artisan('ai:knowledge-audit', [
            '--tenant' => (string) $tenant->id,
            '--export' => $dir,
            '--read-only' => true,
        ])->assertSuccessful();

        $this->assertFileDoesNotExist($dir.DIRECTORY_SEPARATOR.'conversations-full.csv');
    }
}
