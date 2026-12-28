<?php

use App\Enum\EnumTypeMedia;
use App\Models\Car;
use App\Models\CarGene;
use App\Models\CarModel;
use App\Models\CarQuiz;
use App\Models\CarQuizAnswer;
use App\Models\User;
use App\Services\Quiz\CarQuizService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Telegram\Bot\Api;

beforeEach(function () {
    Storage::fake('public');
    // A fixed time, so that changing it in config/quiz.php does not break the tests.
    config(['quiz.day_starts_at' => '12:00']);
    quizNow('2026-12-26 12:00');
});

/** Moves the clock; the time is Kyiv time. */
function quizNow(string $kyivTime): void
{
    test()->travelTo(Carbon::parse($kyivTime, 'Europe/Kyiv'));
}

function quizGene(string $name = 'MK2'): CarGene
{
    return CarGene::query()->firstWhere('name', $name) ?? CarGene::query()->forceCreate(['name' => $name]);
}

function quizCar(array $car = [], array $user = [], bool $photo = true): Car
{
    static $number = 1000;
    $number++;

    $model = CarModel::query()->firstWhere('name', 'TTS') ?? CarModel::query()->forceCreate(['name' => 'TTS']);
    $created = Car::query()->forceCreate([
        'user_id' => User::factory()->create(['name' => "Учасник $number", ...$user])->id,
        'gene_id' => quizGene()->id,
        'model_id' => $model->id,
        'license_plate' => "AA{$number}AA",
        'vin_code' => "VIN$number",
        ...$car,
    ]);

    if ($photo) {
        $created->addMediaFromString("photo $number")
            ->usingFileName('photo_collection.webp')
            ->toMediaCollection(EnumTypeMedia::PHOTO_COLLECTION->value);
    }

    return $created;
}

function quizMember(array $attributes = []): User
{
    return User::factory()->create($attributes);
}

/** What the schedule does at the start of the quiz day. */
function createQuiz(): void
{
    Artisan::call('quiz:create');
}

/** Expects exactly one message to the system errors chat. */
function expectQuizAlert(string $text): void
{
    config(['telegram.chats.system_errors' => 'errors-chat']);
    $api = Mockery::mock(Api::class);
    app()->instance(Api::class, $api);
    $api->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'errors-chat' && str_contains($params['text'], $text))
        ->andReturn([]);
}

function getQuiz(User $user): array
{
    return test()->actingAs($user)->getJson('/api/car-quiz')->assertOk()->json('data');
}

function answerQuiz(User $user, int $quizId, int $selectedId)
{
    return test()->actingAs($user)->postJson("/api/car-quiz/$quizId/answer", ['user_id' => $selectedId]);
}

function quizStats(User $user): array
{
    return test()->actingAs($user)->getJson('/api/car-quiz/stats')->assertOk()->json('data');
}

function wrongOption(CarQuiz $quiz): int
{
    return collect($quiz->option_user_ids)->first(fn (int $id) => $id !== $quiz->owner_id);
}

/** A past quiz with ready answers: [user id => points]. The first with 3 points is the first correct one. */
function pastQuiz(string $date, array $points): CarQuiz
{
    $quiz = CarQuiz::create([
        'quiz_date' => $date,
        'option_user_ids' => [],
        'first_user_id' => array_search(3, $points, true) ?: null,
    ]);

    foreach ($points as $userId => $value) {
        CarQuizAnswer::create([
            'car_quiz_id' => $quiz->id,
            'user_id' => $userId,
            'selected_user_id' => $userId,
            'is_correct' => $value > 0,
            'points' => $value,
            'answered_at' => "$date 12:00:00",
        ]);
    }

    return $quiz;
}

it('requires authentication', function () {
    $this->getJson('/api/car-quiz')->assertUnauthorized();
    $this->getJson('/api/car-quiz/stats')->assertUnauthorized();
    $this->postJson('/api/car-quiz/1/answer', ['user_id' => 1])->assertUnauthorized();
});

