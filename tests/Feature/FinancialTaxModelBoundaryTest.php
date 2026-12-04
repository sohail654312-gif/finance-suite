<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\HmrcCorporationTaxSubmission;
use App\Models\HmrcPayeSubmission;
use App\Models\HmrcSubmission;
use Illuminate\Support\Facades\Http;

function financialTaxBoundaryParent(Company $company, string $kind, string $status = 'draft'): HmrcSubmission
{
    return HmrcSubmission::create([
        'company_id' => $company->company_id,
        'submission_type' => $kind === 'paye' ? 'paye_rti' : 'corporation_tax',
        'tax_period_from' => '2026-04-06',
        'tax_period_to' => '2026-05-05',
        'status' => $status,
    ]);
}

function financialTaxBoundaryDraft(string $kind, Company $company, ?HmrcSubmission $parent = null, bool $persist = true): HmrcPayeSubmission|HmrcCorporationTaxSubmission
{
    $ownership = ['company_id' => $company->company_id, 'hmrc_submission_id' => $parent?->id];

    if ($kind === 'paye') {
        $draft = new HmrcPayeSubmission($ownership + [
            'tax_year' => '2026-27', 'tax_month' => 1, 'payment_date' => '2026-05-05',
            'employee_count' => 1, 'total_gross_pay' => '1234.56', 'total_paye_tax' => '123.45',
            'total_employee_ni' => '34.56', 'total_employer_ni' => '45.67', 'total_student_loan' => '12.34',
            'employee_data' => [['employee_id' => 'synthetic-employee', 'gross_pay' => '1234.56']],
        ]);
    } else {
        $draft = new HmrcCorporationTaxSubmission($ownership + [
        'accounting_period_start' => '2025-04-01', 'accounting_period_end' => '2026-03-31',
        'filing_due_date' => '2027-03-31', 'payment_due_date' => '2027-01-01',
        'turnover' => '1234.56', 'total_profits' => '345.67', 'taxable_profits' => '234.56',
        'corporation_tax_charged' => '45.67', 'marginal_relief' => '1.23', 'total_tax_payable' => '44.44',
        'computation_data' => ['source' => 'synthetic-preserved-snapshot'],
        ]);
    }

    if ($persist) {
        $draft->save();
        $draft->refresh();
    }

    return $draft;
}

function financialTaxBoundaryAmount(string $kind): string
{
    return $kind === 'paye' ? 'total_gross_pay' : 'turnover';
}

dataset('financial tax child models', ['PAYE' => ['paye'], 'corporation tax' => ['corporation_tax']]);

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('protects locked filing snapshots using the persisted parent despite cached draft state', function (string $kind, string $status, string $operation): void {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $parent = financialTaxBoundaryParent($company, $kind);
    $draft = financialTaxBoundaryDraft($kind, $company, $parent);
    $draft->load('hmrcSubmission');
    $persistedKey = $draft->getKey();
    $snapshot = $draft->getRawOriginal();
    $parent->update(['status' => $status]);
    expect($draft->hmrcSubmission->status)->toBe('draft');

    $replacement = financialTaxBoundaryParent($company, $kind);
    if (in_array($operation, ['key delete', 'quiet key delete'], true)) {
        $replacementDraft = financialTaxBoundaryDraft($kind, $company, $replacement);
        $draft->setAttribute($draft->getKeyName(), $replacementDraft->getKey());
    }
    $mutate = function () use ($draft, $kind, $operation, $other, $replacement): void {
        match ($operation) {
            'amount' => $draft->setAttribute(financialTaxBoundaryAmount($kind), '999.99')->save(),
            'quiet amount' => $draft->setAttribute(financialTaxBoundaryAmount($kind), '999.99')->saveQuietly(),
            'unlink' => $draft->setAttribute('hmrc_submission_id', null)->save(),
            'reparent' => $draft->setAttribute('hmrc_submission_id', $replacement->id)->save(),
            'company' => $draft->setAttribute('company_id', $other->company_id)->save(),
            'delete' => $draft->delete(),
            'quiet delete' => $draft->deleteQuietly(),
            'key delete' => $draft->delete(),
            'quiet key delete' => $draft->deleteQuietly(),
        };
    };

    expect($mutate)->toThrow(DomainException::class, 'history cannot be changed or deleted')
        ->and($draft->newQuery()->findOrFail($persistedKey)->getRawOriginal())->toBe($snapshot)
        ->and($parent->fresh()->status)->toBe($status)
        ->and($replacement->fresh()->status)->toBe('draft');
    Http::assertNothingSent();
})->with('financial tax child models')->with(['pending', 'submitted', 'accepted'])
    ->with(['amount', 'quiet amount', 'unlink', 'reparent', 'company', 'delete', 'quiet delete', 'key delete', 'quiet key delete']);

