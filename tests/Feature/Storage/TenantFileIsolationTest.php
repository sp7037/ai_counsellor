<?php

namespace Tests\Feature\Storage;

use App\Enums\Tenancy\TenantRole;
use App\Services\Knowledge\KnowledgeDocumentService;
use App\Services\Knowledge\KnowledgeItemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TenantFileIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploaded_documents_use_separate_tenant_uuid_prefixes(): void
    {
        Storage::fake('local');
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createTenantWithMember(role: TenantRole::Owner);
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createTenantWithMember(role: TenantRole::Owner);
        $documents = app(KnowledgeDocumentService::class);

        $documentA = $documents->upload($tenantA, UploadedFile::fake()->create('a.pdf', 2, 'application/pdf'), $ownerA);
        $documentB = $documents->upload($tenantB, UploadedFile::fake()->create('b.pdf', 2, 'application/pdf'), $ownerB);

        $this->assertStringStartsWith('knowledge-documents/'.$tenantA->uuid.'/', $documentA->storage_path);
        $this->assertStringStartsWith('knowledge-documents/'.$tenantB->uuid.'/', $documentB->storage_path);
        $this->assertNotSame($documentA->storage_path, $documentB->storage_path);
        Storage::disk('local')->assertExists($documentA->storage_path);
        Storage::disk('local')->assertExists($documentB->storage_path);
    }

    public function test_foreign_tenant_knowledge_item_cannot_receive_uploaded_document(): void
    {
        Storage::fake('local');
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createTenantWithMember(role: TenantRole::Owner);
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createTenantWithMember(role: TenantRole::Owner);
        $this->withTenantContext($ownerB, $tenantB);
        $itemB = app(KnowledgeItemService::class)->createDraft($tenantB, [
            'type' => 'faq',
            'title' => 'Tenant B item',
            'body' => 'Private content',
        ], $ownerB);

        $this->expectException(ValidationException::class);
        app(KnowledgeDocumentService::class)->upload(
            $tenantA,
            UploadedFile::fake()->create('cross.pdf', 2, 'application/pdf'),
            $ownerA,
            $itemB,
        );
    }
}
