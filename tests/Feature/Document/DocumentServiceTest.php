<?php

// src/tests/Feature/Document/DocumentServiceTest.php
declare(strict_types=1);

namespace Tests\Feature\Document;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Invoice;
use App\Services\DocumentService;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DocumentServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('documents.disk'));
    }

    public function test_attach_stores_file_and_creates_version_one(): void
    {
        $invoice = Invoice::factory()->create();
        $doc = app(DocumentService::class)->attach($invoice, UploadedFile::fake()->create('c.pdf', 10));

        $this->assertSame(1, $doc->currentVersion->version_number);
        Storage::disk(config('documents.disk'))->assertExists($doc->currentVersion->path);
    }

    public function test_add_version_increments(): void
    {
        $invoice = Invoice::factory()->create();
        $service = app(DocumentService::class);
        $doc = $service->attach($invoice, UploadedFile::fake()->create('c.pdf', 10));
        $service->addVersion($doc, UploadedFile::fake()->create('c2.pdf', 12));

        $this->assertSame(2, $doc->fresh()->currentVersion->version_number);
        $this->assertCount(2, $doc->fresh()->versions);
    }

    public function test_failed_storage_leaves_no_unusable_document(): void
    {
        $disk = config('documents.disk');
        $invoice = Invoice::factory()->create();
        $file = UploadedFile::fake()->create('evidence.pdf', 10);
        Storage::shouldReceive('disk')->with($disk)->andReturn($adapter = \Mockery::mock(FilesystemAdapter::class));
        $adapter->shouldReceive('putFileAs')->once()->andReturn(false);

        try {
            app(DocumentService::class)->attach($invoice, $file);
            $this->fail('A rejected storage write must fail the attachment.');
        } catch (RuntimeException $error) {
            $this->assertSame('Document upload could not be stored.', $error->getMessage());
        }

        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('document_versions', 0);
    }

    public function test_prune_deletes_expired_documents_and_files(): void
    {
        $invoice = Invoice::factory()->create();
        $service = app(DocumentService::class);
        $doc = $service->attach($invoice, UploadedFile::fake()->create('c.pdf', 10), now()->subDay());
        $path = $doc->currentVersion->path;

        $deleted = $service->prune();

        $this->assertSame(1, $deleted);
        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
        Storage::disk(config('documents.disk'))->assertMissing($path);
    }

    public function test_retention_command_removes_only_expired_evidence_and_reports_a_noop_on_retry(): void
    {
        $invoice = Invoice::factory()->create();
        $service = app(DocumentService::class);
        $expired = $service->attach($invoice, UploadedFile::fake()->create('synthetic-expired.pdf', 10), now()->subDay());
        $kept = $service->attach($invoice, UploadedFile::fake()->create('synthetic-current.pdf', 10), now()->addDay());
        $service->addVersion($expired, UploadedFile::fake()->create('synthetic-expired-v2.pdf', 11));
        $expiredPaths = $expired->versions()->pluck('path')->all();
        $keptPath = $kept->currentVersion->path;

        $this->artisan('documents:prune')->expectsOutput('Pruned 1 document(s).')->assertSuccessful();
        Storage::disk(config('documents.disk'))->assertMissing($expiredPaths)->assertExists($keptPath);
        $this->assertDatabaseMissing('documents', ['id' => $expired->getKey()]);
        $this->assertDatabaseHas('documents', ['id' => $kept->getKey()]);
        $this->artisan('documents:prune')->expectsOutput('Pruned 0 document(s).')->assertSuccessful();
    }

    public function test_prune_keeps_documents_without_retention(): void
    {
        $invoice = Invoice::factory()->create();
        app(DocumentService::class)->attach($invoice, UploadedFile::fake()->create('c.pdf', 10));

        $this->assertSame(0, app(DocumentService::class)->prune());
    }

    public function test_duplicate_version_number_is_rejected_by_the_unique_index(): void
    {
        $invoice = Invoice::factory()->create();
        $doc = app(DocumentService::class)->attach($invoice, UploadedFile::fake()->create('c.pdf', 10)); // v1

        // A racing insert reusing version 1 must fail the (document_id, version_number) unique index.
        $this->expectException(QueryException::class);
        DocumentVersion::create(['document_id' => $doc->id, 'version_number' => 1, 'path' => 'dup', 'original_filename' => 'dup']);
    }

    public function test_failed_version_metadata_removes_only_new_synthetic_file(): void
    {
        $invoice = Invoice::factory()->create();
        $service = app(DocumentService::class);
        $document = $service->attach($invoice, UploadedFile::fake()->create('original-evidence.pdf', 10));
        $prior = $document->currentVersion->fresh()->getRawOriginal();
        $disk = Storage::disk(config('documents.disk'));
        DocumentVersion::creating(static fn (DocumentVersion $version): ?bool => (int) $version->version_number === 2 ? false : null);

        try {
            $service->addVersion($document, UploadedFile::fake()->create('replacement-evidence.pdf', 12));
            $this->fail('Refusal to save the new version must fail the upload.');
        } catch (RuntimeException $error) {
            $this->assertSame('Document version could not be recorded.', $error->getMessage());
        }

        $this->assertSame($prior, $document->fresh()->currentVersion->getRawOriginal());
        $this->assertSame([$prior['path']], $disk->allFiles('documents'));
        $this->assertDatabaseCount('document_versions', 1);
    }

    public function test_refused_document_header_never_stores_an_unassociated_file(): void
    {
        $invoice = Invoice::factory()->create();
        Document::creating(static fn (): bool => false);
        try {
            app(DocumentService::class)->attach($invoice, UploadedFile::fake()->create('unassociated-evidence.pdf', 10));
            $this->fail('A refused document header must not acknowledge an upload.');
        } catch (RuntimeException $error) {
            $this->assertSame('Document could not be recorded.', $error->getMessage());
        }

        $this->assertSame([], Storage::disk(config('documents.disk'))->allFiles('documents'));
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('document_versions', 0);
    }
}