it('rejects foreign company parent associations without creating or altering a tax snapshot', function (string $kind, bool $creating): void {
    $company = Company::factory()->create();
    $foreignCompany = Company::factory()->create();
    $foreignParent = financialTaxBoundaryParent($foreignCompany, $kind);
    $model = $kind === 'paye' ? HmrcPayeSubmission::class : HmrcCorporationTaxSubmission::class;
    $draft = financialTaxBoundaryDraft($kind, $company);
    $snapshot = $draft->getRawOriginal();

    $mutate = $creating
        ? fn () => financialTaxBoundaryDraft($kind, $company, $foreignParent)
        : fn () => $draft->update(['hmrc_submission_id' => $foreignParent->id]);

    expect($mutate)->toThrow(DomainException::class, 'same company')
        ->and($model::count())->toBe(1)
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($foreignParent->fresh()->company_id)->toBe($foreignCompany->company_id);
    Http::assertNothingSent();
})->with('financial tax child models')->with([false, true]);

it('rejects newly created snapshots linked directly to locked filing history', function (string $kind, string $status, string $method): void {
    $company = Company::factory()->create();
    $parent = financialTaxBoundaryParent($company, $kind, $status);
    $model = $kind === 'paye' ? HmrcPayeSubmission::class : HmrcCorporationTaxSubmission::class;

    $draft = financialTaxBoundaryDraft($kind, $company, $parent, persist: false);
    expect(fn () => $draft->{$method}())
        ->toThrow(DomainException::class, 'history cannot be created or changed')
        ->and($model::count())->toBe(0)
        ->and($parent->fresh()->status)->toBe($status)
        ->and($parent->fresh()->hmrc_reference)->toBeNull();
    Http::assertNothingSent();
})->with('financial tax child models')->with(['pending', 'submitted', 'accepted'])->with(['save', 'saveQuietly', 'saveOrIgnore']);

it('retains conflict-tolerant creation for an editable owned snapshot', function (string $kind, string $status): void {
    $company = Company::factory()->create();
    $parent = financialTaxBoundaryParent($company, $kind, $status);
    $draft = financialTaxBoundaryDraft($kind, $company, $parent, persist: false);

    expect($draft->saveOrIgnore())->toBeTrue()
        ->and($draft->fresh()->getAttribute(financialTaxBoundaryAmount($kind)))->toBe('1234.56')
        ->and($draft->fresh()->hmrc_submission_id)->toBe($parent->id);
    Http::assertNothingSent();
})->with('financial tax child models')->with(['draft', 'rejected']);

it('allows editing and deleting an owned draft or rejected snapshot', function (string $kind, string $status): void {
    $company = Company::factory()->create();
    $parent = financialTaxBoundaryParent($company, $kind, $status);
    $draft = financialTaxBoundaryDraft($kind, $company, $parent);
    $amount = financialTaxBoundaryAmount($kind);

    expect($draft->update([$amount => '100.01']))->toBeTrue()
        ->and($draft->fresh()->getAttribute($amount))->toBe('100.01')
        ->and($draft->fresh()->hmrc_submission_id)->toBe($parent->id)
        ->and($parent->fresh()->status)->toBe($status);
    expect($draft->delete())->toBeTrue()->and($draft->fresh())->toBeNull()
        ->and($parent->fresh()->status)->toBe($status);
    Http::assertNothingSent();
})->with('financial tax child models')->with(['draft', 'rejected']);

