<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\Shift;
use Laraplate\MES\Models\WorkCenter;
use Laraplate\MES\Models\WorkCenterCalendar;
use Laraplate\MES\Tests\Support\MesTestHelpers;

/*
 * Columns whose value an engine reads back in its own form: SQL Server returns integers as strings, Oracle keeps
 * a schema `time` as a DATE and SQL Server's TIME carries fractional seconds. The models read them the same way
 * on every engine.
 */

uses(RefreshDatabase::class);

it('reads the keys of an operation as integers whatever the driver returns', function (): void {
    $operation = (new ProductionOrderOperation)->setRawAttributes([
        'production_order_id' => '3',
        'work_center_id' => '9',
    ]);

    expect($operation->production_order_id)->toBe(3)
        ->and($operation->work_center_id)->toBe(9);
});

it('reads the work center of a calendar slot as an integer whatever the driver returns', function (): void {
    expect((new WorkCenterCalendar)->setRawAttributes(['work_center_id' => '9'])->work_center_id)->toBe(9);
});

it('reads a stored time of day as HH:MM:SS', function (string $stored, string $read): void {
    expect((new WorkCenterCalendar)->setRawAttributes(['start_time' => $stored])->start_time)->toBe($read)
        ->and((new Shift)->setRawAttributes(['end_time' => $stored])->end_time)->toBe($read);
})->with([
    'sqlite as written' => ['09:00', '09:00:00'],
    'mysql, pgsql' => ['09:00:00', '09:00:00'],
    'sql server time(7)' => ['09:00:00.0000000', '09:00:00'],
    'oracle date' => ['1970-01-01 09:00:00', '09:00:00'],
    'one-digit hour' => ['7:05', '07:05:00'],
]);

it('writes a time of day as HH:MM:SS, on a fixed day in the date format on Oracle', function (): void {
    $slot = new WorkCenterCalendar(['start_time' => '09:00', 'end_time' => '17:30:15']);
    $oracle = $slot->getConnection()->getDriverName() === 'oracle';

    expect($slot->getAttributes()['start_time'])->toBe($oracle ? '1970-01-01 09:00:00' : '09:00:00')
        ->and($slot->getAttributes()['end_time'])->toBe($oracle ? '1970-01-01 17:30:15' : '17:30:15');
});

it('refuses a value that is not a time of day', function (string $value): void {
    new WorkCenterCalendar(['start_time' => $value]);
})->with(['nine', '24:00', '09:60', ''])->throws(InvalidArgumentException::class);

it('stores a calendar slot and a shift and reads their times back in order', function (): void {
    $company = MesTestHelpers::makeCompany();
    $work_center = WorkCenter::factory()->create(['company_id' => $company->id]);

    WorkCenterCalendar::query()->create(['work_center_id' => $work_center->id, 'day_of_week' => 0, 'start_time' => '13:00', 'end_time' => '17:00']);
    WorkCenterCalendar::query()->create(['work_center_id' => $work_center->id, 'day_of_week' => 0, 'start_time' => '09:00', 'end_time' => '12:00']);
    $shift = Shift::factory()->create(['company_id' => $company->id, 'start_time' => '22:00', 'end_time' => '06:00']);

    $slots = WorkCenterCalendar::query()->where('work_center_id', $work_center->id)->orderBy('start_time')->get();

    expect($slots->map(static fn (WorkCenterCalendar $slot): array => [$slot->start_time, $slot->end_time])->all())
        ->toBe([['09:00:00', '12:00:00'], ['13:00:00', '17:00:00']])
        ->and($slots->first()?->work_center_id)->toBe($work_center->id)
        ->and($shift->fresh()?->start_time)->toBe('22:00:00')
        ->and($shift->fresh()?->end_time)->toBe('06:00:00');
});
