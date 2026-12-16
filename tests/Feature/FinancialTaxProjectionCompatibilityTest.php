<?php

declare(strict_types=1);

use App\Filament\App\Resources\HmrcVatReturns\Pages\CreateHmrcVatReturn;
use App\Filament\App\Resources\HmrcVatReturns\Pages\EditHmrcVatReturn;
use App\Filament\App\Resources\HmrcVatReturns\Pages\ListHmrcVatReturns;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\HmrcCorporationTaxSubmission;
use App\Models\HmrcPayeSubmission;
use App\Models\HmrcVatReturn;
use App\Models\Invoice;
use App\Models\Payroll;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

// These fixture projections exercise the existing optional source contract in a
// disposable test transaction. They are not migrations, available on the stock
// schema, or a validation of filing rules. Never invoke a provider.
function addSyntheticCompanyFinancialProjection(): void
{
    Schema::table('invoices', static function (Blueprint $table): void {
        $table->unsignedBigInteger('company_id')->nullable();
        $table->decimal('tax_amount', 14, 2)->nullable();
        $table->decimal('subtotal_amount', 14, 2)->nullable();
    });
    Schema::table('expenses', static function (Blueprint $table): void {
        $table->unsignedBigInteger('company_id')->nullable();
        $table->date('expense_date')->nullable();
        $table->decimal('tax_amount', 14, 2)->nullable();
    });
}

function syntheticProjectedInvoice(Company $company, string $date, string $gross, string $net, string $tax): void
{
    $invoice = Invoice::factory()->create(['invoice_date' => $date, 'total_amount' => $gross]);
    DB::table('invoices')->where('id', $invoice->getKey())->update([
        'company_id' => $company->getKey(), 'subtotal_amount' => $net, 'tax_amount' => $tax,
    ]);
}

function syntheticProjectedExpense(Company $company, User $owner, string $date, string $gross, string $tax): void
{
    $expense = Expense::create(['date' => $date, 'amount' => $gross, 'description' => 'Synthetic source', 'user_id' => $owner->getKey()]);
    DB::table('expenses')->where('id', $expense->getKey())->update([
        'company_id' => $company->getKey(), 'expense_date' => $date, 'tax_amount' => $tax,
    ]);
}

it('keeps VAT draft math local and restricts a supplied compatible projection to the company and period', function (): void {
    Http::preventStrayRequests();
    addSyntheticCompanyFinancialProjection();
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $owner = User::factory()->create();

    syntheticProjectedInvoice($company, '2026-08-10', '121.53', '100.00', '21.53');
    syntheticProjectedInvoice($other, '2026-08-10', '200.00', '190.11', '9.89');
    syntheticProjectedInvoice($company, '2026-10-01', '1000.00', '900.00', '100.00');
    syntheticProjectedExpense($company, $owner, '2026-09-12', '30.60', '4.10');
    syntheticProjectedExpense($other, $owner, '2026-09-12', '1000.00', '200.00');
    syntheticProjectedExpense($company, $owner, '2026-06-30', '800.00', '200.00');

    $draft = HmrcVatReturn::create([
        'company_id' => $company->getKey(), 'period_key' => 'synthetic-3',
        'period_from' => '2026-07-01', 'period_to' => '2026-09-30', 'due_date' => '2026-11-07',
        'vat_due_acquisitions' => '1.00',
    ])->refresh();
    $draft->calculateFromTransactions();

    expect($draft->vat_due_sales)->toBe('21.53')
        ->and($draft->vat_reclaimed)->toBe('4.10')
        ->and($draft->total_value_sales)->toBe('100.00')
        ->and($draft->total_value_purchases)->toBe('26.50')
        ->and($draft->total_vat_due)->toBe('22.53')
        ->and($draft->net_vat_due)->toBe('18.43')
        ->and($draft->status)->toBe('draft')
        ->and($draft->hmrc_submission_id)->toBeNull();
    Http::assertNothingSent();
});

it('keeps corporation tax handling draft-only and uses explicitly synthetic rules against compatible source rows', function (string $revenue, string $profit, string $charged, string $relief, string $payable): void {
    Http::preventStrayRequests();
    addSyntheticCompanyFinancialProjection();
    config(['hmrc.corporation_tax.rates' => [
        'small_profits_threshold' => 100,
        'marginal_relief_threshold' => 250,
        'small_profits_rate' => 0.10,
        'main_rate' => 0.20,
        'marginal_relief_fraction' => 0.05,
    ]]);
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $owner = User::factory()->create();
    syntheticProjectedInvoice($company, '2026-02-15', $revenue, $revenue, '0.00');
    syntheticProjectedInvoice($other, '2026-02-15', '5000.00', '5000.00', '0.00');
    syntheticProjectedExpense($company, $owner, '2026-03-02', '20.00', '0.00');
    syntheticProjectedExpense($company, $owner, '2026-04-01', '5000.00', '0.00');

    $draft = HmrcCorporationTaxSubmission::create([
        'company_id' => $company->getKey(), 'accounting_period_start' => '2025-04-01',
        'accounting_period_end' => '2026-03-31', 'filing_due_date' => '2027-03-31', 'payment_due_date' => '2027-01-01',
    ]);
    $draft->calculateFromFinancials();
    $draft->refresh();

    expect($draft->turnover)->toBe($revenue)
        ->and($draft->taxable_profits)->toBe($profit)
        ->and($draft->corporation_tax_charged)->toBe($charged)
        ->and($draft->marginal_relief)->toBe($relief)
        ->and($draft->total_tax_payable)->toBe($payable)
        ->and($draft->status)->toBe('draft')
        ->and($draft->hmrc_submission_id)->toBeNull();
    Http::assertNothingSent();
})->with([
    ['100.00', '80.00', '8.00', '0.00', '8.00'],
    ['170.00', '150.00', '30.00', '5.00', '25.00'],
    ['300.00', '280.00', '56.00', '0.00', '56.00'],
    ['10.00', '-10.00', '-1.00', '0.00', '0.00'],
]);

