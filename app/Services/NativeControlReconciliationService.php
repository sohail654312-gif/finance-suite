<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\CreditMemoApplication;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\VendorCreditApplication;
use App\Support\PersistedTeamAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class NativeControlReconciliationService
{
    /** @return array<string, mixed> */
    public function snapshot(string $asOf): array
    {
        Validator::make(['as_of' => $asOf], ['as_of' => ['required', 'date_format:Y-m-d']])->validate();
        $teamId = PersistedTeamAccess::selectedTeamId();
        abort_if($teamId === null, 403);

        return app(FinancialReportSnapshot::class)->read([$teamId], function () use ($teamId, $asOf): array {
            $accounts = Account::query()->where('team_id', $teamId)->where('is_active', true)
                ->whereIn('account_number', [1000, 1100, 2000])->get()->keyBy('account_number');
            $configured = $accounts->count() === 3 && $accounts->get(1000)?->normal_balance === 'debit'
                && $accounts->get(1100)?->normal_balance === 'debit' && $accounts->get(2000)?->normal_balance === 'credit';
            $receivable = $this->ledgerBalance($teamId, $asOf, 1100, debit: true);
            $payable = $this->ledgerBalance($teamId, $asOf, 2000, debit: false);
            $invoices = Invoice::query()->where('team_id', $teamId)->whereDate('invoice_date', '<=', $asOf)
                ->whereHas('journalEntry', fn ($q) => $q->where('team_id', $teamId)->where('is_posted', true)->whereDate('entry_date', '<=', $asOf))->get();
            $receipts = Payment::query()->where('team_id', $teamId)->whereDate('payment_date', '<=', $asOf)
                ->whereIn('invoice_id', $invoices->modelKeys())
                ->whereHas('journalEntry', fn ($q) => $q->where('team_id', $teamId)->where('is_posted', true)->whereDate('entry_date', '<=', $asOf))->get();
            $bills = Bill::query()->where('team_id', $teamId)->whereDate('bill_date', '<=', $asOf)
                ->whereHas('journalEntry', fn ($q) => $q->where('team_id', $teamId)->where('is_posted', true)->whereDate('entry_date', '<=', $asOf))->get();
            $payments = BillPayment::query()->whereIn('bill_id', $bills->modelKeys())->whereDate('payment_date', '<=', $asOf)
                ->whereHas('journalEntry', fn ($q) => $q->where('team_id', $teamId)->where('is_posted', true)->whereDate('entry_date', '<=', $asOf))->get();
            $ar = bcsub($this->sum($invoices, 'total_amount'), $this->sum($receipts, 'payment_amount'), 2);
            $ap = bcsub($this->sum($bills, 'total_amount'), $this->sum($payments, 'amount'), 2);
            $arVariance = bcsub($receivable, $ar, 2);
            $apVariance = bcsub($payable, $ap, 2);
            $customerCredits = CreditMemoApplication::query()->whereIn('invoice_id', $invoices->modelKeys())->whereDate('application_date', '<=', $asOf)->count();
            $vendorCredits = VendorCreditApplication::query()->whereIn('bill_id', $bills->modelKeys())->whereDate('application_date', '<=', $asOf)->count();

            return [
                'as_of' => $asOf, 'team_id' => $teamId, 'controls_configured' => $configured,
                'receivables' => ['ledger_balance' => $receivable, 'posted_source_balance' => $ar, 'variance' => $arVariance,
                    'unsupported_credit_applications' => $customerCredits],
                'payables' => ['ledger_balance' => $payable, 'posted_source_balance' => $ap, 'variance' => $apVariance,
                    'unsupported_credit_applications' => $vendorCredits],
                'cash_ledger_balance' => $this->ledgerBalance($teamId, $asOf, 1000, debit: true),
                'pending_postings' => [
                    'invoices' => Invoice::query()->where('team_id', $teamId)->whereDate('invoice_date', '<=', $asOf)->whereNull('journal_entry_id')->count(),
                    'receipts' => Payment::query()->where('team_id', $teamId)->whereDate('payment_date', '<=', $asOf)->whereNull('journal_entry_id')->count(),
                    'bills' => Bill::query()->where('team_id', $teamId)->whereDate('bill_date', '<=', $asOf)->whereIn('status', ['open', 'overdue', 'paid'])->whereNull('journal_entry_id')->count(),
                    'bill_payments' => BillPayment::query()->whereHas('bill', fn ($q) => $q->where('team_id', $teamId))
                        ->whereDate('payment_date', '<=', $asOf)->whereNull('journal_entry_id')->count(),
                ],
                'balances_agree' => $configured && bccomp($arVariance, '0.00', 2) === 0 && bccomp($apVariance, '0.00', 2) === 0
                    && $customerCredits === 0 && $vendorCredits === 0,
            ];
        });
    }

    private function ledgerBalance(int $teamId, string $asOf, int $number, bool $debit): string
    {
        $balance = '0.00';
        foreach (Account::query()->where('team_id', $teamId)->where('account_number', $number)->get() as $account) {
            $balance = bcadd($balance, $account->opening_balance ?? '0.00', 2);
        }
        $lines = DB::table('journal_entry_lines as lines')->join('journal_entries as journals', 'journals.id', '=', 'lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'lines.account_id')
            ->where('journals.team_id', $teamId)->where('accounts.team_id', $teamId)->where('accounts.account_number', $number)
            ->where('journals.is_posted', true)->whereDate('journals.entry_date', '<=', $asOf)
            ->select('lines.debit_amount', 'lines.credit_amount')->cursor();
        foreach ($lines as $line) {
            $change = bcsub(ApprovalCandidateSnapshot::decimal($line->debit_amount), ApprovalCandidateSnapshot::decimal($line->credit_amount), 2);
            $balance = $debit ? bcadd($balance, $change, 2) : bcsub($balance, $change, 2);
        }

        return $balance;
    }

    /** @param iterable<Model> $records */
    private function sum(iterable $records, string $field): string
    {
        $total = '0.00';
        foreach ($records as $record) {
            $total = bcadd($total, ApprovalCandidateSnapshot::decimal($record->getRawOriginal($field)), 2);
        }

        return $total;
    }
}
