<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laraplate\MES\Enums\DowntimeCause;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Models\Downtime;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\WorkCenter;
use Laraplate\MES\Services\CapacityService;
use Laraplate\MES\Services\WorkCenterKpiMaterializer;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow('2026-10-05 20:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function workCenterOfTheDay(): WorkCenter
{
    return WorkCenter::factory()->create(['company_id' => MesTestHelpers::makeCompany()->id]);
}

/**
 * Connects the work center to a machine (after that, downtimes only come from the machine).
 */
function connectMachine(WorkCenter $work_center): WorkCenter
{
    $device = MachineDevice::factory()->create(['work_center_id' => $work_center->id]);
    MachineSignal::factory()->create(['device_id' => $device->id, 'key' => 'state', 'role' => SignalRole::State->value, 'config' => ['map' => ['RUN' => 'running']]]);

    return $work_center;
}

it('materialises a work center with 100 downtimes and 20 operations in under 20 queries, with the same values', function (): void {
    $work_center = workCenterOfTheDay();
    $day = now()->startOfDay();

    // 100 stops of 2 minutes between 08:00 and 16:00: 40 unplanned + planned maintenance alternate.
    foreach (range(0, 99) as $index) {
        Downtime::factory()->create([
            'company_id' => $work_center->company_id,
            'work_center_id' => $work_center->id,
            'cause' => $index % 5 === 0 ? DowntimeCause::PlannedMaintenance->value : DowntimeCause::Breakdown->value,
            'started_at' => $day->copy()->addHours(8)->addMinutes($index * 4),
            'ended_at' => $day->copy()->addHours(8)->addMinutes($index * 4 + 2),
        ]);
    }

    $order = ProductionOrder::factory()->create(['company_id' => $work_center->company_id, 'quantity_planned' => 10, 'planned_start_at' => $day->copy()->addHours(8), 'planned_end_at' => $day->copy()->addHours(16)]);

    foreach (range(1, 20) as $sequence) {
        ProductionOrderOperation::factory()->create([
            'production_order_id' => $order->id,
            'work_center_id' => $work_center->id,
            'sequence' => $sequence,
            'setup_time_minutes' => 5,
            'cycle_time_minutes' => 2,
            'planned_start_at' => $day->copy()->addHours(8),
            'planned_end_at' => $day->copy()->addHours(16),
        ]);
    }

    connectMachine($work_center);

    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    $kpis = resolve(WorkCenterKpiMaterializer::class)->materialize($work_center, $day);

    // 20 planned maintenance + 80 breakdown stops of 2 minutes over 480 working minutes.
    expect($queries)->toBeLessThan(20)
        ->and($kpis->available_minutes)->toBe(480.0 - 200.0)
        ->and($kpis->availability)->toBe((480.0 - 40.0 - 160.0) / (480.0 - 40.0))
        ->and($kpis->capacity_load)->toBe(20 * (5.0 + 2.0 * 10.0))
        ->and($kpis->overloaded)->toBe(resolve(CapacityService::class)->checkOverload($work_center->id, $day, $day->copy()->endOfDay()))
        ->and($kpis->overloaded)->toBeTrue();
});

it('derives overloaded from the computed values, as the overload check does', function (): void {
    $work_center = connectMachine(workCenterOfTheDay());
    $day = now()->startOfDay();
    $order = ProductionOrder::factory()->create(['company_id' => $work_center->company_id, 'quantity_planned' => 10, 'planned_start_at' => $day->copy()->addHours(8), 'planned_end_at' => $day->copy()->addHours(16)]);
    ProductionOrderOperation::factory()->create(['production_order_id' => $order->id, 'work_center_id' => $work_center->id, 'setup_time_minutes' => 0, 'cycle_time_minutes' => 48, 'planned_start_at' => $day->copy()->addHours(8), 'planned_end_at' => $day->copy()->addHours(16)]);

    $kpis = resolve(WorkCenterKpiMaterializer::class)->materialize($work_center, $day);

    expect($kpis->capacity_load)->toBe(480.0)
        ->and($kpis->available_minutes)->toBe(480.0)
        ->and($kpis->overloaded)->toBeFalse()
        ->and($kpis->overloaded)->toBe(resolve(CapacityService::class)->checkOverload($work_center->id, $day, $day->copy()->endOfDay()));
});