describe('quiz of the day', function () {
    it('gives every member the same quiz', function () {
        collect(range(1, 5))->each(fn () => quizCar());

        createQuiz();

        $first = getQuiz(quizMember())['quiz'];
        $second = getQuiz(quizMember())['quiz'];

        expect($second)->toBe($first)
            ->and($first['date'])->toBe('2026-12-26')
            ->and($first['closes_at'])->toBe('2026-12-27T12:00:00+02:00')
            ->and($first['state'])->toBe('new')
            ->and($first['points_first'])->toBe(3)
            ->and($first['points_correct'])->toBe(1)
            ->and($first['options'])->toHaveCount(3)
            ->and(CarQuiz::count())->toBe(1);
    });

    it('changes at 12:00 Kyiv time, also between months and in another server zone', function () {
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        collect(range(1, 5))->each(fn () => quizCar());
        $user = quizMember();

        quizNow('2027-01-01 11:59');
        createQuiz();
        expect(getQuiz($user)['quiz']['date'])->toBe('2026-12-31')
            ->and(quizStats($user)['month'])->toBe('2026-12');

        quizNow('2027-01-01 12:00');
        expect(getQuiz($user)['quiz']['date'])->toBe('2027-01-01')
            ->and(quizStats($user)['month'])->toBe('2027-01');
    });

    it('keeps one quiz when a parallel run has created it first', function () {
        collect(range(1, 3))->each(fn () => quizCar());
        // Cars are read after the check for a ready quiz and before the insert.
        Car::retrieved(function () {
            DB::table('car_quizzes')->insertOrIgnore(['quiz_date' => '2026-12-26', 'option_user_ids' => '[]']);
        });

        createQuiz();
        $quiz = getQuiz(quizMember())['quiz'];

        expect(CarQuiz::count())->toBe(1)
            ->and($quiz['id'])->toBe(CarQuiz::sole()->id);
    });

    it('takes only active cars of active owners with an existing photo', function () {
        $good = quizCar();
        quizCar(photo: false);
        quizCar(photo: false);
        quizCar(['active' => 0]);
        quizCar(user: ['active' => 0]);
        $lost = quizCar();
        unlink($lost->getFirstMedia('photo_collection')->getPath());

        createQuiz();

        expect(CarQuiz::sole()->car_id)->toBe($good->id);
    });

    it('does not repeat a car for 14 days, but repeats when nothing else is left', function () {
        $recent = quizCar();
        $old = quizCar();
        quizCar(photo: false);
        CarQuiz::create(['quiz_date' => '2026-12-12', 'car_id' => $recent->id, 'option_user_ids' => []]);
        CarQuiz::create(['quiz_date' => '2026-12-11', 'car_id' => $old->id, 'option_user_ids' => []]);

        createQuiz();
        expect(CarQuiz::firstWhere('quiz_date', '2026-12-26')->car_id)->toBe($old->id);

        $old->update(['active' => 0]);
        quizCar(photo: false);
        CarQuiz::where('quiz_date', '2026-12-12')->update(['quiz_date' => '2026-12-25']);
        quizNow('2026-12-27 12:00');
        createQuiz();
        expect(CarQuiz::firstWhere('quiz_date', '2026-12-27')->car_id)->toBe($recent->id);
    });

    it('offers owners of the same generation with different names', function () {
        $car = quizCar(user: ['name' => 'Олег']);
        quizCar(user: ['name' => 'олег '], photo: false);
        $same = quizCar(user: ['name' => 'Іван'], photo: false);
        quizCar(user: ['name' => 'Іван'], photo: false);
        $other = quizCar(['gene_id' => quizGene('MK1')->id], ['name' => 'Марія'], photo: false);

        createQuiz();
        $names = collect(getQuiz(quizMember())['quiz']['options'])->pluck('name')->sort()->values()->all();

        expect($names)->toBe(collect(['Олег', 'Іван', 'Марія'])->sort()->values()->all())
            ->and(CarQuiz::sole()->option_user_ids)->toContain($car->user_id, $other->user_id);

        // With enough owners of the same generation the other one is not needed.
        quizCar(user: ['name' => 'Петро'], photo: false);
        CarQuiz::query()->delete();
        createQuiz();
        $names = collect(getQuiz(quizMember())['quiz']['options'])->pluck('name');
        expect($names)->toContain('Петро', $same->user->name)->not->toContain('Марія');
    });

    it('has no quiz with fewer than three owners', function () {
        quizCar();
        quizCar();
        createQuiz();
        $user = quizMember();

        expect(getQuiz($user))->toBe([
            'quiz' => null,
            'me' => ['points' => 0, 'place' => null, 'tries' => 0, 'tries_place' => null, 'streak' => 0],
        ]);
        expect(quizStats($user)['today']['answered_count'])->toBe(0);
    });

    it('does not reveal the owner before the answer', function () {
        collect(range(1, 3))->each(fn () => quizCar());
        createQuiz();

        $data = getQuiz(quizMember());
        $quiz = CarQuiz::sole();
        $original = $quiz->car->getFirstMedia('photo_collection');

        expect($data['quiz'])->toHaveKeys(['id', 'date', 'closes_at', 'state', 'image_url', 'points_first', 'points_correct', 'options', 'result'])
            ->and(array_keys($data['quiz']))->toHaveCount(9)
            ->and($data['quiz']['result'])->toBeNull()
            ->and(collect($data['quiz']['options'])->map(fn (array $option) => array_keys($option))->unique()->all())->toBe([['id', 'name', 'profile_image']])
            ->and($data['quiz']['image_url'])->not->toBe($original->getUrl())->not->toContain('photo_collection')
            ->and(file_get_contents($quiz->getFirstMedia('photo_quiz')->getPath()))->toBe(file_get_contents($original->getPath()));
    });

    it('gives the options with photos in the same order before and after the answer', function () {
        collect(range(1, 3))->each(fn () => quizCar());
        createQuiz();
        $quiz = CarQuiz::sole();
        $member = quizMember();
        [$first, $withPhoto] = $quiz->option_user_ids;
        $photo = User::find($withPhoto)->addMediaFromString('avatar')
            ->usingFileName('profile_picture.webp')
            ->toMediaCollection(EnumTypeMedia::PROFILE_PICTURE->value);

        DB::enableQueryLog();
        $before = getQuiz($member)['quiz'];
        $userMediaQueries = collect(DB::getQueryLog())->filter(
            fn (array $query) => str_contains($query['query'], '`media`') && in_array(User::class, $query['bindings'], true)
        );
        DB::disableQueryLog();

        $options = collect($before['options']);
        $default = asset('storage/default/profile_picture.webp');

        expect($before['result'])->toBeNull()
            ->and($options->pluck('id')->all())->toBe($quiz->option_user_ids)
            ->and($options->pluck('profile_image')->all())->toBe([$default, $photo->getUrl(), $default])
            ->and($userMediaQueries)->toHaveCount(1);

        $after = answerQuiz($member, $quiz->id, $first)->assertOk()->json('data.quiz');
        expect($after['options'])->toBe($before['options']);

        // A deleted member is skipped, the others keep their order.
        User::whereKey($first)->delete();
        expect(collect(getQuiz($member)['quiz']['options'])->pluck('id')->all())->toBe(array_slice($quiz->option_user_ids, 1));
    });

    it('removes photo copies older than 30 days and keeps the quizzes', function () {
        collect(range(1, 3))->each(fn () => quizCar());
        $paths = [];

        foreach (['2026-11-25', '2026-11-26'] as $date) {
            quizNow("$date 12:00");
            createQuiz();
            $paths[$date] = CarQuiz::firstWhere('quiz_date', $date)->getFirstMedia('photo_quiz')->getPath();
        }

        quizNow('2026-12-26 12:00');
        createQuiz();

        expect(is_file($paths['2026-11-25']))->toBeFalse()
            ->and(is_file($paths['2026-11-26']))->toBeTrue()
            ->and(CarQuiz::count())->toBe(3)
            ->and(Car::all()->every(fn (Car $car) => is_file($car->getFirstMedia('photo_collection')->getPath())))->toBeTrue();
    });
});

