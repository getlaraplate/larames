<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laraplate\MES\Models\Downtime;
use Laraplate\MES\Models\MachineCount;
use Laraplate\MES\Models\MachineStateInterval;
use Laraplate\MES\Models\OperationProcessSummary;
use Laraplate\MES\Models\ProcessAggregate;
use Laraplate\MES\Models\ProcessSample;
use Laraplate\MES\Models\QualityCheckMeasurement;
use Laraplate\MES\Models\UnattributedMeasurement;

/*
 * The machine data models write their moments with milliseconds into dateTime($column, 3) columns. On Oracle those are
 * TIMESTAMP(3) columns and the session reads three fraction digits (Core's OracleConnectionResolver); before, they
 * were DATE columns and every insert failed with ORA-01830. The engines group runs this on every engine.
 */

uses(RefreshDatabase::class)->group('engines');

/**
 * Every MES model that writes milliseconds, with its millisecond columns.
 *
 * @return array<class-string<Model>, list<string>>
 */
function mes_millisecond_models(): array
{
    return [
        ProcessAggregate::class => ['bucket_start'],
        MachineCount::class => ['ts'],
        MachineStateInterval::class => ['started_at', 'ended_at'],
        Downtime::class => ['started_at', 'ended_at'],
        UnattributedMeasurement::class => ['ts', 'assigned_at'],
        OperationProcessSummary::class => ['first_ts', 'last_ts'],
        QualityCheckMeasurement::class => ['measured_at'],
        ProcessSample::class => ['ts'],
    ];
}

dataset('mes_millisecond_models', static fn (): array => array_map(
    static fn (string $class, array $columns): array => [$class, $columns],
    array_keys(mes_millisecond_models()),
    mes_millisecond_models(),
));

afterEach(function (): void {
    Carbon::setTestNow();
});

it('stores and reads the millisecond moments of a machine data model', function (string $class, array $columns): void {
    Carbon::setTestNow(Carbon::parse('2026-01-02 10:00:00'));
    $moments = [];

    foreach (array_values($columns) as $index => $column) {
        $moments[$column] = Carbon::parse('2026-01-02 10:11:12.345')->addSeconds($index);
    }

    /** @var Model $model */
    $model = $class::factory()->create($moments);
    $read = $class::query()->findOrFail($model->getKey());

    foreach ($moments as $column => $moment) {
        expect($read->getAttribute($column)?->format('Y-m-d H:i:s.v'))->toBe($moment->format('Y-m-d H:i:s.v'), $column);
    }

    // The whole second timestamps are written in the model's millisecond format too.
    expect($read->getAttribute('created_at')?->format('Y-m-d H:i:s.v'))->toBe('2026-01-02 10:00:00.000');
})->with('mes_millisecond_models');

it('lists every MES model that writes milliseconds', function (): void {
    $models = collect(glob(module_path('MES', 'app/Models/*.php')) ?: [])
        ->filter(static fn (string $path): bool => str_contains((string) file_get_contents($path), "protected \$dateFormat = 'Y-m-d H:i:s.v';"))
        ->map(static fn (string $path): string => 'Laraplate\\MES\\Models\\' . basename($path, '.php'))
        ->sort()
        ->values()
        ->all();

    expect($models)->toBe(collect(array_keys(mes_millisecond_models()))->sort()->values()->all());
});

it('lists every moment a millisecond model casts, so that each one is a millisecond column', function (string $class, array $columns): void {
    $moments = collect(new $class()->getCasts())
        // A date cast writes in the model's millisecond format too, with or without a format of its own.
        ->filter(static fn (string $cast): bool => preg_match('/^(immutable_)?(datetime|date)(:|$)/', $cast) === 1)
        ->keys()
        ->reject(static fn (string $column): bool => in_array($column, ['created_at', 'updated_at', 'deleted_at'], true))
        ->sort()
        ->values()
        ->all();

    expect($moments)->toBe(collect($columns)->sort()->values()->all());
})->with('mes_millisecond_models');
