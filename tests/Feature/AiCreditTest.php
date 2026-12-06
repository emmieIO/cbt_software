<?php

use App\Ai\Agents\QuestionGeneratorAgent;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\GenerateQuestionsFromKnowledgeJob;
use App\Models\AiCreditPeriod;
use App\Models\AiCreditUsage;
use App\Models\GeneratedQuestionDraft;
use App\Models\Question;
use App\Models\QuestionGenerationRun;
use App\Models\Subject;
use App\Models\Topic;
use App\Models\User;
use App\Services\AiCreditService;
use App\Services\CurriculumMappingService;
use App\Services\GeneratedQuestionValidator;
use App\Services\QuestionDuplicateService;
use App\Services\QuestionGenerationContextService;
use App\Services\QuestionGenerationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config(['knowledge.credits.monthly_limit' => 5000, 'knowledge.credits.renewal_day' => 1, 'app.timezone' => 'Africa/Lagos']);
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-06 12:00:00', 'Africa/Lagos'));
});

afterEach(function () {
    $this->travelBack();
});

test('the school shares one monthly allowance across teachers and exposes its reset date', function () {
    $credits = app(AiCreditService::class);
    expect($credits->balance())->toMatchArray(['limit' => 5000, 'used' => 0, 'reserved' => 0, 'available' => 5000,
        'resets_at' => '2027-01-01T00:00:00+01:00', 'timezone' => 'Africa/Lagos']);
    $first = creditRun(2);
    $second = creditRun(3);
    $credits->reserve($first, (string) Str::uuid());
    $credits->reserve($second, (string) Str::uuid());
    expect($credits->balance()['available'])->toBe(4995)
        ->and(AiCreditPeriod::query()->count())->toBe(1)
        ->and(AiCreditUsage::query()->count())->toBe(2)
        ->and($first->requested_by)->not->toBe($second->requested_by);
});

test('reservations enforce the exact school limit and reject overcommit without changing counters', function () {
    $credits = app(AiCreditService::class);
    $credits->reserve(creditRun(5000), (string) Str::uuid());
    $extra = creditRun(1);
    expect(fn () => $credits->reserve($extra, (string) Str::uuid()))->toThrow(ValidationException::class);
    expect($credits->balance())->toMatchArray(['available' => 0, 'used' => 0, 'reserved' => 5000])
        ->and($extra->creditUsage()->exists())->toBeFalse();
});

test('repeated reservation settlement and release calls do not double charge', function () {
    $credits = app(AiCreditService::class);
    $run = creditRun(3);
    $id = (string) Str::uuid();
    $credits->reserve($run, $id);
    $credits->reserve($run, $id);
    $credits->settle($run, $id, 2);
    $credits->settle($run, $id, 2);
    $credits->release($run->id, $id);
    expect($credits->balance())->toMatchArray(['used' => 2, 'reserved' => 0, 'available' => 4998])
        ->and($run->creditUsage()->sole()->charged_credits)->toBe(2)
        ->and(AiCreditUsage::query()->count())->toBe(1);
    expect(fn () => $credits->reserve($run, (string) Str::uuid()))->toThrow(ValidationException::class);
});

test('releasing reservations is idempotent and stale callbacks cannot release a replacement', function () {
    $credits = app(AiCreditService::class);
    $run = creditRun(4);
    $old = (string) Str::uuid();
    $current = (string) Str::uuid();
    $credits->reserve($run, $old);
    $credits->reserve($run, $current);
    $credits->release($run->id, $old);
    expect($credits->balance()['reserved'])->toBe(4);
    $credits->release($run->id, $current);
    $credits->release($run->id, $current);
    expect($credits->balance())->toMatchArray(['reserved' => 0, 'used' => 0, 'available' => 5000])
        ->and(AiCreditUsage::query()->sole()->status)->toBe(AiCreditUsage::STATUS_RELEASED);
});

test('invalid settlement counts roll back without consuming credits', function (int $count) {
    $credits = app(AiCreditService::class);
    $run = creditRun(2);
    $id = (string) Str::uuid();
    $credits->reserve($run, $id);
    expect(fn () => $credits->settle($run, $id, $count))->toThrow(LogicException::class);
    expect($credits->balance())->toMatchArray(['reserved' => 2, 'used' => 0]);
})->with([-1, 3]);