describe('quiz:create', function () {
    it('runs every day when the quiz day starts, Kyiv time', function () {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn ($event) => str_contains($event->command ?? '', 'quiz:create'));

        // The schedule is built at boot, so it has the real value from the config file.
        [$hour, $minute] = explode(':', (require config_path('quiz.php'))['day_starts_at']);

        expect($event->expression)->toBe((int) $minute.' '.(int) $hour.' * * *')
            ->and($event->timezone)->toBe('Europe/Kyiv');
    });

    it('creates the quiz once and members get the same one', function () {
        collect(range(1, 3))->each(fn () => quizCar());
        quizNow('2026-12-26 12:00');

        $this->artisan('quiz:create')->expectsOutputToContain('Загадку на 26.12.2026 створено')->assertSuccessful();
        $this->artisan('quiz:create')->expectsOutputToContain('Загадка на 26.12.2026 вже є')->assertSuccessful();

        expect(getQuiz(quizMember())['quiz']['id'])->toBe(CarQuiz::sole()->id);
    });

    it('is not required: the first opening of the game creates a missing quiz', function () {
        collect(range(1, 3))->each(fn () => quizCar());

        $quiz = getQuiz(quizMember())['quiz'];

        expect($quiz['id'])->toBe(CarQuiz::sole()->id);
        $this->artisan('quiz:create')->expectsOutputToContain('вже є')->assertSuccessful();
    });

    it('fails and tells the system errors chat when there is nothing to pick', function () {
        expectQuizAlert('немає авто');

        $this->artisan('quiz:create')->assertFailed();

        expect(CarQuiz::count())->toBe(0);
    });

    it('fails and tells the system errors chat about an exception', function () {
        $this->mock(CarQuizService::class)->shouldReceive('current')->andThrow(new RuntimeException('disk <full>'));
        expectQuizAlert('disk &lt;full&gt;');

        $this->artisan('quiz:create')->assertFailed();
    });
});

