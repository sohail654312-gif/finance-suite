<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\IsTenantModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * @property-read HmrcSubmission|null $hmrcSubmission
 * @property-read Company|null $company
 * @property array<int, array<string, mixed>>|null $employee_data
 */
class HmrcPayeSubmission extends Model
{
    use HasFactory;
    use IsTenantModel;

    #[\Override]
    protected $fillable = [
        'company_id',
        'hmrc_submission_id',
        'tax_year',
        'tax_month',
        'payment_date',
        'fps_type',
        'employee_count',
        'total_gross_pay',
        'total_paye_tax',
        'total_employee_ni',
        'total_employer_ni',
        'total_student_loan',
        'employee_data',
        'late_reason_provided',
        'late_reason',
    ];

    #[\Override]
    protected $casts = [
        'payment_date' => 'date',
        'total_gross_pay' => 'decimal:2',
        'total_paye_tax' => 'decimal:2',
        'total_employee_ni' => 'decimal:2',
        'total_employer_ni' => 'decimal:2',
        'total_student_loan' => 'decimal:2',
        'employee_data' => 'array',
        'late_reason_provided' => 'boolean',
    ];

    /**
     * Get the company that owns the PAYE submission.
     */
    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        // Company's primary key is `company_id`; pass keys explicitly so Laravel
        // doesn't derive the wrong foreign key (`company_company_id`) and return null.
        return $this->belongsTo(Company::class, 'company_id', 'company_id');
    }

    /**
     * Get the HMRC submission for this PAYE submission.
     */
    /**
     * @return BelongsTo<HmrcSubmission, $this>
     */
    public function hmrcSubmission(): BelongsTo
    {
        return $this->belongsTo(HmrcSubmission::class);
    }

    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $this->assertEditableSnapshot();
            $creating = ! $this->exists;
            $saved = parent::save($options);
            if ($saved && $creating) {
                $this->refresh();
            }

            return $saved;
        });
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return $this->getConnection()->transaction(function () use ($options, $uniqueBy): bool {
            $this->assertEditableSnapshot();
            $saved = parent::saveOrIgnore($options, $uniqueBy);
            if ($saved) {
                $this->refresh();
            }

            return $saved;
        });
    }

    #[\Override]
    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(function (): ?bool {
            $this->assertEditableSnapshot(deleting: true);

            return parent::delete();
        });
    }

    private function assertEditableSnapshot(bool $deleting = false): void
    {
        $persistedKey = $this->getRawOriginal($this->getKeyName(), $this->getKey());
        $persisted = $this->exists ? $this->newQuery()->whereKey($persistedKey)->lockForUpdate()->firstOrFail() : null;
        $dirty = $this->getDirty();
        if ($persisted !== null && ($deleting || $dirty !== [])
            && (string) $persisted->company_id !== (string) $this->getRawOriginal('company_id')) {
            throw new \DomainException('PAYE snapshot ownership changed; reload before making changes.');
        }

        if ($persisted !== null && ($deleting || $dirty !== [])
            && (string) $persisted->hmrc_submission_id !== (string) $this->getRawOriginal('hmrc_submission_id')) {
            throw new \DomainException('PAYE snapshot linkage changed; reload before making changes.');
        }

        $parentId = array_key_exists('hmrc_submission_id', $dirty) || $persisted === null
            ? $this->hmrc_submission_id : $persisted->hmrc_submission_id;
        $companyId = array_key_exists('company_id', $dirty) || $persisted === null
            ? $this->company_id : $persisted->company_id;
        $parentIds = array_filter([$persisted?->hmrc_submission_id, $parentId], static fn (mixed $id): bool => $id !== null);
        $parents = (new HmrcSubmission())->setConnection($this->getConnectionName())->newQuery()
            ->whereKey($parentIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $originalParent = $persisted?->hmrc_submission_id === null ? null : $parents->get($persisted->hmrc_submission_id);

        // Validate stored linkage before allowing an unlink or reparent request.
        if ($persisted?->hmrc_submission_id !== null && ($originalParent === null
            || (string) $originalParent->company_id !== (string) $persisted->company_id
            || (! $originalParent->isEditable() && ($deleting || $this->isDirty())))) {
            throw new \DomainException('PAYE submission history cannot be changed or deleted.');
        }

        if ($deleting || $parentId === null) {
            return;
        }

        $parent = $parents->get($parentId);
        if ($parent === null || (string) $parent->company_id !== (string) $companyId) {
            throw new \DomainException('PAYE submissions require an HMRC submission for the same company.');
        }

        if (! $parent->isEditable() && ($persisted === null || ($this->isDirty()
            && ($persisted->hmrc_submission_id !== null || $parent->status !== 'submitted'
                || array_diff(array_keys($this->getDirty()), ['hmrc_submission_id']) !== [])))) {
            // Provider services link an existing, unchanged draft after a response.
            throw new \DomainException('PAYE submission history cannot be created or changed while linking a filing.');
        }

        if ($persisted !== null && $persisted->hmrc_submission_id === null && ! $parent->isEditable()) {
            // Compare with the original payload, using Eloquent's cast-aware equivalence.
            $snapshot = clone $persisted;
            $snapshot->setRawAttributes(array_replace(array_fill_keys($this->getFillable(), null), $this->getRawOriginal()));
            if ($snapshot->isDirty(array_diff($this->getFillable(), ['hmrc_submission_id']))) {
                throw new \DomainException('PAYE financial snapshot changed; reload before linking a filing.');
            }
        }
    }

    /**
     * Calculate PAYE submission from payroll data.
     */
    public function calculateFromPayroll(): void
    {
        $submission = $this->hmrcSubmission()->first();
        if ($submission !== null && ((string) $submission->company_id !== (string) $this->company_id || ! $submission->isEditable())) {
            throw new \DomainException('PAYE calculations require an editable submission for the same company.');
        }
        if (! Schema::hasColumns('payrolls', ['company_id', 'gross_pay', 'income_tax', 'employee_ni_contribution', 'employer_ni_contribution', 'student_loan_deduction'])) {
            throw new \DomainException('PAYE calculation requires persisted company ownership and statutory payroll components.');
        }
        $payrollRecords = Payroll::where('company_id', $this->company_id)
            ->whereYear('pay_period_end', '=', $this->getTaxYearEnd())
            ->whereMonth('pay_period_end', '=', $this->tax_month)
            ->get();

        $employeeData = [];
        $totalGross = 0;
        $totalPaye = 0;
        $totalEmployeeNi = 0;
        $totalEmployerNi = 0;
        $totalStudentLoan = 0;

        foreach ($payrollRecords as $payroll) {
            $employee = $payroll->employee;

            $employeeData[] = [
                'employee_id' => $employee->id,
                'name' => $employee->name,
                'nino' => $employee->national_insurance_number,
                'gross_pay' => $payroll->gross_pay,
                'paye_tax' => $payroll->income_tax,
                'employee_ni' => $payroll->employee_ni_contribution,
                'employer_ni' => $payroll->employer_ni_contribution,
                'student_loan' => $payroll->student_loan_deduction ?? 0,
            ];

            $totalGross += $payroll->gross_pay;
            $totalPaye += $payroll->income_tax;
            $totalEmployeeNi += $payroll->employee_ni_contribution;
            $totalEmployerNi += $payroll->employer_ni_contribution;
            $totalStudentLoan += $payroll->student_loan_deduction ?? 0;
        }

        $this->employee_count = count($employeeData);
        $this->employee_data = $employeeData;
        $this->total_gross_pay = $totalGross;
        $this->total_paye_tax = $totalPaye;
        $this->total_employee_ni = $totalEmployeeNi;
        $this->total_employer_ni = $totalEmployerNi;
        $this->total_student_loan = $totalStudentLoan;

        $this->save();
    }

    /**
     * Get tax year end year from tax_year string.
     */
    private function getTaxYearEnd(): int
    {
        // Tax year format: "2023-24" -> returns 2024
        // Parse both parts to handle century changes
        [$startYear, $endYearSuffix] = explode('-', $this->tax_year);

        $startYearInt = (int) $startYear;
        $endYearSuffixInt = (int) $endYearSuffix;

        // Determine the century based on the start year
        $century = (int) floor($startYearInt / 100) * 100;

        // End year is start year + 1, unless crossing century
        $endYear = $century + $endYearSuffixInt;

        // If end year suffix is less than start year suffix, we've crossed a century
        if ($endYearSuffixInt < ($startYearInt % 100)) {
            $endYear += 100;
        }

        return $endYear;
    }

    /**
     * Get the submission status.
     */
    public function getStatusAttribute(): string
    {
        if ($this->hmrcSubmission) {
            return $this->hmrcSubmission->status;
        }

        return 'draft';
    }

    /**
     * Check if submission can be edited.
     */
    public function isEditable(): bool
    {
        return ! $this->hmrcSubmission || $this->hmrcSubmission->isEditable();
    }

    /**
     * Check if submission is late.
     */
    public function isLate(): bool
    {
        // RTI submissions should be submitted on or before payment date
        // Check if actual submission to HMRC was late
        if ($this->hmrcSubmission && $this->hmrcSubmission->submitted_at) {
            return $this->hmrcSubmission->submitted_at->toDateString() > $this->payment_date->toDateString();
        }

        // If not yet submitted, check if payment date has passed
        return now()->toDateString() > $this->payment_date->toDateString();
    }
}