it('aggregates only matching synthetic company payroll projection components and defaults a missing loan deduction to zero', function (string $taxYear, string $period): void {
    Http::preventStrayRequests();
    Schema::table('payrolls', static function (Blueprint $table): void {
        $table->unsignedBigInteger('company_id')->nullable();
        foreach (['gross_pay', 'income_tax', 'employee_ni_contribution', 'employer_ni_contribution', 'student_loan_deduction'] as $column) {
            $table->decimal($column, 14, 2)->nullable();
        }
    });
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = Employee::create([
        'name' => 'Synthetic Payroll Person', 'email' => 'synthetic-projection@example.test',
        'position' => 'Synthetic staff', 'hire_date' => '1990-01-01', 'tax_id' => 'SYNTHETIC-PROJECTION',
    ]);
    $record = static function (Company $owner, string $date, string $gross, ?string $loan) use ($employee): void {
        $row = Payroll::create([
            'employee_id' => $employee->getKey(), 'base_salary' => $gross, 'net_salary' => $gross,
            'pay_period_start' => $date, 'pay_period_end' => $date, 'payment_date' => $date,
        ]);
        DB::table('payrolls')->where('id', $row->getKey())->update([
            'company_id' => $owner->getKey(), 'gross_pay' => $gross, 'income_tax' => '10.12',
            'employee_ni_contribution' => '4.35', 'employer_ni_contribution' => '6.78',
            'student_loan_deduction' => $loan,
        ]);
    };
    $record($company, $period.'-01-07', '100.05', null);
    $record($company, $period.'-01-20', '200.11', '8.25');
    $record($other, $period.'-01-15', '700.00', '100.00');
    $record($company, $period.'-02-01', '800.00', '2.00');

    $draft = HmrcPayeSubmission::create([
        'company_id' => $company->getKey(), 'tax_year' => $taxYear, 'tax_month' => 1,
        'payment_date' => $period.'-01-25',
    ]);
    $draft->calculateFromPayroll();
    $draft->refresh();

    expect($draft->employee_count)->toEqual(2)
        ->and($draft->total_gross_pay)->toBe('300.16')
        ->and($draft->total_paye_tax)->toBe('20.24')
        ->and($draft->total_employee_ni)->toBe('8.70')
        ->and($draft->total_employer_ni)->toBe('13.56')
        ->and($draft->total_student_loan)->toBe('8.25')
        ->and($draft->employee_data)->toHaveCount(2)
        ->and($draft->status)->toBe('draft')
        ->and($draft->hmrc_submission_id)->toBeNull();
    $loans = array_map('floatval', array_column($draft->employee_data, 'student_loan'));
    sort($loans);
    expect($loans)->toBe([0.0, 8.25]);
    Http::assertNothingSent();
})->with([['2026-27', '2027'], ['1999-00', '2000']]);

it('records a local VAT draft using the preconfigured company and updates it by the ordinary review action without submitting', function (): void {
    Http::preventStrayRequests();
    addSyntheticCompanyFinancialProjection();
    Schema::table('teams', static fn (Blueprint $table) => $table->unsignedBigInteger('company_id')->nullable());
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    DB::table('teams')->where('id', $team->getKey())->update(['company_id' => $company->getKey()]);
    syntheticProjectedInvoice($company, '2026-08-01', '22.50', '20.00', '2.50');
    syntheticProjectedInvoice($other, '2026-08-01', '400.00', '330.00', '70.00');

    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    Livewire::test(CreateHmrcVatReturn::class)->fillForm([
        'period_key' => 'synthetic-local-vat', 'period_from' => '2026-07-01', 'period_to' => '2026-09-30',
        'due_date' => '2026-11-07', 'vat_due_sales' => '1.00',
    ])->call('create')->assertHasNoFormErrors();
    $draft = HmrcVatReturn::query()->sole()->refresh();
    expect((int) $draft->company_id)->toBe((int) $company->getKey())
        ->and($draft->vat_due_sales)->toBe('1.00')
        ->and($draft->status)->toBe('draft');
    Livewire::test(EditHmrcVatReturn::class, ['record' => $draft->getRouteKey()])
        ->assertSuccessful()->assertFormSet(['period_key' => 'synthetic-local-vat'])->assertActionExists('delete');

    Livewire::test(ListHmrcVatReturns::class)
        ->callAction(TestAction::make('calculate')->table($draft))->assertNotified('VAT return calculated')
        ->assertActionDoesNotExist(TestAction::make('submit')->table($draft));

    expect($draft->fresh()->vat_due_sales)->toBe('2.50')
        ->and($draft->fresh()->status)->toBe('draft')
        ->and($draft->fresh()->hmrc_submission_id)->toBeNull();
    Http::assertNothingSent();
});
