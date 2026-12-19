<?php

declare(strict_types=1);

use Laraplate\Core\Tests\Stubs\Database\Db2PretendConnection;

it('sets the active configuration of a source to null when it is deleted, on both Db2 variants', function (string $driver): void {
    $sql = Db2PretendConnection::capture(static function (): void {
        $migration = require base_path('Modules/MES/database/migrations/2026_10_16_000001_create_mes_machine_agent_configs_table.php');
        $migration->up();
    }, $driver);
    $foreign_key = array_values(array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'mes_machine_sources_active_config_id_FK')));

    expect($foreign_key)->toHaveCount(1)
        ->and($foreign_key[0])->toEndWith('references mes_machine_agent_configs ("ID") on delete set null');
})->with([
    'Db2 for i' => ['db2_ibmi_odbc'],
    'Db2 LUW' => ['db2_expressc_odbc'],
]);
