<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\ERP\Enums\ERPTables;
use Laraplate\MES\Enums\MESTables;

return new class extends Migration
{
    public function up(): void
    {
        $table_name = MESTables::UnattributedMeasurements->value;
        Schema::create($table_name, function (Blueprint $table) use ($table_name): void {
            $table->id();
            $table->foreignId('company_id')->constrained(ERPTables::Companies->value, 'id', "{$table_name}_company_id_FK")->restrictOnDelete();
            $table->foreignId('signal_id')
                ->constrained(MESTables::MachineSignals->value, 'id', "{$table_name}_signal_id_FK")
                ->cascadeOnDelete();
            $table->foreignId('device_id')
                ->constrained(MESTables::MachineDevices->value, 'id', "{$table_name}_device_id_FK")
                ->cascadeOnDelete();
            $table->foreignId('work_center_id')
                ->constrained(MESTables::WorkCenters->value, 'id', "{$table_name}_work_center_id_FK")
                ->cascadeOnDelete();
            $table->foreignId('production_order_operation_id')
                ->nullable()
                ->constrained(MESTables::ProductionOrderOperations->value, 'id', "{$table_name}_operation_id_FK")
                ->nullOnDelete();
            $table->dateTime('ts', 3);
            $table->decimal('value', 15, 4);
            $table->string('serial', 128)->nullable();
            $table->json('context')->nullable();
            $table->dateTime('assigned_at', 3)->nullable();
            MigrateUtils::timestamps($table, hasCreateUpdate: true);

            $table->unique(['signal_id', 'ts'], "{$table_name}_signal_ts_UN");
            $table->index(['production_order_operation_id', 'assigned_at'], "{$table_name}_operation_assigned_IDX");
            MigrateUtils::prefixIndex($table, 'company_id');

            $table->index('ts', "{$table_name}_ts_idx");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(MESTables::UnattributedMeasurements->value);
    }
};
