<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laraplate\MES\Http\Controllers\MachineAgentConfigController;
use Laraplate\MES\Http\Controllers\MachineAgentConfigReportController;
use Laraplate\MES\Http\Controllers\MachineDataIngestController;
use Laraplate\MES\Http\Middleware\ResolveMachineSource;
use Laraplate\MES\Models\MachineAgentConfig;
use Laraplate\MES\Models\MachineAgentConfigReport;
use Laraplate\MES\Models\MachineMessage;

/*
 * Inbound endpoint of the machine sources (our edge agent or a customer gateway), on the CRUD path of the
 * messages it creates. Core's API authentication reads the bearer token of the source's service account; the
 * source is resolved from that account, so the URL carries no source id. Registered before Core's generic
 * `insert/{module}/{entity}`, which therefore never sees this path.
 */
Route::post('insert/mes/machine-messages', MachineDataIngestController::class)
    ->middleware([ResolveMachineSource::class . ':' . MachineMessage::class . ',insert', 'throttle:mes-machine-ingest'])
    ->name('machine-messages.insert');

/*
 * Configuration delivery to the source's edge agent, on the CRUD paths of the configurations and their reports,
 * registered before Core's generic `detail/{module}/{entity}` and `insert/{module}/{entity}`. Both share one request
 * budget per service account (`mes.machine.config_rate_limit_per_minute`).
 */
Route::get('detail/mes/machine-agent-configs', MachineAgentConfigController::class)
    ->middleware([ResolveMachineSource::class . ':' . MachineAgentConfig::class . ',select', 'throttle:mes-machine-agent-config'])
    ->name('machine-agent-configs.detail');

Route::post('insert/mes/machine-agent-config-reports', MachineAgentConfigReportController::class)
    ->middleware([ResolveMachineSource::class . ':' . MachineAgentConfigReport::class . ',insert', 'throttle:mes-machine-agent-config'])
    ->name('machine-agent-config-reports.insert');
