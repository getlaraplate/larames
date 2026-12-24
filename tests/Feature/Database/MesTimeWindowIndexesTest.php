<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laraplate\MES\Enums\MESTables;

uses(RefreshDatabase::class);

dataset('mes_time_window_indexes', [
    'operations by work center and actual end' => [MESTables::ProductionOrderOperations->value, 'mes_production_order_operations_wc_actual_end_idx', ['work_center_id', 'actual_end_at']],
    'operations by work center and planned start' => [MESTables::ProductionOrderOperations->value, 'mes_production_order_operations_wc_planned_start_idx', ['work_center_id', 'planned_start_at']],
    'state intervals by end and work center' => [MESTables::MachineStateIntervals->value, 'mes_machine_state_intervals_ended_wc_idx', ['ended_at', 'work_center_id']],
    'machine messages by reception time' => [MESTables::MachineMessages->value, 'mes_machine_messages_received_at_idx', ['received_at']],
    'unattributed measurements by timestamp' => [MESTables::UnattributedMeasurements->value, 'mes_machine_unattributed_measurements_ts_idx', ['ts']],
    'machine incidents by occurrence time' => [MESTables::MachineIncidents->value, 'mes_machine_incidents_occurred_at_idx', ['occurred_at']],
    'quality checks by check time' => [MESTables::QualityChecks->value, 'mes_quality_checks_checked_at_idx', ['checked_at']],
    'lot numbers by company and creation time' => [MESTables::LotNumbers->value, 'mes_lot_numbers_company_created_at_idx', ['company_id', 'created_at']],
]);

it('creates the time-window index', function (string $table, string $index, array $columns): void {
    expect(Schema::hasIndex($table, $index))->toBeTrue();

    $indexed_columns = array_map(
        static fn (array $definition): array => $definition['columns'],
        Schema::getIndexes($table),
    );

    expect($indexed_columns)->toContain($columns);
})->with('mes_time_window_indexes');