test('generation charges only valid saved drafts and releases a partial shortfall', function () {
    $run = creditRun(2);
    $invalid = [...creditCandidate('Explain the zero product property.'), 'expected_answer' => null, 'marking_scheme' => []];
    QuestionGeneratorAgent::fake([['questions' => [creditCandidate('Define factorisation.'), $invalid]]])->preventStrayPrompts();
    creditExecute(new GenerateQuestionsFromKnowledgeJob($run->id));
    expect($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_PARTIAL)
        ->and($run->drafts()->count())->toBe(2)
        ->and($run->creditUsage()->sole()->charged_credits)->toBe(1)
        ->and(app(AiCreditService::class)->balance())->toMatchArray(['used' => 1, 'reserved' => 0, 'available' => 4999]);
});

test('duplicate replacement prompts and replayed jobs charge each accepted question just once', function () {
    $run = creditRun(2);
    $question = creditCandidate('Define factorisation.');
    QuestionGeneratorAgent::fake([['questions' => [$question, $question]], ['questions' => [creditCandidate('Explain the zero product property.')]]])->preventStrayPrompts();
    $job = new GenerateQuestionsFromKnowledgeJob($run->id);
    creditExecute($job);
    creditExecute($job, false);
    creditExecute(new GenerateQuestionsFromKnowledgeJob($run->id), false);
    expect($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_COMPLETED)
        ->and($run->drafts()->count())->toBe(2)
        ->and(app(AiCreditService::class)->balance())->toMatchArray(['used' => 2, 'reserved' => 0])
        ->and(AiCreditUsage::query()->count())->toBe(1);
});

test('invalid or empty output consumes no credits', function (array $questions) {
    $run = creditRun(1);
    QuestionGeneratorAgent::fake([['questions' => $questions]])->preventStrayPrompts();
    creditExecute(new GenerateQuestionsFromKnowledgeJob($run->id));
    expect($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_FAILED)
        ->and(app(AiCreditService::class)->balance())->toMatchArray(['used' => 0, 'reserved' => 0, 'available' => 5000]);
})->with(['empty' => [[]], 'invalid' => [[['type' => 'short_answer', 'content' => 'Missing expected answer.']]]]);

test('a question saved concurrently is flagged without being charged', function () {
    $run = creditRun(1);
    $generator = Mockery::mock(QuestionGenerationService::class);
    $generator->shouldReceive('generate')->once()->andReturnUsing(function () use ($run): array {
        Question::factory()->create(['topic_id' => $run->topic_id, 'level' => 'ss', 'class_level' => '11', 'content' => 'Define factorisation.']);

        return ['questions' => [creditCandidate('Define factorisation.')]];
    });
    creditExecute(new GenerateQuestionsFromKnowledgeJob($run->id), generator: $generator);
    expect($run->drafts()->sole()->is_valid)->toBeFalse()
        ->and(app(AiCreditService::class)->balance())->toMatchArray(['used' => 0, 'reserved' => 0]);
});

test('an empty generation releases credits and can be manually retried successfully', function () {
    Queue::fake();
    $run = creditRun(1);
    QuestionGeneratorAgent::fake([['questions' => []]])->preventStrayPrompts();
    creditExecute(new GenerateQuestionsFromKnowledgeJob($run->id));
    expect($run->creditUsage()->sole()->status)->toBe(AiCreditUsage::STATUS_RELEASED);
    app(QuestionGenerationService::class)->queue($run->refresh());
    $retry = Queue::pushed(GenerateQuestionsFromKnowledgeJob::class)->sole();
    QuestionGeneratorAgent::fake([['questions' => [creditCandidate('Define factorisation.')]]])->preventStrayPrompts();
    creditExecute($retry);
    expect($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_COMPLETED)
        ->and(app(AiCreditService::class)->balance())->toMatchArray(['used' => 1, 'reserved' => 0])
        ->and(AiCreditUsage::query()->count())->toBe(1);
});

