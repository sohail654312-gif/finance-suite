<?php

declare(strict_types=1);

namespace Liberu\Accounting\Consolidation\Models;

use Illuminate\Database\Eloquent\Model;
use Liberu\Accounting\Consolidation\Enums\ConsolidationStatus;

/**
 * @property int|null $team_id
 * @property string $reporting_currency
 * @property ConsolidationStatus $status
 * @property array|null $entities
 * @property array|null $eliminations
 * @property array|null $report
 */
final class ConsolidationGroup extends Model
{
    protected $table = 'accounting_consolidation_groups';

    protected $fillable = ['team_id', 'group_ref', 'name', 'reporting_currency', 'status', 'entities', 'eliminations', 'translation', 'report'];

    protected $casts = ['status' => ConsolidationStatus::class, 'entities' => 'array', 'eliminations' => 'array', 'translation' => 'array', 'report' => 'array'];

    public function hasBookReport(): bool
    {
        return ($this->report['kind'] ?? null) === 'same_currency_books';
    }
}