it('allows the existing unchanged draft first linkage used by provider response services', function (string $kind): void {
    $company = Company::factory()->create();
    $draft = financialTaxBoundaryDraft($kind, $company);
    $snapshot = $draft->getRawOriginal();
    $parent = financialTaxBoundaryParent($company, $kind, 'submitted');
    $parent->update(['hmrc_reference' => 'synthetic-provider-reference', 'submitted_at' => now()]);

    expect($draft->update(['hmrc_submission_id' => $parent->id]))->toBeTrue();
    $stored = $draft->fresh();
    expect($stored->hmrc_submission_id)->toBe($parent->id)
        ->and(array_diff_key($stored->getRawOriginal(), array_flip(['hmrc_submission_id', 'updated_at'])))
        ->toBe(array_diff_key($snapshot, array_flip(['hmrc_submission_id', 'updated_at'])));

    $parent->markAsAccepted();
    expect($stored->fresh()->status)->toBe('accepted')
        ->and($parent->fresh()->hmrc_reference)->toBe('synthetic-provider-reference')
        ->and(fn () => $stored->update([financialTaxBoundaryAmount($kind) => '999.99']))
        ->toThrow(DomainException::class, 'history cannot be changed or deleted');
    Http::assertNothingSent();
})->with('financial tax child models');

it('rejects snapshot changes or reparenting disguised as a first filing linkage', function (string $kind, string $operation): void {
    $company = Company::factory()->create();
    $originalParent = $operation === 'reparent' ? financialTaxBoundaryParent($company, $kind) : null;
    $draft = financialTaxBoundaryDraft($kind, $company, $originalParent);
    $snapshot = $draft->getRawOriginal();
    $parent = financialTaxBoundaryParent($company, $kind, $operation === 'pending' ? 'pending' : 'submitted');
    $changes = ['hmrc_submission_id' => $parent->id];
    if ($operation === 'amount') {
        $changes[financialTaxBoundaryAmount($kind)] = '999.99';
    }

    expect(fn () => $draft->update($changes))->toThrow(DomainException::class, 'history cannot be created or changed')
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot);
    Http::assertNothingSent();
})->with('financial tax child models')->with(['amount', 'reparent', 'pending']);

it('refuses stale foreign parent ownership for edits deletions and calculations before any financial rewrite', function (string $kind, string $operation): void {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $parent = financialTaxBoundaryParent($company, $kind);
    $draft = financialTaxBoundaryDraft($kind, $company, $parent);
    $draft->load('hmrcSubmission');
    $snapshot = $draft->getRawOriginal();
    $parent->update(['company_id' => $other->company_id]);
    expect($draft->hmrcSubmission->company_id)->toBe($company->company_id);

    $mutate = function () use ($draft, $kind, $operation): void {
        if ($operation === 'calculate') {
            $kind === 'paye' ? $draft->calculateFromPayroll() : $draft->calculateFromFinancials();

            return;
        }

        match ($operation) {
            'amount' => $draft->update([financialTaxBoundaryAmount($kind) => '999.99']),
            'unlink' => $draft->update(['hmrc_submission_id' => null]),
            'delete' => $draft->delete(),
        };
    };

    expect($mutate)->toThrow(DomainException::class)
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($parent->fresh()->company_id)->toBe($other->company_id);
    Http::assertNothingSent();
})->with('financial tax child models')->with(['amount', 'unlink', 'delete', 'calculate']);

it('uses stored child ownership when a stale draft tries to associate its old company parent', function (string $kind, string $status): void {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $draft = financialTaxBoundaryDraft($kind, $company);
    $draft->fresh()->update(['company_id' => $other->company_id]);
    $snapshot = $draft->fresh()->getRawOriginal();
    $parent = financialTaxBoundaryParent($company, $kind, $status);

    expect(fn () => $draft->update(['hmrc_submission_id' => $parent->id]))
        ->toThrow(DomainException::class, 'snapshot ownership changed')
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($draft->fresh()->company_id)->toBe($other->company_id)
        ->and($draft->fresh()->hmrc_submission_id)->toBeNull();
    Http::assertNothingSent();
})->with('financial tax child models')->with(['draft', 'submitted']);

it('rejects an old company financial snapshot even when the target parent matches current ownership', function (string $kind): void {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $draft = financialTaxBoundaryDraft($kind, $company);
    $draft->fresh()->update(['company_id' => $other->company_id]);
    $snapshot = $draft->fresh()->getRawOriginal();
    $parent = financialTaxBoundaryParent($other, $kind, 'submitted');

    expect(fn () => $draft->update(['hmrc_submission_id' => $parent->id]))
        ->toThrow(DomainException::class, 'snapshot ownership changed')
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot);
    Http::assertNothingSent();
})->with('financial tax child models');