test('provider failure releases its reservation and the automatic retry charges only on success', function () {
    Queue::fake();
    $run = creditRun(1);
    app(QuestionGenerationService::class)->queue($run);
    $job = Queue::pushed(GenerateQuestionsFromKnowledgeJob::class)->sole();
    QuestionGeneratorAgent::fake(fn () => throw new RuntimeException('Provider unavailable.'));
    expect(fn () => creditExecute($job))->toThrow(RuntimeException::class, 'Provider unavailable');
    expect($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_FAILED)
        ->and(app(AiCreditService::class)->balance())->toMatchArray(['used' => 0, 'reserved' => 0]);
    QuestionGeneratorAgent::fake([['questions' => [creditCandidate('Define factorisation.')]]])->preventStrayPrompts();
    creditExecute($job);
    $job->failed(new TimeoutExceededException);
    expect($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_COMPLETED)
        ->and(app(AiCreditService::class)->balance())->toMatchArray(['used' => 1, 'reserved' => 0])
        ->and(AiCreditUsage::query()->count())->toBe(1);
});

test('an automatic retry with exhausted credits fails before calling a provider', function () {
    $run = creditRun(1);
    $job = new GenerateQuestionsFromKnowledgeJob($run->id);
    $run->update(['generation_attempt' => 2, 'queue_job_id' => $job->queueJobId, 'status' => QuestionGenerationRun::STATUS_FAILED]);
    app(AiCreditService::class)->reserve(creditRun(5000), (string) Str::uuid());
    QuestionGeneratorAgent::fake()->preventStrayPrompts();
    expect(fn () => creditExecute($job, false))->toThrow(ValidationException::class);
    expect($run->refresh()->error)->toContain('Only 0 AI question credits')
        ->and($run->generation_attempt)->toBe(2);
    QuestionGeneratorAgent::assertNeverPrompted();
});

test('a broker failure or unsafe timeout configuration releases the reservation', function (bool $brokerFails) {
    $run = creditRun(2);
    $originalBus = Bus::getFacadeRoot();
    if ($brokerFails) {
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Broker unavailable.'));
        Bus::swap($bus);
    } else {
        config(['queue.default' => 'redis', 'queue.connections.redis.retry_after' => 90]);
    }
    try {
        expect(app(QuestionGenerationService::class)->queue($run))->toBeFalse()
            ->and($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_FAILED)
            ->and(app(AiCreditService::class)->balance())->toMatchArray(['reserved' => 0, 'used' => 0]);
    } finally {
        Bus::swap($originalBus);
    }
})->with([true, false]);

test('a serialized timeout releases its hold but cannot release a newly queued retry', function () {
    Queue::fake();
    $run = creditRun(3);
    app(QuestionGenerationService::class)->queue($run);
    $old = Queue::pushed(GenerateQuestionsFromKnowledgeJob::class)->sole();
    $payload = serialize($old);
    $run->update(['status' => QuestionGenerationRun::STATUS_GENERATING, 'generation_attempt' => 4]);
    app(CallQueuedHandler::class)->failed(['command' => $payload], new TimeoutExceededException, $old->queueJobId);
    expect(app(AiCreditService::class)->balance()['reserved'])->toBe(0);
    app(QuestionGenerationService::class)->queue($run->refresh());
    $old->failed(new TimeoutExceededException);
    expect($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_PENDING)
        ->and(app(AiCreditService::class)->balance()['reserved'])->toBe(3);
});

test('draft persistence and credit settlement roll back together if final saving fails', function () {
    $run = creditRun(1);
    QuestionGeneratorAgent::fake([['questions' => [creditCandidate('Define factorisation.')]]]);
    $event = 'eloquent.updating: '.QuestionGenerationRun::class;
    Event::listen($event, function (QuestionGenerationRun $model): void {
        if ($model->status === QuestionGenerationRun::STATUS_COMPLETED) {
            throw new RuntimeException('Simulated final save failure.');
        }
    });
    try {
        expect(fn () => creditExecute(new GenerateQuestionsFromKnowledgeJob($run->id)))
            ->toThrow(RuntimeException::class, 'Simulated final save failure');
    } finally {
        Event::forget($event);
    }
    expect($run->refresh()->status)->toBe(QuestionGenerationRun::STATUS_FAILED)
        ->and($run->drafts()->count())->toBe(0)
        ->and(app(AiCreditService::class)->balance())->toMatchArray(['used' => 0, 'reserved' => 0]);
});