describe('answer', function () {
    beforeEach(function () {
        collect(range(1, 3))->each(fn () => quizCar());
        createQuiz();
        $this->quiz = CarQuiz::sole();
    });

    it('gives 3 points to the first correct answer, 1 to the next and 0 for a mistake', function () {
        [$wrong, $first, $second] = [quizMember(), quizMember(), quizMember()];

        answerQuiz($wrong, $this->quiz->id, wrongOption($this->quiz))->assertOk()
            ->assertJsonPath('data.quiz.state', 'answered')
            ->assertJsonPath('data.quiz.result.is_correct', false)
            ->assertJsonPath('data.quiz.result.points', 0)
            ->assertJsonPath('data.quiz.result.is_first', false)
            ->assertJsonPath('data.quiz.result.owner.id', $this->quiz->owner_id)
            ->assertJsonPath('data.me.tries', 1)
            ->assertJsonPath('data.me.place', 1)
            ->assertJsonPath('data.me.streak', 1);

        answerQuiz($first, $this->quiz->id, $this->quiz->owner_id)->assertOk()
            ->assertJsonPath('data.quiz.result.points', 3)
            ->assertJsonPath('data.quiz.result.is_first', true)
            ->assertJsonPath('data.me.points', 3)
            ->assertJsonPath('data.me.place', 1);

        $result = answerQuiz($second, $this->quiz->id, $this->quiz->owner_id)->assertOk()->json('data.quiz.result');

        $car = $this->quiz->car;
        expect($result)->toBe([
            'is_correct' => true,
            'points' => 1,
            'is_first' => false,
            'selected_user_id' => $this->quiz->owner_id,
            'owner' => [
                'id' => $this->quiz->owner_id,
                'name' => $car->user->name,
                'profile_image' => asset('storage/default/profile_picture.webp'),
            ],
            'car' => ['id' => $car->id, 'title' => 'TTS MK2', 'license_plate' => $car->license_plate],
            'answered_count' => 3,
            'correct_count' => 2,
        ]);
    });

    it('lets the owner of the car play', function () {
        answerQuiz($this->quiz->owner, $this->quiz->id, $this->quiz->owner_id)
            ->assertOk()
            ->assertJsonPath('data.quiz.result.points', 3);
    });

    it('returns the saved result for a repeated answer, also after the quiz has closed', function () {
        $user = quizMember();
        $saved = answerQuiz($user, $this->quiz->id, wrongOption($this->quiz))->json('data.quiz.result');

        expect(answerQuiz($user, $this->quiz->id, $this->quiz->owner_id)->assertOk()->json('data.quiz.result'))->toBe($saved);

        quizNow('2026-12-27 12:00');
        expect(answerQuiz($user, $this->quiz->id, $this->quiz->owner_id)->assertOk()->json('data.quiz.result'))->toBe($saved)
            ->and(CarQuizAnswer::count())->toBe(1);
    });

    it('refuses a closed quiz and an unknown option without using the attempt', function () {
        $user = quizMember();

        answerQuiz($user, $this->quiz->id, $user->id)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Такого варіанта немає');
        $this->postJson("/api/car-quiz/{$this->quiz->id}/answer")->assertStatus(422)->assertJsonValidationErrors('user_id');
        answerQuiz($user, 999999, $user->id)->assertNotFound();

        quizNow('2026-12-27 12:00');
        answerQuiz($user, $this->quiz->id, $this->quiz->owner_id)
            ->assertStatus(409)
            ->assertJsonPath('message', 'Ця загадка вже закрита');

        expect(CarQuizAnswer::count())->toBe(0);
    });

    it('survives changes of the car during the day', function () {
        $ownerId = $this->quiz->owner_id;
        $this->quiz->owner->setAsActive(false);
        $this->quiz->car->update(['user_id' => quizMember()->id]);

        expect(getQuiz(quizMember())['quiz']['options'])->toHaveCount(3);
        answerQuiz(quizMember(), $this->quiz->id, $ownerId)->assertOk()
            ->assertJsonPath('data.quiz.result.is_correct', true)
            ->assertJsonPath('data.quiz.result.owner.id', $ownerId);

        $this->quiz->car->delete();

        expect(getQuiz(quizMember())['quiz']['image_url'])->not->toBeEmpty();
        answerQuiz(quizMember(), $this->quiz->id, $ownerId)->assertOk()
            ->assertJsonPath('data.quiz.result.is_correct', true)
            ->assertJsonPath('data.quiz.result.car', null);
    });
});

