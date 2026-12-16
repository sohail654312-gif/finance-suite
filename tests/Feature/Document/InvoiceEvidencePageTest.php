<?php

declare(strict_types=1);

use App\Filament\App\Resources\Bills\Pages\EditBill;
use App\Filament\App\Resources\Invoices\Pages\EditInvoice;
use App\Filament\App\Resources\Invoices\RelationManagers\DocumentsRelationManager;
use App\Models\Bill;
use App\Models\Invoice;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('versions and downloads invoice evidence within the selected team', function (): void {
    $teams = app(TeamManagementService::class);
    $owner = User::factory()->create();
    $team = $teams->createPersonalTeamForUser($owner);
    $foreign = $teams->createPersonalTeamForUser(User::factory()->create());
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey()]);
    $foreignInvoice = Invoice::factory()->create(['team_id' => $foreign->getKey()]);
    $disk = Storage::fake(config('documents.disk'));
    $documents = app(DocumentService::class);
    $attachment = $documents->attach($invoice, UploadedFile::fake()->create('evidence.pdf', 1));
    $foreignAttachment = $documents->attach($foreignInvoice, UploadedFile::fake()->create('foreign.pdf', 1));

    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    expect(DocumentsRelationManager::canViewForRecord($invoice, EditInvoice::class))->toBeTrue()
        ->and(DocumentsRelationManager::canViewForRecord($foreignInvoice, EditInvoice::class))->toBeFalse();

    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $invoice, 'pageClass' => EditInvoice::class])
        ->assertCanSeeTableRecords([$attachment])
        ->assertCanNotSeeTableRecords([$foreignAttachment])
        ->callAction(TestAction::make('uploadVersion')->table($attachment), data: [
            'file' => UploadedFile::fake()->create('revised.pdf', 2),
        ])
        ->assertHasNoActionErrors()
        ->callAction(TestAction::make('download')->table($attachment))
        ->assertFileDownloaded('evidence.pdf');

    expect($attachment->fresh()->currentVersion->version_number)->toBe(2)
        ->and($foreignAttachment->fresh()->currentVersion->version_number)->toBe(1);
    $disk->assertExists($attachment->fresh()->currentVersion->path);
});

it('stores the original invoice attachment with its selected retention date through the invoice page', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey()]);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    $disk = Storage::fake(config('documents.disk'));
    $before = $invoice->fresh()->getRawOriginal();

    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $invoice, 'pageClass' => EditInvoice::class])
        ->callAction(TestAction::make('attach')->table(), data: [
            'file' => UploadedFile::fake()->createWithContent('synthetic-checklist.txt', 'Synthetic receipt review evidence'),
            'retention_until' => '2027-12-31',
        ])->assertHasNoActionErrors();

    $document = $invoice->documents()->sole();
    $version = $document->versions()->sole();
    expect($document->name)->toBe('synthetic-checklist.txt')
        ->and($document->team_id)->toBe($team->getKey())
        ->and($document->retention_until->toDateString())->toBe('2027-12-31')
        ->and($version->uploaded_by)->toBe($owner->getKey())
        ->and($version->version_number)->toBe(1)
        ->and($disk->get($version->path))->toBe('Synthetic receipt review evidence')
        ->and($invoice->fresh()->getRawOriginal())->toBe($before);
});

it('keeps bill evidence in the persisted workspace and separates read from write', function (): void {
    $teams = app(TeamManagementService::class);
    $writer = User::factory()->create();
    $team = $teams->createPersonalTeamForUser($writer);
    $foreign = $teams->createPersonalTeamForUser(User::factory()->create());
    $other = Bill::factory()->create(['team_id' => $foreign->getKey()]);
    $bill = Bill::factory()->create(['team_id' => $team->getKey()]);
    $disk = Storage::fake(config('documents.disk'));
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    $this->actingAs($writer->fresh());

    $params = ['ownerRecord' => $bill, 'pageClass' => EditBill::class];
    expect(DocumentsRelationManager::canViewForRecord($bill, EditBill::class))->toBeTrue()
        ->and(DocumentsRelationManager::canViewForRecord($other, EditBill::class))->toBeFalse();
    Filament::setTenant($foreign, isQuiet: true);
    expect(DocumentsRelationManager::canViewForRecord($bill, EditBill::class))->toBeFalse();
    Filament::setTenant(null, isQuiet: true);

    $original = $bill->fresh()->getRawOriginal();
    Livewire::test(DocumentsRelationManager::class, $params)
        ->callAction(TestAction::make('attach')->table(), data: [
            'file' => UploadedFile::fake()->createWithContent('synthetic-supplier-paper.txt', 'Fictional evidence bytes'),
        ])->assertHasNoActionErrors();

    $stored = $bill->documents()->sole();
    $version = $stored->versions()->sole();
    expect($stored->team_id)->toBe($team->getKey())
        ->and($version->uploaded_by)->toBe($writer->getKey())
        ->and($disk->get($version->path))->toBe('Fictional evidence bytes')
        ->and($bill->fresh()->getRawOriginal())->toBe($original);

    $reader = User::factory()->create(['current_team_id' => $team->getKey()]);
    $team->users()->attach($reader, ['role' => 'viewer']);
    $this->actingAs($reader->fresh());
    Livewire::test(DocumentsRelationManager::class, $params)
        ->assertCanSeeTableRecords([$stored])
        ->assertActionDisabled(TestAction::make('attach')->table())
        ->assertActionDisabled(TestAction::make('uploadVersion')->table($stored))
        ->callAction(TestAction::make('download')->table($stored))
        ->assertFileDownloaded('synthetic-supplier-paper.txt');

    $disk->delete($version->path);
    Livewire::test(DocumentsRelationManager::class, $params)
        ->mountAction(TestAction::make('download')->table($stored))
        ->assertStatus(404);
    expect($stored->versions()->count())->toBe(1);
});
