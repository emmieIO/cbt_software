<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AiCreditPeriodFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 */
class AiCreditPeriod extends Model
{
    /** @use HasFactory<AiCreditPeriodFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['starts_on', 'ends_on', 'credit_limit', 'used_credits', 'reserved_credits'];

    protected $attributes = ['credit_limit' => 5000, 'used_credits' => 0, 'reserved_credits' => 0];

    /** @return HasMany<AiCreditUsage, $this> */
    public function usages(): HasMany
    {
        return $this->hasMany(AiCreditUsage::class);
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'credit_limit' => 'integer',
            'used_credits' => 'integer',
            'reserved_credits' => 'integer',
        ];
    }
}
