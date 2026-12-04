<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ExchangeRateService;
use App\Support\PersistedTeamAccess;
use App\Traits\IsTenantModel;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * @property int|null $team_id
 * @property string|null $xero_id
 * @property string|null $sage_id
 * @property string|null $normal_balance
 * @property-read Collection<int, self> $children
 * @property-read self|null $parent
 */
class Account extends Model
{
    use HasFactory;
    use IsTenantModel;

    #[\Override]
    public function save(array $options = []): bool
    {
        return (bool) $this->writeAccount(fn (): bool => parent::save($options));
    }

    #[\Override]
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return (bool) $this->writeAccount(fn (): bool => parent::saveOrIgnore($options, $uniqueBy));
    }

    #[\Override]
    public function delete(): ?bool
    {
        return $this->writeAccount(fn (): ?bool => parent::delete(), deleting: true);
    }

    private function writeAccount(Closure $write, bool $deleting = false): ?bool
    {
        return $this->getConnection()->transaction(function () use ($write, $deleting): ?bool {
            if (! $this->exists && ! $this->team_id && auth()->check()) {
                $teamId = PersistedTeamAccess::selectedTeamId(write: true);
                if ($teamId === null && (int) auth()->user()?->current_team_id > 0) {
                    throw new DomainException('Account creation requires a current accounting team role.');
                }
                $this->team_id = $teamId;
            }
            $key = $this->getRawOriginal($this->getKeyName(), $this->getKey());
            $persistedTeam = $this->exists ? $this->newQueryWithoutScopes()->whereKey($key)->value('team_id') : null;
            $ids = array_values(array_unique(array_filter([(int) $persistedTeam, (int) $this->team_id], fn (int $id): bool => $id > 0)));
            sort($ids);
            Team::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $persisted = $this->exists ? $this->newQueryWithoutScopes()->whereKey($key)->lockForUpdate()->firstOrFail() : null;
            if ($persisted !== null && ((int) $persisted->team_id !== (int) $persistedTeam
                || (int) $this->getRawOriginal('team_id') !== (int) $persisted->team_id)) {
                throw new DomainException('The account team changed; reload before saving.');
            }
            if ($deleting && $persisted !== null && ($persisted->journalEntryLines()->exists()
                || $persisted->transactions()->exists() || $persisted->children()->exists())) {
                throw new DomainException('An account in financial use must be inactivated instead of deleted.');
            }
            if ($persisted !== null && JournalEntryLine::query()->where('account_id', $key)
                ->whereHas('journalEntry', fn ($query) => $query->where('is_posted', true))->exists()) {
                if ($deleting || $this->isDirty([$this->getKeyName(), 'team_id', 'account_number', 'account_type', 'normal_balance', 'opening_balance', 'currency_id'])) {
                    throw new DomainException('Posted account identity and financial interpretation are immutable.');
                }
            }

            return $write();
        });
    }

    #[\Override]
    protected $fillable = [
        'account_number',
        'account_name',
        'account_type',
        'normal_balance',
        'balance',
        'opening_balance',
        'description',
        'currency_id',
        'parent_id',
        'industry_type',
        'is_active',
        'allow_manual_entry',
        'user_id',
        'team_id',
        'qbo_id',
        'qbo_sync_token',
        'xero_id',
        'sage_id',
    ];

    #[\Override]
    protected $casts = [
        'balance' => 'decimal:2',
        'opening_balance' => 'decimal:2',
        'is_active' => 'boolean',
        'allow_manual_entry' => 'boolean',
    ];

    #[\Override]
    protected static function boot()
    {
        parent::boot();

        static::creating(function (Account $account): void {
            if (empty($account->user_id) && auth()->check()) {
                $account->user_id = auth()->id();
            }

            // Set normal_balance based on account_type if not provided
            if (! $account->normal_balance) {
                $account->normal_balance = in_array($account->account_type, ['asset', 'expense'])
                    ? 'debit'
                    : 'credit';
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Currency, $this> */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id', 'currency_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    /**
     * @return HasMany<Account, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Account::class, 'parent_id');
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    public function journalEntryLines()
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    public function getBalanceInCurrency(Currency $targetCurrency)
    {
        // An account with no explicit currency holds its balance in the default
        // (reporting) currency — fall back to it rather than passing null.
        $source = $this->currency ?? Currency::where('is_default', true)->first();

        if (! $source || $source->currency_id === $targetCurrency->currency_id) {
            return $this->balance;
        }

        $rate = app(ExchangeRateService::class)->getExchangeRate($source, $targetCurrency);

        return $this->balance * ($rate ?? 1);
    }

    public function getBalanceInDefaultCurrency()
    {
        $defaultCurrency = Currency::where('is_default', true)->first();

        return $this->getBalanceInCurrency($defaultCurrency);
    }

    /**
     * Calculate the current balance including child accounts
     */
    public function getCalculatedBalanceAttribute()
    {
        $balance = $this->balance;

        foreach ($this->children as $child) {
            $balance += $child->calculated_balance;
        }

        return $balance;
    }

    /**
     * Check if this account can accept manual journal entries
     */
    public function canAcceptEntries()
    {
        if (! $this->allow_manual_entry) {
            return false;
        }

        // Parent accounts with children should not accept direct entries
        if ($this->children()->count() > 0) {
            return false;
        }

        return $this->is_active;
    }
}
