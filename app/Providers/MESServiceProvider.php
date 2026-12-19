<?php

declare(strict_types=1);

namespace Laraplate\MES\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Laraplate\Core\Exceptions\ConfigurationException;
use Laraplate\Core\Overrides\ModuleServiceProvider;
use Laraplate\Core\Services\Crud\DomainActionRegistry;
use Laraplate\ERP\Events\SalesOrderConfirmed;
use Laraplate\MES\Console\MachineOpenStopsCommand;
use Laraplate\MES\Console\MachineRollupCommand;
use Laraplate\MES\Console\MachineWatchdogCommand;
use Laraplate\MES\Console\MaterializeKpisCommand;
use Laraplate\MES\Console\PruneProcessValuesCommand;
use Laraplate\MES\Contracts\ProductionCostReader;
use Laraplate\MES\Contracts\StockMovementRecorder;
use Laraplate\MES\Contracts\StockReader;
use Laraplate\MES\Events\CapacityOverloadDetected;
use Laraplate\MES\Events\MachineIncidentRecorded;
use Laraplate\MES\Events\MachineStateObserved;
use Laraplate\MES\Events\MaterialShortageDetected;
use Laraplate\MES\Events\OperationCompleted;
use Laraplate\MES\Events\OperationTargetReached;
use Laraplate\MES\Events\OutOfToleranceMeasured;
use Laraplate\MES\Events\PartsCounted;
use Laraplate\MES\Events\ProbeMeasured;
use Laraplate\MES\Events\ProcessValuesSampled;
use Laraplate\MES\Events\ProductionOrderCancelled;
use Laraplate\MES\Events\ProductionOrderCompleted;
use Laraplate\MES\Events\ProductionOrderReleased;
use Laraplate\MES\Listeners\CreateProductionOrdersForSalesOrder;
use Laraplate\MES\Listeners\MachineStateRecorder;
use Laraplate\MES\Listeners\NotifyCapacityOverload;
use Laraplate\MES\Listeners\NotifyMachineIncident;
use Laraplate\MES\Listeners\NotifyMaterialShortage;
use Laraplate\MES\Listeners\NotifyOperationTargetReached;
use Laraplate\MES\Listeners\NotifyOutOfTolerance;
use Laraplate\MES\Listeners\PartsCountRecorder;
use Laraplate\MES\Listeners\ProbeMeasurementRecorder;
use Laraplate\MES\Listeners\ProcessValueRecorder;
use Laraplate\MES\Listeners\ReleaseComponentsAfterCompletion;
use Laraplate\MES\Listeners\ReleaseComponentsForProductionOrder;
use Laraplate\MES\Listeners\ReserveComponentsForProductionOrder;
use Laraplate\MES\Listeners\SummarizeOperationProcessValues;
use Laraplate\MES\Machine\Mqtt\MachineMessageSubscriber;
use Laraplate\MES\Machine\Mqtt\MqttIngest;
use Laraplate\MES\Machine\Mqtt\MqttMessageHandler;
use Laraplate\MES\Machine\Mqtt\MqttMessageRouter;
use Laraplate\MES\Machine\Mqtt\PhpMqttSubscriber;
use Laraplate\MES\Machine\Normalizers\CanonicalNormalizer;
use Laraplate\MES\Machine\Normalizers\MappedJsonNormalizer;
use Laraplate\MES\Machine\Normalizers\NormalizerRegistry;
use Laraplate\MES\Machine\Process\ProcessValueStore;
use Laraplate\MES\Machine\Process\RelationalProcessValueStore;
use Laraplate\MES\Machine\Sparkplug\SparkplugBNormalizer;
use Laraplate\MES\Models\Bom;
use Laraplate\MES\Models\Downtime;
use Laraplate\MES\Models\LotNumber;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineMessage;
use Laraplate\MES\Models\MachineProfile;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Models\NonConformance;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\QualityCheck;
use Laraplate\MES\Models\WorkCenter;
use Laraplate\MES\Observers\MachineConfigurationObserver;
use Laraplate\MES\Policies\MesModelPolicy;
use Laraplate\MES\Services\DomainActions\MesDomainActionRegistrar;
use Laraplate\MES\Services\ErpProductionCostReader;
use Laraplate\MES\Services\ErpStockMovementRecorder;
use Laraplate\MES\Services\ErpStockReader;
use Nwidart\Modules\Facades\Module;
use Override;
use RuntimeException;

/**
 * @property \Illuminate\Foundation\Application $app
 */
final class MESServiceProvider extends ModuleServiceProvider
{
    #[Override]
    protected string $name = 'MES';

    #[Override]
    protected string $nameLower = 'mes';

