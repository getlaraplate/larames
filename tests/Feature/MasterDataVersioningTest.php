<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\MES\Models\Bom;
use Laraplate\MES\Models\BomLine;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\Routing;
use Laraplate\MES\Models\RoutingOperation;

uses(RefreshDatabase::class);

dataset('versioned models', [
    'bom' => [Bom::class, fn () => Bom::factory()->create(['version' => '1.0']), 'version', '1.1'],
    'routing' => [Routing::class, fn () => Routing::factory()->create(['version' => '1.0']), 'version', '1.1'],
    'production order' => [ProductionOrder::class, fn () => ProductionOrder::factory()->create(['quantity_planned' => 10]), 'quantity_planned', 12],
]);

it('seeds a DIFF version strategy setting for the model (D9)', function (string $class): void {
    Artisan::call('db:seed', ['--no-interaction' => true]);

    $setting = Setting::query()->where('name', 'versioning.strategy.' . (new $class())->getTable())->first();

    expect($setting)->not->toBeNull()
        ->and($setting->value)->toBe(VersionStrategy::DIFF->value);
})->with([Bom::class, Routing::class, ProductionOrder::class]);

it('records what changed on every save once seeded', function (string $class, Closure $make, string $attribute, string|int $new_value): void {
    Artisan::call('db:seed', ['--no-interaction' => true]);
    app(PerModelSettingResolver::class)->flush();
    $class::resetVersionStrategyCache();

    $model = $make();
    $before = $model->versions()->count();

    $model->update([$attribute => $new_value]);

    $versions = $model->versions()->get();
    expect($versions)->toHaveCount($before + 1)
        ->and($versions->last()->contents)->toHaveKey($attribute);
})->with('versioned models');

dataset('versioned lines', [
    'bom line' => [BomLine::class, fn () => BomLine::factory()->create(['quantity' => 2]), 'quantity', 5],
    'routing operation' => [RoutingOperation::class, fn () => RoutingOperation::factory()->create(['description' => 'Cut']), 'description', 'Cut and deburr'],
]);

it('records edits to lines and operations, which carry the substance of a bom or routing', function (string $class, Closure $make, string $attribute, string|int $new_value): void {
    Artisan::call('db:seed', ['--no-interaction' => true]);
    app(PerModelSettingResolver::class)->flush();
    $class::resetVersionStrategyCache();

    $model = $make();
    $before = $model->versions()->count();

    $model->update([$attribute => $new_value]);

    expect($model->versions()->count())->toBe($before + 1);
})->with('versioned lines');

it('keeps the whole image of a line or operation that is deleted for good', function (string $class, Closure $make, string $attribute): void {
    Artisan::call('db:seed', ['--no-interaction' => true]);
    app(PerModelSettingResolver::class)->flush();
    $class::resetVersionStrategyCache();

    $model = $make();
    $id = $model->getKey();
    $original = $model->getAttribute($attribute);

    $model->delete();

    expect($class::query()->whereKey($id)->exists())->toBeFalse();

    $snapshot = Version::query()->where('versionable_type', $model->getMorphClass())->where('versionable_id', $id)->sole();

    expect($snapshot->change_type)->toBe(VersionChangeType::Deleted)
        ->and($snapshot->original_contents[$attribute])->toEqual($original);
})->with([
    'bom line' => [BomLine::class, fn () => BomLine::factory()->create(['quantity' => 7]), 'quantity'],
    'routing operation' => [RoutingOperation::class, fn () => RoutingOperation::factory()->create(['description' => 'Weld seam']), 'description'],
]);
