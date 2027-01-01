<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Filament\Support\UndeclaredComponents;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\Unattended;
use Laraplate\MES\Filament\Resources\MachineProfiles\Pages\ListMachineProfiles;
use Laraplate\MES\Filament\Resources\ProductionOrders\Pages\EditProductionOrder;
use Laraplate\MES\Filament\Resources\ProductionOrders\ProductionOrderResource;
use Laraplate\MES\Filament\Resources\UnattributedMeasurements\Pages\ListUnattributedMeasurements;
use Laraplate\MES\Filament\Resources\UnmappedSignals\Pages\ListUnmappedSignals;
use Laraplate\MES\Filament\Widgets\ProductionDashboardWidget;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineProfile;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Models\NonConformance;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\QualityCheckMeasurement;
use Laraplate\MES\Models\UnattributedMeasurement;
use Laraplate\MES\Models\UnmappedSignal;
use Laraplate\MES\Policies\MesModelPolicy;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * What the backoffice asks before it opens a page of the module or offers a button, for a person whose permissions are
 * on `web`, as `permission:refresh` creates them.
 */
it('has every resource, page and widget of the module say who may open it', function (): void {
    $panel = Filament::getPanel('admin');
    $components = array_filter(
        [...$panel->getResources(), ...$panel->getPages(), ...$panel->getWidgets()],
        static fn (string $class): bool => str_starts_with($class, 'Laraplate\\MES\\'),
    );

    expect($components)->not->toBeEmpty()
        ->and(array_values(array_filter($components, UndeclaredComponents::contains(...))))->toBe([]);
});

it('opens the list and the edit page of an order to who may read and update it', function (): void {
    $order = ProductionOrder::factory()->create();
    $user = BackofficeBrowser::signIn($order);
    $edit_url = ProductionOrderResource::getUrl('edit', ['record' => $order]);

    BackofficeBrowser::open(ProductionOrderResource::getUrl())->assertForbidden();
    BackofficeBrowser::grant($user, PermissionName::forModel($order, 'select'));
    BackofficeBrowser::open(ProductionOrderResource::getUrl())->assertOk();

    BackofficeBrowser::open($edit_url)->assertForbidden();
    BackofficeBrowser::grant($user, PermissionName::forModel($order, 'update'));
    BackofficeBrowser::open($edit_url)->assertOk();
});

it('answers the policy with the permissions of `web` in the backoffice, those of a role above included', function (): void {
    $order = ProductionOrder::factory()->create();
    $user = BackofficeBrowser::signIn($order, 'select');
    $policy = resolve(MesModelPolicy::class);
    Auth::shouldUse('admin');

    expect($policy->release($user, $order))->toBeFalse();

    Unattended::run(static function () use ($user, $order): void {
        $name = PermissionName::forModel($order, 'release');
        Permission::findOrCreate($name, 'api');
        $above = Role::findOrCreate('head_of_production', 'web')->givePermissionTo(Permission::findOrCreate($name, 'web'));
        $below = Role::findOrCreate('production_desk', 'web');
        $below->forceFill(['parent_id' => $above->getKey()])->save();
        $user->assignRole($below);
    });
    $user = $user->fresh();
    Auth::shouldUse('admin');

    expect($policy->release($user, $order))->toBeTrue()
        ->and($policy->cancel($user, $order))->toBeFalse();

    Auth::shouldUse('api');

    expect($policy->release($user, $order))->toBeFalse();
});

it('offers the release of an order to who holds its permission', function (): void {
    $order = ProductionOrder::factory()->create();
    $user = BackofficeBrowser::signIn($order, 'select', 'update');

    Livewire::test(EditProductionOrder::class, ['record' => $order->getKey()])->assertSuccessful()->assertActionHidden('release');
    BackofficeBrowser::grant($user, PermissionName::forModel($order, 'release'));
    Livewire::test(EditProductionOrder::class, ['record' => $order->getKey()])->assertSuccessful()->assertActionVisible('release');
});

