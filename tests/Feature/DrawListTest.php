<?php

use App\Models\Draw;
use App\Models\User;

function drawWith(string $status, string $createdAt): int
{
    return Draw::query()->forceCreate([
        'title' => "$status $createdAt",
        'status' => $status,
        'created_at' => $createdAt,
    ])->id;
}

function drawIds(int $page = 1): array
{
    return test()->getJson("/api/draws?page={$page}")->assertOk()->json('data.*.id');
}

beforeEach(fn () => $this->actingAs(User::factory()->create()));

test('active and planned draws go first, past ones last, newest first in each group', function () {
    $finishedNew = drawWith('finished', '2026-06-01 12:00:00');
    $activeOld = drawWith('active', '2026-01-01 12:00:00');
    $cancelled = drawWith('cancelled', '2026-05-01 12:00:00');
    $planned = drawWith('planned', '2026-02-01 12:00:00');
    $finishedOld = drawWith('finished', '2026-04-01 12:00:00');

    expect(drawIds())->toBe([$planned, $activeOld, $finishedNew, $cancelled, $finishedOld]);
});

test('an old active draw is on the first page even behind a page of finished ones', function () {
    $active = drawWith('active', '2025-01-01 12:00:00');
    $finished = collect(range(1, 16))->map(fn () => drawWith('finished', '2026-06-01 12:00:00'));

    expect([...drawIds(1), ...drawIds(2)])->toBe([$active, ...$finished->reverse()->values()]);
});

test('a reactivated draw returns to the top', function () {
    $active = drawWith('active', '2026-06-01 12:00:00');
    $draw = drawWith('finished', '2026-01-01 12:00:00');
    Draw::find($draw)->update(['status' => 'active']);
    $past = drawWith('finished', '2026-07-01 12:00:00');

    expect(drawIds())->toBe([$active, $draw, $past]);
});
