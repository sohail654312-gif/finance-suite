<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\IsTenantModel;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** @property int|null $team_id */
class Asset extends Model
{
    use HasFactory;
    use IsTenantModel;

    #[\Override]
    protected $primaryKey = 'asset_id';

    #[\Override]
    protected $fillable = [
        'asset_name',
        'asset_cost',
        'useful_life_years',
        'depreciation_method',
        'salvage_value',
        'acquisition_date',
        'is_active',
    ];

    #[\Override]
    protected $casts = [
        'acquisition_date' => 'date',
        'is_active' => 'boolean',
    ];

    public function assetAcquisitions()
    {
        return $this->hasMany(AssetAcquisition::class, 'asset_id');
    }

    public function depreciationCalculations()
    {
        return $this->hasMany(DepreciationCalculation::class, 'asset_id');
    }

    public function calculateDepreciation(): void
    {
        $this->getConnection()->transaction(function (): void {
            $source = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            if ($source->depreciationCalculations()->exists()) {
                return;
            }
            if ($source->useful_life_years < 1 || $source->asset_cost < 0 || $source->salvage_value < 0
                || $source->salvage_value > $source->asset_cost || $source->acquisition_date === null
                || ! in_array($source->depreciation_method, ['straight_line', 'reducing_balance'], true)) {
                throw new DomainException('Depreciation requires a valid asset cost, salvage value, life, method and acquisition date.');
            }
            if ($source->depreciation_method === 'straight_line') {
                $source->calculateStraightLineDepreciation();
            } else {
                $source->calculateReducingBalanceDepreciation();
            }
        });
    }

    protected function calculateStraightLineDepreciation()
    {
        $depreciableAmount = $this->asset_cost - $this->salvage_value;
        $annualDepreciation = $depreciableAmount / $this->useful_life_years;

        $startDate = $this->acquisition_date;
        $currentValue = $this->asset_cost;

        for ($year = 1; $year <= $this->useful_life_years; $year++) {
            $currentValue -= $annualDepreciation;

            $this->persistDepreciationYear([
                'asset_id' => $this->asset_id,
                'year' => $year,
                'depreciation_amount' => $annualDepreciation,
                'accumulated_depreciation' => $annualDepreciation * $year,
                'book_value' => max($currentValue, $this->salvage_value),
                'calculation_date' => $startDate->copy()->addYears($year),
            ]);
        }
    }

    protected function calculateReducingBalanceDepreciation()
    {
        $rate = 2 / $this->useful_life_years; // Double declining rate
        $currentValue = $this->asset_cost;
        $startDate = $this->acquisition_date;

        for ($year = 1; $year <= $this->useful_life_years; $year++) {
            $depreciation = min($currentValue * $rate, max(0, $currentValue - $this->salvage_value));
            $currentValue = max($this->salvage_value, $currentValue - $depreciation);

            $this->persistDepreciationYear([
                'asset_id' => $this->asset_id,
                'year' => $year,
                'depreciation_amount' => $depreciation,
                'accumulated_depreciation' => $this->asset_cost - $currentValue,
                'book_value' => $currentValue,
                'calculation_date' => $startDate->copy()->addYears($year),
            ]);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function persistDepreciationYear(array $attributes): void
    {
        $row = (new DepreciationCalculation())->fill($attributes)->forceFill(['team_id' => $this->team_id]);

        if (! $row->saveOrFail()) {
            throw new DomainException('The depreciation period could not be recorded.');
        }
    }
}