test('month rollover grants a fresh allowance without rolling over unused credits or moving in flight charges', function () {
    $credits = app(AiCreditService::class);
    $run = creditRun(5);
    $jobId = (string) Str::uuid();
    $credits->reserve($run, $jobId);
    $oldPeriod = AiCreditPeriod::query()->sole();
    $this->travelTo(CarbonImmutable::parse('2026-12-31 23:00:00', 'UTC'));
    expect($credits->balance())->toMatchArray(['available' => 5000, 'used' => 0, 'reserved' => 0]);
    $credits->reserve($run, $jobId);
    $credits->settle($run, $jobId, 4);
    expect($oldPeriod->refresh()->used_credits)->toBe(4)
        ->and($oldPeriod->reserved_credits)->toBe(0)
        ->and($credits->balance())->toMatchArray(['available' => 5000, 'used' => 0, 'reserved' => 0])
        ->and(AiCreditPeriod::query()->count())->toBe(2);
});

test('releasing an older month reservation never increases the new month allowance', function () {
    $credits = app(AiCreditService::class);
    $run = creditRun(5);
    $id = (string) Str::uuid();
    $credits->reserve($run, $id);
    $oldPeriod = AiCreditPeriod::query()->sole();
    $this->travelTo(CarbonImmutable::parse('2027-01-02', 'Africa/Lagos'));
    $credits->release($run->id, $id);
    expect($oldPeriod->refresh()->reserved_credits)->toBe(0)
        ->and($credits->balance()['available'])->toBe(5000);
});

test('renewal uses the application timezone and clamps short months without drifting', function () {
    config(['knowledge.credits.renewal_day' => 31]);
    $credits = app(AiCreditService::class);
    $this->travelTo(CarbonImmutable::parse('2027-02-27 23:00:00', 'UTC'));
    expect($credits->balance()['resets_at'])->toBe('2027-03-31T00:00:00+01:00')
        ->and(AiCreditPeriod::query()->sole()->starts_on->toDateString())->toBe('2027-02-28');
    $this->travelTo(CarbonImmutable::parse('2027-03-30 22:59:59', 'UTC'));
    expect($credits->balance()['resets_at'])->toBe('2027-03-31T00:00:00+01:00');
    $this->travelTo(CarbonImmutable::parse('2027-03-30 23:00:00', 'UTC'));
    expect($credits->balance()['resets_at'])->toBe('2027-04-30T00:00:00+01:00');
});

test('existing historical drafts are never retrospectively charged', function () {
    $run = creditRun(1);
    $run->update(['status' => QuestionGenerationRun::STATUS_COMPLETED]);
    GeneratedQuestionDraft::factory()->for($run, 'run')->create();
    creditExecute(new GenerateQuestionsFromKnowledgeJob($run->id), false);
    expect(AiCreditUsage::query()->count())->toBe(0)
        ->and(app(AiCreditService::class)->balance()['used'])->toBe(0);
});

test('deleted generation records preserve usage history and orphaned timeouts release held credits', function () {
    Queue::fake();
    $credits = app(AiCreditService::class);
    $run = creditRun(3);
    app(QuestionGenerationService::class)->queue($run);
    $job = Queue::pushed(GenerateQuestionsFromKnowledgeJob::class)->sole();
    $run->delete();
    $job->failed(new TimeoutExceededException);
    $job->failed(new TimeoutExceededException);
    expect(AiCreditUsage::query()->sole()->question_generation_run_id)->toBeNull()
        ->and($credits->balance()['reserved'])->toBe(0);
    $completed = creditRun(2);
    $id = (string) Str::uuid();
    $credits->reserve($completed, $id);
    $credits->settle($completed, $id, 2);
    $completed->delete();
    expect($credits->balance()['used'])->toBe(2);
});

test('quota validation rolls back new runs and prevents dispatch while ordinary bank access remains available', function () {
    Queue::fake();
    $run = creditRun(1);
    $user = $run->requester;
    $user->update(['permissions' => [User::PERMISSION_GENERATE_QUESTIONS]]);
    $this->mock(CurriculumMappingService::class)->shouldReceive('chunkIds')->once()->andReturn(['confirmed-chunk']);
    app(AiCreditService::class)->reserve(creditRun(5000), (string) Str::uuid());
    $before = QuestionGenerationRun::query()->count();
    $payload = ['subject_id' => $run->subject_id, 'topic_id' => $run->topic_id, 'level' => 'ss', 'class_level' => '11',
        'quantity' => 1, 'type_distribution' => ['multiple_choice' => 0, 'short_answer' => 1, 'theory' => 0], 'difficulty' => 'medium'];
    $this->actingAs($user)->post(route('question-generations.store'), $payload)->assertSessionHasErrors('quantity');
    expect(QuestionGenerationRun::query()->count())->toBe($before);
    Queue::assertNothingPushed();
    $this->get(route('questions.index'))->assertOk();
});