    #[Override]
    public function register(): void
    {
        throw_unless(Module::find('ERP'), ConfigurationException::class, 'ERP is required and must be enabled');

        parent::register();

        // MES depends on ERP → registers the concrete ERP implementations here.
        // The ERP module has no knowledge of MES (dependency flows one way only).
        $this->app->singleton(
            StockMovementRecorder::class,
            ErpStockMovementRecorder::class,
        );

        $this->app->bind(ProcessValueStore::class, static fn (Application $app): ProcessValueStore => match (config()->string('mes.machine.process_store')) {
            'database' => $app->make(RelationalProcessValueStore::class),
            default => throw new RuntimeException(sprintf('Unknown process value store [%s]. Known stores: database.', config()->string('mes.machine.process_store'))),
        });
        $this->app->bind(MachineMessageSubscriber::class, PhpMqttSubscriber::class);
        $this->app->singleton(MqttMessageRouter::class);
        $this->app->bind(MqttMessageHandler::class, MqttIngest::class);

        $this->app->singleton(NormalizerRegistry::class, static function (): NormalizerRegistry {
            $registry = new NormalizerRegistry();
            $registry->register(new CanonicalNormalizer());
            $registry->register(new MappedJsonNormalizer());
            $registry->register(resolve(SparkplugBNormalizer::class));

            return $registry;
        });

        $this->app->singleton(
            ProductionCostReader::class,
            ErpProductionCostReader::class,
        );

        $this->app->singleton(
            StockReader::class,
            ErpStockReader::class,
        );
    }

    #[Override]
    public function boot(): void
    {
        parent::boot();

        foreach ($this->policyModels() as $model) {
            Gate::policy($model, MesModelPolicy::class);
        }

        // The throttle runs before the source is authenticated, so it counts by the token, which belongs to one source.
        MachineDevice::observe(MachineConfigurationObserver::class);
        MachineSignal::observe(MachineConfigurationObserver::class);

        RateLimiter::for('mes-machine-ingest', static fn (Request $request): Limit => Limit::perMinute(config()->integer('mes.machine.rate_limit_per_minute'))
            ->by(self::machineIngestLimiterKey($request)));
        RateLimiter::for('mes-machine-agent-config', static fn (Request $request): Limit => Limit::perMinute(config()->integer('mes.machine.config_rate_limit_per_minute'))
            ->by(self::machineIngestLimiterKey($request)));

        resolve(MesDomainActionRegistrar::class)->register(resolve(DomainActionRegistry::class));

        Event::listen(SalesOrderConfirmed::class, CreateProductionOrdersForSalesOrder::class);
        Event::listen(ProductionOrderReleased::class, ReserveComponentsForProductionOrder::class);
        Event::listen(ProductionOrderCancelled::class, ReleaseComponentsForProductionOrder::class);
        Event::listen(ProductionOrderCompleted::class, ReleaseComponentsAfterCompletion::class);
        Event::listen(MaterialShortageDetected::class, NotifyMaterialShortage::class);
        Event::listen(CapacityOverloadDetected::class, NotifyCapacityOverload::class);
        Event::listen(MachineIncidentRecorded::class, NotifyMachineIncident::class);
        Event::listen(MachineStateObserved::class, MachineStateRecorder::class);
        Event::listen(PartsCounted::class, PartsCountRecorder::class);
        Event::listen(OperationTargetReached::class, NotifyOperationTargetReached::class);
        Event::listen(ProbeMeasured::class, ProbeMeasurementRecorder::class);
        Event::listen(ProcessValuesSampled::class, ProcessValueRecorder::class);
        Event::listen(OperationCompleted::class, SummarizeOperationProcessValues::class);
        Event::listen(OutOfToleranceMeasured::class, NotifyOutOfTolerance::class);
    }

    #[Override]
    protected function registerCommandSchedules(): void
    {
        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)
                ->command(MaterializeKpisCommand::class)
                ->hourly()
                ->withoutOverlapping()
                ->onOneServer();

            $this->app->make(Schedule::class)
                ->command(MachineWatchdogCommand::class)
                ->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();

            $this->app->make(Schedule::class)
                ->command(MachineOpenStopsCommand::class)
                ->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();

            $this->app->make(Schedule::class)
                ->command(MachineRollupCommand::class)
                ->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();

            $this->app->make(Schedule::class)
                ->command(PruneProcessValuesCommand::class)
                ->daily()
                ->onOneServer();

            $this->app->make(Schedule::class)
                ->command('model:prune', ['--model' => [MachineMessage::class]])
                ->daily()
                ->onOneServer();
        });
    }

    /**
     * One budget per service account, whichever of its tokens the agent sends: for the ingest, and another for the
     * configuration routes. The routes resolve the source before the limiter runs, so the user is always the
     * authenticated account there.
     */
    private static function machineIngestLimiterKey(Request $request): string
    {
        $user_id = $request->user()?->getAuthIdentifier();

        return 'user:' . (is_int($user_id) || is_string($user_id) ? $user_id : '');
    }

    /**
     * MES models that expose domain actions through {@see MesModelPolicy}.
     *
     * @return list<class-string<\Illuminate\Database\Eloquent\Model>>
     */
    private function policyModels(): array
    {
        return [
            Bom::class,
            ProductionOrder::class,
            ProductionOrderOperation::class,
            QualityCheck::class,
            NonConformance::class,
            Downtime::class,
            LotNumber::class,
            WorkCenter::class,
            MachineMessage::class,
            MachineSource::class,
            MachineDevice::class,
            MachineProfile::class,
        ];
    }
}
