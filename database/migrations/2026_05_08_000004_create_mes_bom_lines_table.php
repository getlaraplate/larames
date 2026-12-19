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
        $table_name = MESTables::BomLines->value;
        Schema::create($table_name, function (Blueprint $table) use ($table_name): void {
            $table->id();
            $table->foreignId('bom_id')->constrained(MESTables::Boms->value, 'id', "{$table_name}_bom_id_FK")->cascadeOnDelete();
            MigrateUtils::prefixIndex($table, 'bom_id');
            $table->foreignId('item_id')->constrained(ERPTables::Items->value, 'id', "{$table_name}_item_id_FK")->cascadeOnDelete();
            MigrateUtils::prefixIndex($table, 'item_id');
            $table->decimal('quantity', 15, 4);
            $table->string('uom', 16);
            $table->enum('consumption_method', ['backflush', 'manual']);
            $table->foreignId('routing_operation_id')
                ->nullable()
                ->constrained(MESTables::RoutingOperations->value, 'id', "{$table_name}_routing_operation_id_FK")
                ->nullOnDelete();
            MigrateUtils::prefixIndex($table, 'routing_operation_id');
            $table->integer('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(MESTables::BomLines->value);
    }
};