describe('score', function () {
    it('counts the streak through mistakes and an unanswered today, but not through a skipped day', function () {
        [$user, $other] = [quizMember(), quizMember()];
        pastQuiz('2026-12-20', [$user->id => 1]);
        pastQuiz('2026-12-21', [$user->id => 1]);
        pastQuiz('2026-12-22', [$user->id => 1]);
        pastQuiz('2026-12-23', [$other->id => 1]);
        // There was no quiz on 2026-12-24, so the streak goes on.
        pastQuiz('2026-12-25', [$user->id => 0, $other->id => 1]);
        pastQuiz('2026-12-26', [$other->id => 1]);

        expect(getQuiz($user)['me']['streak'])->toBe(1)
            ->and(getQuiz($other)['me']['streak'])->toBe(3)
            ->and(quizStats($user)['my'])->toBe([
                'points' => 3, 'place' => 1, 'total_points' => 3,
                'answered' => 4, 'correct' => 3, 'percent' => 75, 'streak' => 1, 'best_streak' => 3, 'first_count' => 0,
            ]);
    });

    it('shares places, lists everyone who played and counts only this month', function () {
        $leaders = User::factory()->count(20)->create();
        [$last, $inactive] = [quizMember(), quizMember(['active' => 0])];
        pastQuiz('2026-11-30', [$last->id => 3]);
        pastQuiz('2026-12-01', $leaders->mapWithKeys(fn (User $user) => [$user->id => 1])->all() + [$last->id => 0, $inactive->id => 3]);
        pastQuiz('2026-12-02', $leaders->mapWithKeys(fn (User $user) => [$user->id => 1])->all() + [$last->id => 1]);

        expect(getQuiz($last)['me'])->toBe(['points' => 1, 'place' => 2, 'tries' => 2, 'tries_place' => 1, 'streak' => 3])
            ->and(getQuiz($leaders[0])['me']['place'])->toBe(1);

        $stats = quizStats($last);
        expect($stats['top_points'])->toHaveCount(21)
            ->and($stats['top_tries'])->toHaveCount(21)
            ->and($stats['best_streaks'])->toHaveCount(21)
            ->and($stats['my'])->toMatchArray(['points' => 1, 'place' => 2, 'total_points' => 4])
            ->and($stats['top_points'][20])->toMatchArray(['place' => 2, 'points' => 1, 'tries' => 2])
            ->and($stats['top_points'][20]['user']['id'])->toBe($last->id)
            ->and(collect($stats['top_points'])->pluck('user.id'))->not->toContain($inactive->id);
    });
});