it('offers the import of a machine profile to who may create one', function (): void {
    $user = BackofficeBrowser::signIn(new MachineProfile, 'select', 'update');

    Livewire::test(ListMachineProfiles::class)->assertSuccessful()->assertActionHidden('import');
    BackofficeBrowser::grant($user, PermissionName::forClass(MachineProfile::class, 'insert'));
    Livewire::test(ListMachineProfiles::class)->assertSuccessful()->assertActionVisible('import');
});

it('asks the creation of the device too where the signal comes from one that is not configured', function (): void {
    $unmapped_signal = UnmappedSignal::factory()->create(['signal_key' => 'parts']);
    $user = BackofficeBrowser::signIn($unmapped_signal, 'select', 'update');

    foreach ([MachineSignal::class, MachineDevice::class] as $model) {
        Livewire::test(ListUnmappedSignals::class)->loadTable()->assertTableActionHidden('map', $unmapped_signal);
        BackofficeBrowser::grant($user, PermissionName::forClass($model, 'insert'));
    }

    Livewire::test(ListUnmappedSignals::class)->loadTable()->assertTableActionVisible('map', $unmapped_signal);
});

it('knows which devices are configured with the queries of one row', function (): void {
    $queries = static function (): int {
        $user = BackofficeBrowser::signIn(new UnmappedSignal, 'select', 'update');
        BackofficeBrowser::grant($user, PermissionName::forClass(MachineSignal::class, 'insert'));
        Livewire::test(ListUnmappedSignals::class)->loadTable();
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListUnmappedSignals::class)->loadTable();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $source = MachineSource::factory()->create();
    UnmappedSignal::factory()->create(['source_id' => $source->id]);
    $of_one = $queries();
    Unattended::run(static fn () => UnmappedSignal::factory()->count(4)->create(['source_id' => $source->id]));

    expect($queries())->toBe($of_one);
});

it('offers the assignment of a measurement to who may update it and write the measurements of the checks', function (): void {
    $measurement = UnattributedMeasurement::factory()->create();
    $user = BackofficeBrowser::signIn($measurement, 'select');
    BackofficeBrowser::grant($user, PermissionName::forClass(MachineSignal::class, 'insert'));

    foreach ([[UnattributedMeasurement::class, 'update'], [QualityCheckMeasurement::class, 'insert']] as [$model, $operation]) {
        Livewire::test(ListUnattributedMeasurements::class)->loadTable()->assertTableActionHidden('assign', $measurement);
        BackofficeBrowser::grant($user, PermissionName::forClass($model, $operation));
    }

    Livewire::test(ListUnattributedMeasurements::class)->loadTable()->assertTableActionVisible('assign', $measurement);
});

it('offers the mapping of a signal of a configured device to who may create a machine signal', function (): void {
    $device = MachineDevice::factory()->create();
    $unmapped_signal = UnmappedSignal::factory()->create(['signal_key' => 'parts', 'source_id' => $device->source_id, 'device_external_id' => $device->external_id]);
    $user = BackofficeBrowser::signIn($unmapped_signal, 'select', 'update');

    Livewire::test(ListUnmappedSignals::class)->loadTable()->assertTableActionHidden('map', $unmapped_signal);
    BackofficeBrowser::grant($user, PermissionName::forClass(MachineSignal::class, 'insert'));
    Livewire::test(ListUnmappedSignals::class)->loadTable()->assertTableActionVisible('map', $unmapped_signal);
});

it('shows the production figures to who may read all they count', function (): void {
    $user = BackofficeBrowser::signIn(new MachineProfile, 'select');

    foreach ([ProductionOrder::class, NonConformance::class] as $model) {
        expect(ProductionDashboardWidget::canView())->toBeFalse();
        BackofficeBrowser::grant($user, PermissionName::forClass($model, 'select'));
    }

    expect(ProductionDashboardWidget::canView())->toBeTrue();
});
