<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Account;
use App\Models\ApprovalRule;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\Team;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TeamManagementService;
use App\Services\TenantProvisioningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Spatie\Permission\Models\Role;

final readonly class SupplierPayablesDemo
{
    public const BILL_DATE = '2026-12-01';

    public const PAYMENT_DATE = '2026-12-02';

    public const REFERENCE = 'DEMO-PKR-30000';

    private function __construct(
        public Team $workspace,
        public User $preparer,
        public User $reviewer,
        public User $outsider,
        public Vendor $supplier,
        public Account $expense,
    ) {}

    public static function seed(?string $password = null, string $openingDate = self::BILL_DATE): self
    {
        if (! app()->environment('testing') || User::query()->exists()) {
            throw new LogicException('The supplier-payables demo requires an empty migrated testing database.');
        }

        return DB::transaction(function () use ($password, $openingDate): self {
            $attributes = $password === null ? [] : ['password' => Hash::make($password)];
            $preparer = User::factory()->create($attributes + ['name' => 'Workspace A Preparer', 'email' => 'ap-preparer@example.test']);
            $outsider = User::factory()->create($attributes + ['name' => 'Workspace B Owner', 'email' => 'ap-foreign@example.test']);
            $teams = app(TeamManagementService::class);
            $workspace = $teams->createPersonalTeamForUser($preparer);
            $other = $teams->createPersonalTeamForUser($outsider);
            $currency = Currency::query()->create(['name' => 'Pakistani Rupee', 'code' => 'PKR', 'symbol' => 'Rs', 'is_default' => true]);

            foreach ([[$workspace, 'A'], [$other, 'B']] as [$team, $label]) {
                $team->forceFill([
                    'name' => 'Payables Demo Workspace '.$label,
                    'accounting_setup' => ['country' => 'PK', 'currency' => 'PKR', 'fiscal_year_start' => '01-01',
                        'timezone' => 'Asia/Karachi', 'integrations' => []],
                    'accounting_setup_completed_at' => now(),
                ])->save();
                app(TenantProvisioningService::class)->provisionChartOfAccounts($team);
                Account::query()->where('team_id', $team->getKey())->each(
                    fn (Account $account) => $account->update(['currency_id' => $currency->getKey()])
                );
            }

            $reviewer = User::factory()->create($attributes + ['name' => 'Workspace A Reviewer', 'email' => 'ap-reviewer@example.test',
                'current_team_id' => $workspace->getKey()]);
            $workspace->users()->attach($reviewer, ['role' => 'accountant']);
            $previousTeam = getPermissionsTeamId();
            setPermissionsTeamId($workspace->getKey());
            try {
                Role::findOrCreate('manager', 'web');
                // Both hold the step role so the preparer's exclusion proves independence.
                $preparer->assignRole('manager');
                $reviewer->assignRole('manager');
            } finally {
                setPermissionsTeamId($previousTeam);
            }

            ApprovalRule::query()->create(['team_id' => $workspace->getKey(), 'approvable_type' => 'BillPayment',
                'min_amount' => '0.00', 'steps' => ['manager'], 'is_active' => true]);

            $supplier = Vendor::factory()->create(['team_id' => $workspace->getKey(), 'name' => 'Demo Office Services']);
            Vendor::factory()->create(['team_id' => $other->getKey(), 'name' => 'Workspace B Supplier']);

            // Capitalize the synthetic workspace with an ordinary balanced journal.
            $accounts = Account::query()->where('team_id', $workspace->getKey())->whereIn('account_number', [1000, 3000, 5100])
                ->get()->keyBy('account_number');
            $opening = JournalEntry::factory()->create(['team_id' => $workspace->getKey(), 'user_id' => $preparer->getKey(),
                'entry_date' => $openingDate, 'entry_type' => 'general', 'cash_flow_activity' => 'financing',
                'reference_number' => 'DEMO-PKR-CAPITAL', 'memo' => 'Synthetic opening capital']);
            $opening->lines()->createMany([
                ['account_id' => $accounts[1000]->getKey(), 'debit_amount' => '100000.00', 'credit_amount' => '0.00'],
                ['account_id' => $accounts[3000]->getKey(), 'debit_amount' => '0.00', 'credit_amount' => '100000.00'],
            ]);
            $opening->post();

            return new self($workspace, $preparer->fresh(), $reviewer, $outsider->fresh(), $supplier, $accounts[5100]);
        });
    }
}
