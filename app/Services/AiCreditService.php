<?php

namespace App\Services;

use App\Models\AiCreditPeriod;
use App\Models\AiCreditUsage;
use App\Models\QuestionGenerationRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class AiCreditService
{
    /** @return array{limit: int, used: int, reserved: int, available: int, resets_at: string, timezone: string} */
    public function balance(): array
    {
        return DB::transaction(function (): array {
            $period = $this->currentPeriod();

            return [
                'limit' => $period->credit_limit,
                'used' => $period->used_credits,
                'reserved' => $period->reserved_credits,
                'available' => $period->credit_limit - $period->used_credits - $period->reserved_credits,
                'resets_at' => CarbonImmutable::parse($period->ends_on->toDateString(), config('app.timezone', 'Africa/Lagos'))->toIso8601String(),
                'timezone' => config('app.timezone', 'Africa/Lagos'),
            ];
        });
    }

    public function reserve(QuestionGenerationRun $run, string $jobId): void
    {
        DB::transaction(function () use ($run, $jobId): void {
            $locked = QuestionGenerationRun::query()->lockForUpdate()->findOrFail($run->id);
            $usage = $locked->creditUsage()->lockForUpdate()->first();
            if ($usage?->status === AiCreditUsage::STATUS_SETTLED) {
                throw ValidationException::withMessages(['quantity' => 'This generation has already completed. Start a new generation instead.']);
            }
            if ($usage?->status === AiCreditUsage::STATUS_RESERVED && $usage->queue_job_id === $jobId) {
                return;
            }
            if ($usage?->status === AiCreditUsage::STATUS_RESERVED) {
                $this->releaseUsage($usage);
            }

            $period = $this->currentPeriod();
            $available = $period->credit_limit - $period->used_credits - $period->reserved_credits;
            if ($locked->requested_count < 1 || $locked->requested_count > $available) {
                throw ValidationException::withMessages([
                    'quantity' => "Only {$available} AI question credits are available. Request fewer questions or wait for the monthly reset.",
                ]);
            }

            $period->increment('reserved_credits', $locked->requested_count);
            $usage ??= new AiCreditUsage(['question_generation_run_id' => $locked->id]);
            $usage->fill([
                'ai_credit_period_id' => $period->id,
                'queue_job_id' => $jobId,
                'status' => AiCreditUsage::STATUS_RESERVED,
                'requested_credits' => $locked->requested_count,
                'charged_credits' => 0,
                'resolved_at' => null,
            ])->save();
        });
    }

    public function settle(QuestionGenerationRun $run, string $jobId, int $count): void
    {
        DB::transaction(function () use ($run, $jobId, $count): void {
            $locked = QuestionGenerationRun::query()->lockForUpdate()->findOrFail($run->id);
            $usage = $locked->creditUsage()->lockForUpdate()->first();
            if ($usage?->queue_job_id === $jobId && ($usage->status === AiCreditUsage::STATUS_SETTLED
                || ($usage->status === AiCreditUsage::STATUS_RELEASED && $count === 0))) {
                return;
            }
            if (! $usage || $usage->queue_job_id !== $jobId || $usage->status !== AiCreditUsage::STATUS_RESERVED
                || $count < 0 || $count > $usage->requested_credits) {
                throw new LogicException('A current AI credit reservation is required before saving generated drafts.');
            }

            $period = AiCreditPeriod::query()->lockForUpdate()->findOrFail($usage->ai_credit_period_id);
            $period->update([
                'reserved_credits' => $period->reserved_credits - $usage->requested_credits,
                'used_credits' => $period->used_credits + $count,
            ]);
            $usage->update([
                'status' => $count === 0 ? AiCreditUsage::STATUS_RELEASED : AiCreditUsage::STATUS_SETTLED,
                'charged_credits' => $count,
                'resolved_at' => now(),
            ]);
        });
    }

    public function release(string $runId, string $jobId): void
    {
        DB::transaction(function () use ($runId, $jobId): void {
            QuestionGenerationRun::query()->whereKey($runId)->lockForUpdate()->first();
            $usage = AiCreditUsage::query()->where('queue_job_id', $jobId)
                ->where(fn ($query) => $query->where('question_generation_run_id', $runId)->orWhereNull('question_generation_run_id'))
                ->lockForUpdate()->first();
            if ($usage?->status === AiCreditUsage::STATUS_RESERVED) {
                $this->releaseUsage($usage);
            }
        });
    }

    private function releaseUsage(AiCreditUsage $usage): void
    {
        $period = AiCreditPeriod::query()->lockForUpdate()->findOrFail($usage->ai_credit_period_id);
        $period->decrement('reserved_credits', $usage->requested_credits);
        $usage->update(['status' => AiCreditUsage::STATUS_RELEASED, 'resolved_at' => now()]);
    }

    private function currentPeriod(): AiCreditPeriod
    {
        $now = CarbonImmutable::now(config('app.timezone', 'Africa/Lagos'));
        $day = max(1, min(31, (int) config('knowledge.credits.renewal_day', 1)));
        $start = $now->startOfMonth()->setDay(min($day, $now->daysInMonth));
        if ($now->lessThan($start)) {
            $month = $now->startOfMonth()->subMonth();
            $start = $month->setDay(min($day, $month->daysInMonth));
        }
        $nextMonth = $start->startOfMonth()->addMonth();
        $end = $nextMonth->setDay(min($day, $nextMonth->daysInMonth));
        $period = AiCreditPeriod::query()->whereDate('starts_on', $start->toDateString())->firstOrCreate([], [
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'credit_limit' => max(0, (int) config('knowledge.credits.monthly_limit', 5000)),
        ]);

        return AiCreditPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
    }
}
