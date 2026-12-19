<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laraplate\MES\Enums\MachineState;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Machine\MachineWatchdog;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineIncident;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Models\MachineStateInterval;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    MesTestHelpers::makeCompany();
    Carbon::setTestNow('2026-10-05 12:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return list<MachineDevice> the silent devices
 */
function fleetOf(int $devices, int $silent): array
{
    $source = MachineSource::factory()->create(['heartbeat_timeout_seconds' => 120]);
    $silent_devices = [];

    foreach (range(1, $devices) as $index) {
        $is_silent = $index <= $silent;
        $device = MachineDevice::factory()->create(['source_id' => $source->id, 'last_seen_at' => $is_silent ? '2026-10-05 11:00:00' : '2026-10-05 11:59:30']);
        MachineSignal::factory()->create(['device_id' => $device->id, 'key' => 'state', 'role' => SignalRole::State->value, 'config' => ['map' => ['RUN' => 'running']]]);

        if ($is_silent) {
            $silent_devices[] = $device;
        }
    }

    return $silent_devices;
}

/**
 * @return list<string> the SQL of the queries the callback ran
 */
function sweepQueries(Closure $callback): array
{
    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $callback();

    return $queries;
}

it('sweeps 200 devices of which 5 are silent in under 15 queries and writes nothing once they are settled', function (): void {
    $silent = fleetOf(200, 5);
    $watchdog = resolve(MachineWatchdog::class);

    expect($watchdog->sweep())->toBe(5)
        ->and(MachineStateInterval::query()->where('state', MachineState::Offline->value)->whereNull('ended_at')->pluck('device_id')->sort()->values()->all())
        ->toBe(collect($silent)->pluck('id')->sort()->values()->all());

    $queries = sweepQueries(static fn (): int => $watchdog->sweep());
    $writes = array_filter($queries, static fn (string $sql): bool => preg_match('/^(insert|update|delete)/i', $sql) === 1);

    expect(count($queries))->toBeLessThan(15)
        ->and($writes)->toBe([])
        ->and(MachineIncident::query()->count())->toBe(5);
});

it('reads the signals and the open intervals once per chunk of devices, not once per device', function (): void {
    fleetOf(200, 5);
    $watchdog = resolve(MachineWatchdog::class);
    $watchdog->sweep();

    $queries = sweepQueries(static fn (): int => $watchdog->sweep());

    expect(count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'mes_machine_signals'))))->toBeLessThanOrEqual(2)
        ->and(count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'mes_machine_state_intervals'))))->toBeLessThanOrEqual(2);
});

it('closes the Offline interval of only the devices heard again', function (): void {
    $silent = fleetOf(20, 3);
    $watchdog = resolve(MachineWatchdog::class);
    $watchdog->sweep();

    $silent[0]->update(['last_seen_at' => '2026-10-05 11:59:45']);
    $silent[1]->update(['last_seen_at' => '2026-10-05 11:59:50']);

    expect($watchdog->sweep())->toBe(0)
        ->and(MachineStateInterval::query()->where('state', MachineState::Offline->value)->whereNull('ended_at')->pluck('device_id')->all())->toBe([$silent[2]->id])
        ->and(MachineIncident::query()->unresolved()->pluck('device_id')->all())->toBe([$silent[2]->id]);
});

it('keeps the milliseconds of the instant an Offline interval is closed at', function (): void {
    $device = fleetOf(1, 1)[0];
    $watchdog = resolve(MachineWatchdog::class);
    $watchdog->sweep();
    $offline = MachineStateInterval::query()->open()->where('device_id', $device->id)->sole();

    $seen = CarbonImmutable::parse('2026-10-05 11:00:00', config()->string('app.timezone'))->addMilliseconds(250)->addSeconds(5);
    new ReflectionMethod($watchdog, 'markOnline')->invoke($watchdog, $device, $seen, $offline);

    expect(DB::table('mes_machine_state_intervals')->where('id', $offline->id)->value('ended_at'))->toBe('2026-10-05 11:00:05.250');
});
