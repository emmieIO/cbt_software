<?php

namespace App\Models;

use Database\Factories\AiCreditUsageFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiCreditUsage extends Model
{
    /** @use HasFactory<AiCreditUsageFactory> */
    use HasFactory, HasUlids;

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_RELEASED = 'released';

    protected $fillable = [
        'ai_credit_period_id', 'question_generation_run_id', 'queue_job_id', 'status',
        'requested_credits', 'charged_credits', 'resolved_at',
    ];

    protected $attributes = ['status' => self::STATUS_RESERVED, 'charged_credits' => 0];

    /** @return BelongsTo<AiCreditPeriod, $this> */
    public function period(): BelongsTo
    {
        return $this->belongsTo(AiCreditPeriod::class, 'ai_credit_period_id');
    }

    /** @return BelongsTo<QuestionGenerationRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(QuestionGenerationRun::class, 'question_generation_run_id');
    }

    protected function casts(): array
    {
        return ['requested_credits' => 'integer', 'charged_credits' => 'integer', 'resolved_at' => 'immutable_datetime'];
    }
}