test('credit display and failed run retry follow the existing generation authorization', function () {
    $run = creditRun(3);
    $owner = $run->requester;
    $owner->update(['permissions' => [User::PERMISSION_GENERATE_QUESTIONS]]);
    $run->update(['status' => QuestionGenerationRun::STATUS_FAILED]);
    $this->actingAs(User::factory()->create())->get(route('question-generations.index'))->assertForbidden();
    $this->post(route('question-generations.retry', $run))->assertForbidden();
    expect(AiCreditPeriod::query()->count())->toBe(0);
    $this->actingAs($owner)->get(route('question-generations.show', $run))->assertInertia(fn (Assert $page) => $page
        ->where('aiCredits.available', 5000)->where('aiCredits.limit', 5000));
    app(AiCreditService::class)->reserve(creditRun(4999), (string) Str::uuid());
    $this->post(route('question-generations.retry', $run))->assertSessionHasErrors('quantity');
    expect($run->fresh()->status)->toBe(QuestionGenerationRun::STATUS_FAILED);
});

test('polling credits avoids rebuilding curriculum coverage and does not expose another teachers runs', function () {
    $user = User::factory()->create(['permissions' => [User::PERMISSION_GENERATE_QUESTIONS]]);
    $this->mock(CurriculumMappingService::class)->shouldNotReceive('coverage');
    $this->actingAs($user)->get(route('question-generations.index'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(Request::create('/')),
        'X-Inertia-Partial-Component' => 'QuestionGeneration/Index',
        'X-Inertia-Partial-Data' => 'aiCredits',
    ])->assertOk()->assertJsonPath('props.aiCredits.available', 5000)
        ->assertJsonMissingPath('props.subjects')->assertJsonMissingPath('props.runs');
});

test('polling credits on a finished run does not repeat expensive draft duplicate checks', function () {
    $run = creditRun(2);
    $owner = $run->requester;
    $owner->update(['permissions' => [User::PERMISSION_GENERATE_QUESTIONS]]);
    $this->mock(QuestionDuplicateService::class)->shouldNotReceive('history');
    $this->actingAs($owner)->get(route('question-generations.show', $run), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(Request::create('/')),
        'X-Inertia-Partial-Component' => 'QuestionGeneration/Show',
        'X-Inertia-Partial-Data' => 'aiCredits',
    ])->assertOk()->assertJsonPath('props.aiCredits.available', 5000)->assertJsonMissingPath('props.run');
});

function creditRun(int $count): QuestionGenerationRun
{
    $subject = Subject::factory()->create(['level' => 'ss']);
    $topic = Topic::factory()->for($subject)->create(['class_level' => '11']);

    return QuestionGenerationRun::factory()->create(['subject_id' => $subject->id, 'topic_id' => $topic->id,
        'level' => 'ss', 'class_level' => '11', 'requested_count' => $count,
        'type_distribution' => ['multiple_choice' => 0, 'short_answer' => $count, 'theory' => 0]]);
}

/** @return array<string, mixed> */
function creditCandidate(string $content): array
{
    return ['type' => 'short_answer', 'difficulty' => 'medium', 'content' => $content, 'explanation' => 'Use the lesson note.',
        'expected_answer' => 'Express an expression as a product of its factors.', 'options' => [],
        'marking_scheme' => [['point' => 'Gives a correct explanation.', 'weight' => 1]], 'source_chunk_ids' => ['source-one']];
}

function creditExecute(GenerateQuestionsFromKnowledgeJob $job, bool $expectsRetrieval = true, ?QuestionGenerationService $generator = null): void
{
    $context = Mockery::mock(QuestionGenerationContextService::class);
    if ($expectsRetrieval) {
        $context->shouldReceive('build')->once()->andReturn(['query' => 'Factorisation', 'context' => 'Factorisation lesson note.',
            'sources' => [['chunk_id' => 'source-one', 'document_id' => 'document-one', 'content' => 'Factorisation lesson note.']]]);
    } else {
        $context->shouldNotReceive('build');
    }
    $job->handle($context, $generator ?? app(QuestionGenerationService::class), app(GeneratedQuestionValidator::class));
}