describe('statistics', function () {
    it('works without a single answer', function () {
        expect(quizStats(quizMember()))->toBe([
            'today' => ['answered_count' => 0, 'correct_count' => 0, 'first' => null, 'correct' => []],
            'month' => '2026-12',
            'top_points' => [],
            'top_tries' => [],
            'last_month' => [],
            'best_streaks' => [],
            'most_first' => [],
            'my' => [
                'points' => 0, 'place' => null, 'total_points' => 0,
                'answered' => 0, 'correct' => 0, 'percent' => 0, 'streak' => 0, 'best_streak' => 0, 'first_count' => 0,
            ],
        ]);
    });

    it('orders by the main number, then by the second one, then by name', function () {
        $a = quizMember(['name' => 'Андрій']);
        $b = quizMember(['name' => 'Борис']);
        $c = quizMember(['name' => 'Віктор']);
        $d = quizMember(['name' => 'Галина']);
        pastQuiz('2026-12-01', [$c->id => 3, $b->id => 1, $a->id => 1, $d->id => 0]);
        pastQuiz('2026-12-02', [$b->id => 1, $a->id => 1, $d->id => 0]);
        pastQuiz('2026-12-03', [$b->id => 1, $a->id => 1, $d->id => 0]);

        $stats = quizStats($a);
        $rows = fn (string $list) => collect($stats[$list])->map(fn ($row) => [$row['place'], $row['user']['name'], $row['points'], $row['tries']])->all();

        expect($rows('top_points'))->toBe([[1, 'Андрій', 3, 3], [1, 'Борис', 3, 3], [1, 'Віктор', 3, 1], [2, 'Галина', 0, 3]])
            ->and($rows('top_tries'))->toBe([[1, 'Андрій', 3, 3], [1, 'Борис', 3, 3], [1, 'Галина', 0, 3], [2, 'Віктор', 3, 1]])
            ->and(array_keys($stats['top_points'][0]['user']))->toBe(['id', 'name', 'profile_image']);
    });

    it('does not skip places after shared ones', function () {
        $users = collect(['А', 'Б', 'В', 'Г', 'Д'])->map(fn (string $name) => quizMember(['name' => $name]));
        pastQuiz('2026-12-01', $users->pluck('id')->combine([3, 3, 1, 1, 0])->all());

        expect(collect(quizStats($users[0])['top_points'])->pluck('place')->all())->toBe([1, 1, 2, 2, 3])
            ->and(getQuiz($users[4])['me']['place'])->toBe(3);
    });

    it('shows everyone who played last month', function () {
        $users = collect(['А', 'Б', 'В', 'Г', 'Д'])->map(fn (string $name) => quizMember(['name' => $name]));
        quizNow('2027-01-31 12:00');
        pastQuiz('2026-12-01', [$users[0]->id => 3, $users[1]->id => 1, $users[2]->id => 1, $users[3]->id => 1]);
        pastQuiz('2026-12-02', [$users[0]->id => 1, $users[1]->id => 1, $users[2]->id => 0, $users[4]->id => 0]);
        pastQuiz('2027-01-01', [$users[4]->id => 3]);

        $rows = collect(quizStats($users[0])['last_month'])->map(fn ($row) => [$row['place'], $row['user']['name']])->all();

        expect($rows)->toBe([[1, 'А'], [2, 'Б'], [3, 'В'], [3, 'Г'], [4, 'Д']]);
    });

    it('shows all-time records of active members only', function () {
        [$a, $b, $gone] = [quizMember(['name' => 'А']), quizMember(['name' => 'Б']), quizMember(['active' => 0])];
        pastQuiz('2026-10-01', [$gone->id => 3, $a->id => 1]);
        pastQuiz('2026-10-02', [$gone->id => 3, $a->id => 0]);
        pastQuiz('2026-10-03', [$gone->id => 3, $b->id => 1]);
        pastQuiz('2026-11-01', [$a->id => 1, $b->id => 3, $gone->id => 0]);

        $stats = quizStats($a);

        expect(collect($stats['best_streaks'])->map(fn ($row) => [$row['place'], $row['user']['name'], $row['streak']])->all())
            ->toBe([[1, 'А', 2], [1, 'Б', 2]])
            ->and(collect($stats['most_first'])->map(fn ($row) => [$row['place'], $row['user']['name'], $row['count']])->all())
            ->toBe([[1, 'Б', 1]]);
    });

    it('recounts places in the records after a deactivation and after a new answer', function () {
        collect(range(1, 3))->each(fn () => quizCar());
        [$leader, $second, $newcomer] = [quizMember(), quizMember(), quizMember()];
        pastQuiz('2026-12-24', [$leader->id => 3, $second->id => 0]);
        pastQuiz('2026-12-25', [$leader->id => 0]);
        $rows = fn () => collect(quizStats($second)['best_streaks'])->map(fn ($row) => [$row['place'], $row['user']['id']])->all();

        expect($rows())->toBe([[1, $leader->id], [2, $second->id]]);

        $leader->setAsActive(false);
        expect($rows())->toBe([[1, $second->id]]);

        createQuiz();
        $quiz = CarQuiz::firstWhere('quiz_date', '2026-12-26');
        answerQuiz($newcomer, $quiz->id, $quiz->owner_id)->assertOk();
        expect(collect($rows())->pluck(1))->toHaveCount(2)->toContain($newcomer->id);
    });

    it('lists who guessed today without naming the owner of the car', function () {
        collect(range(1, 3))->each(fn () => quizCar());
        [$user, $first, $second, $wrong] = [quizMember(), quizMember(), quizMember(), quizMember()];
        createQuiz();
        $quiz = CarQuiz::sole();
        answerQuiz($wrong, $quiz->id, wrongOption($quiz));
        answerQuiz($first, $quiz->id, $quiz->owner_id);
        $this->travel(1)->minutes();
        answerQuiz($second, $quiz->id, $quiz->owner_id);

        $response = $this->actingAs($user)->getJson('/api/car-quiz/stats')->assertOk();

        expect($response->json('data.today.answered_count'))->toBe(3)
            ->and($response->json('data.today.correct_count'))->toBe(2)
            ->and($response->json('data.today.first.id'))->toBe($first->id)
            ->and($response->json('data.today.correct.*.id'))->toBe([$first->id, $second->id])
            ->and($response->json('data.today'))->toHaveCount(4);
        $response->assertJsonMissing(['name' => $quiz->owner->name]);
    });
});
