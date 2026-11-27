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
 */
class HmrcCorporationTaxSubmission extends Model
{
    use HasFactory;
    use IsTenantModel;

    #[\Override]
    protected $fillable = [
        'company_id',
        'hmrc_submission_id',
        'accounting_period_start',
        'accounting_period_end',
        'turnover',
        'total_profits',
        'taxable_profits',
        'corporation_tax_charged',
        'marginal_relief',
        'total_tax_payable',
        'computation_data',
        'filing_due_date',
        'payment_due_date',
        'is_amended',
    ];

    #[\Override]
    protected $casts = [
        'accounting_period_start' => 'date',
        'accounting_period_end' => 'date',
        'turnover' => 'decimal:2',
        'total_profits' => 'decimal:2',
        'taxable_profits' => 'decimal:2',
        'corporation_tax_charged' => 'decimal:2',
        'marginal_relief' => 'decimal:2',
        'total_tax_payable' => 'decimal:2',
        'computation_data' => 'array',
        'filing_due_date' => 'date',
        'payment_due_date' => 'date',
        'is_amended' => 'boolean',
    ];

    /**
     * Get the company that owns the corporation tax submission.
     */
    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        // Company's primary key is company_id; without explicit keys Laravel
        // derives company_company_id and the relation is always null.
        return $this->belongsTo(Company::class, 'company_id', 'company_id');
    }

    /**
     * Get the HMRC submission for this corporation tax submission.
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
            throw new \DomainException('Corporation tax snapshot ownership changed; reload before making changes.');
        }

        if ($persisted !== null && ($deleting || $dirty !== [])
            && (string) $persisted->hmrc_submission_id !== (string) $this->getRawOriginal('hmrc_submission_id')) {
            throw new \DomainException('Corporation tax snapshot linkage changed; reload before making changes.');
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
            throw new \DomainException('Corporation tax submission history cannot be changed or deleted.');
        }

        if ($deleting || $parentId === null) {
            return;
        }

        $parent = $parents->get($parentId);
        if ($parent === null || (string) $parent->company_id !== (string) $companyId) {
            throw new \DomainException('Corporation tax submissions require an HMRC submission for the same company.');
        }

        if (! $parent->isEditable() && ($persisted === null || ($this->isDirty()
            && ($persisted->hmrc_submission_id !== null || $parent->status !== 'submitted'
                || array_diff(array_keys($this->getDirty()), ['hmrc_submission_id']) !== [])))) {
            // Provider services link an existing, unchanged draft after a response.
            throw new \DomainException('Corporation tax submission history cannot be created or changed while linking a filing.');
        }

        if ($persisted !== null && $persisted->hmrc_submission_id === null && ! $parent->isEditable()) {
            // Compare with the original payload, using Eloquent's cast-aware equivalence.
            $snapshot = clone $persisted;
            $snapshot->setRawAttributes(array_replace(array_fill_keys($this->getFillable(), null), $this->getRawOriginal()));
            if ($snapshot->isDirty(array_diff($this->getFillable(), ['hmrc_submission_id']))) {
                throw new \DomainException('Corporation tax financial snapshot changed; reload before linking a filing.');
            }
        }
    }

    /**
     * Calculate corporation tax from financial data.
     */
    public function calculateFromFinancials(): void
    {
        $submission = $this->hmrcSubmission()->first();
        if ($submission !== null && ((string) $submission->company_id !== (string) $this->company_id || ! $submission->isEditable())) {
            throw new \DomainException('Corporation tax calculations require an editable submission for the same company.');
        }
        if (! Schema::hasColumns('expenses', ['company_id', 'expense_date'])) {
            throw new \DomainException('Corporation tax calculation requires an authoritative company-owned expense source.');
        }
        // Get total revenue for the period
        $revenue = Invoice::where('company_id', $this->company_id)
            ->whereBetween('invoice_date', [$this->accounting_period_start, $this->accounting_period_end])
            ->sum('total_amount');

        // Get total expenses for the period
        $expenses = Expense::where('company_id', $this->company_id)
            ->whereBetween('expense_date', [$this->accounting_period_start, $this->accounting_period_end])
            ->sum('amount');

        $this->turnover = $revenue;
        $this->total_profits = $revenue - $expenses;

        // Apply tax computation (simplified - actual calculation would be more complex)
        $this->taxable_profits = $this->total_profits;

        // Corporation tax rate (19% for UK as of 2024, varies by profit level)
        $taxRate = $this->getTaxRate();
        $this->corporation_tax_charged = $this->taxable_profits * $taxRate;

        // Calculate marginal relief if applicable
        $this->marginal_relief = $this->calculateMarginalRelief();

        $this->total_tax_payable = max(0, $this->corporation_tax_charged - $this->marginal_relief);

        // Store detailed computation
        $this->computation_data = [
            'revenue' => $revenue,
            'expenses' => $expenses,
            'tax_rate' => $taxRate,
            'calculated_at' => now()->toIso8601String(),
        ];

        $this->save();
    }

    /**
     * Get applicable corporation tax rate.
     */
    private function getTaxRate(): float
    {
        $rates = config('hmrc.corporation_tax.rates');

        $smallProfitsThreshold = $rates['small_profits_threshold'];
        $marginalReliefThreshold = $rates['marginal_relief_threshold'];
        $smallProfitsRate = $rates['small_profits_rate'];
        $mainRate = $rates['main_rate'];

        if ($this->taxable_profits <= $smallProfitsThreshold) {
            return $smallProfitsRate;
        } elseif ($this->taxable_profits > $marginalReliefThreshold) {
            return $mainRate;
        }

        // Marginal relief band - use main rate
        return $mainRate;
    }

    /**
     * Calculate marginal relief.
     */
    private function calculateMarginalRelief(): float
    {
        $rates = config('hmrc.corporation_tax.rates');

        $smallProfitsThreshold = $rates['small_profits_threshold'];
        $marginalReliefThreshold = $rates['marginal_relief_threshold'];
        $fraction = $rates['marginal_relief_fraction'];

        if ($this->taxable_profits <= $smallProfitsThreshold || $this->taxable_profits > $marginalReliefThreshold) {
            return 0;
        }

        // Marginal relief formula
        $relief = ($marginalReliefThreshold - $this->taxable_profits) * $fraction;

        return max(0, $relief);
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
     * Check if submission is overdue.
     */
    public function isOverdue(): bool
    {
        return now()->startOfDay()->isAfter($this->filing_due_date) &&
               (! $this->hmrcSubmission || ! $this->hmrcSubmission->isSubmitted());
    }
}
