<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\MES\Machine\Mqtt\MqttIngest;
use Laraplate\MES\Machine\Mqtt\MqttMessageRouter;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Tests\Support\MesTestHelpers;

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
