<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\MES\Machine\Mqtt\MqttIngest;
use Modules\MES\Machine\Mqtt\MqttMessageRouter;
use Modules\MES\Models\MachineSource;
use Modules\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    MesTestHelpers::makeCompany();
});

it('routes a source created after startup once the bridge reloads', function (): void {
    $first = MachineSource::factory()->mqtt()->create(['mqtt_topic' => 'plant/a/#']);
    $ingest = resolve(MqttIngest::class);
    $router = (new ReflectionProperty($ingest, 'router'))->getValue($ingest);
    expect($router->sourceFor('plant/a/m1')?->id)->toBe($first->id);

    $second = MachineSource::factory()->mqtt()->create(['mqtt_topic' => 'plant/b/#']);
    resolve(MqttMessageRouter::class)->subscriptions();

    expect($router->sourceFor('plant/b/m1')?->id)->toBe($second->id);
});
