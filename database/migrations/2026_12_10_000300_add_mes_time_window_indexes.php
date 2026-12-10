<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\MES\Enums\MESTables;

return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->indexes() as $name => $definition) {
            if (Schema::hasIndex($definition['table'], $name)) {
                continue;
            }

            Schema::table($definition['table'], static function (Blueprint $table) use ($definition, $name): void {
                $table->index($definition['columns'], $name);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as $name => $definition) {
            if (! Schema::hasIndex($definition['table'], $name)) {
                continue;
            }

            Schema::table($definition['table'], static function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }

    /**
     * @return array<string, array{table: string, columns: list<string>}> index name => definition
     */
    private function indexes(): array
    {
        return [
            'mes_production_order_operations_wc_actual_end_idx' => [
                'table' => MESTables::ProductionOrderOperations->value,
                'columns' => ['work_center_id', 'actual_end_at'],
            ],
            'mes_production_order_operations_wc_planned_start_idx' => [
                'table' => MESTables::ProductionOrderOperations->value,
                'columns' => ['work_center_id', 'planned_start_at'],
            ],
            'mes_machine_state_intervals_ended_wc_idx' => [
                'table' => MESTables::MachineStateIntervals->value,
                'columns' => ['ended_at', 'work_center_id'],
            ],
            'mes_machine_messages_received_at_idx' => [
                'table' => MESTables::MachineMessages->value,
                'columns' => ['received_at'],
            ],
            'mes_machine_unattributed_measurements_ts_idx' => [
                'table' => MESTables::UnattributedMeasurements->value,
                'columns' => ['ts'],
            ],
            'mes_machine_incidents_occurred_at_idx' => [
                'table' => MESTables::MachineIncidents->value,
                'columns' => ['occurred_at'],
            ],
            'mes_quality_checks_checked_at_idx' => [
                'table' => MESTables::QualityChecks->value,
                'columns' => ['checked_at'],
            ],
            'mes_lot_numbers_company_created_at_idx' => [
                'table' => MESTables::LotNumbers->value,
                'columns' => ['company_id', 'created_at'],
            ],
        ];
    }
};