it('prevents stale company ownership from editing or deleting another company current row', function (string $kind, string $operation): void {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $draft = financialTaxBoundaryDraft($kind, $company);
    $draft->fresh()->update(['company_id' => $other->company_id]);
    $snapshot = $draft->fresh()->getRawOriginal();
    $mutate = $operation === 'delete'
        ? fn () => $draft->delete()
        : fn () => $draft->update([financialTaxBoundaryAmount($kind) => '999.99']);

    expect($mutate)->toThrow(DomainException::class, 'snapshot ownership changed')
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot);
    Http::assertNothingSent();
})->with('financial tax child models')->with(['amount', 'delete']);

it('rejects first filing linkage after another writer changes stored financial evidence', function (string $kind, string $changed, string $method): void {
    $company = Company::factory()->create();
    $draft = financialTaxBoundaryDraft($kind, $company);
    $changes = match ($changed) {
        'amount' => [financialTaxBoundaryAmount($kind) => '4567.89'],
        'payload' => [$kind === 'paye' ? 'employee_data' : 'computation_data' => ['source' => 'synthetic-new-evidence']],
        'date' => [$kind === 'paye' ? 'payment_date' : 'accounting_period_end' => '2026-06-05'],
    };
    $draft->fresh()->update($changes);
    $snapshot = $draft->fresh()->getRawOriginal();
    $parent = financialTaxBoundaryParent($company, $kind, 'submitted');
    $draft->hmrc_submission_id = $parent->id;

    expect(fn () => $draft->{$method}())->toThrow(DomainException::class, 'financial snapshot changed')
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($draft->fresh()->hmrc_submission_id)->toBeNull()
        ->and($parent->fresh()->accepted_at)->toBeNull();
    Http::assertNothingSent();
})->with('financial tax child models')->with(['amount', 'payload', 'date'])->with(['save', 'saveQuietly']);

it('captures database defaults as part of the financial snapshot before a first filing linkage', function (string $kind, string $method): void {
    $company = Company::factory()->create();
    $draft = financialTaxBoundaryDraft($kind, $company, persist: false);
    $amount = $kind === 'paye' ? 'total_employee_ni' : 'corporation_tax_charged';
    unset($draft->{$amount});
    expect($draft->{$method}())->toBeTrue()->and($draft->getAttribute($amount))->toBe('0.00');

    $draft->fresh()->update([$amount => '100.01']);
    $snapshot = $draft->fresh()->getRawOriginal();
    $parent = financialTaxBoundaryParent($company, $kind, 'submitted');

    expect(fn () => $draft->update(['hmrc_submission_id' => $parent->id]))
        ->toThrow(DomainException::class, 'financial snapshot changed')
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot)
        ->and($draft->fresh()->getAttribute($amount))->toBe('100.01');
    Http::assertNothingSent();
})->with('financial tax child models')->with(['save', 'saveOrIgnore']);

it('rejects stale original parent linkage after a different writer attaches replaces or clears it', function (string $kind, string $transition, string $operation): void {
    $company = Company::factory()->create();
    $originalParent = $transition === 'attach' ? null : financialTaxBoundaryParent($company, $kind);
    $draft = financialTaxBoundaryDraft($kind, $company, $originalParent);
    $draft->load('hmrcSubmission');
    $replacement = financialTaxBoundaryParent($company, $kind);

    if ($transition === 'clear') {
        $originalParent->update(['status' => 'accepted']);
        // Simulate an already divergent legacy row, without changing the loaded instance.
        $draft->newQuery()->whereKey($draft->id)->update(['hmrc_submission_id' => null]);
    } else {
        $draft->fresh()->update(['hmrc_submission_id' => $replacement->id]);
        if ($transition === 'attach') {
            $replacement->update(['status' => 'accepted']);
        }
    }
    $snapshot = $draft->fresh()->getRawOriginal();
    $mutate = $operation === 'delete'
        ? fn () => $draft->delete()
        : fn () => $draft->update([financialTaxBoundaryAmount($kind) => '999.99']);

    expect($mutate)->toThrow(DomainException::class, 'snapshot linkage changed')
        ->and($draft->fresh()->getRawOriginal())->toBe($snapshot);
    Http::assertNothingSent();
})->with('financial tax child models')->with(['attach', 'replace', 'clear'])->with(['amount', 'delete']);
