<?php

declare(strict_types=1);

namespace Laraplate\MES\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\MES\Database\Factories\Concerns\UsesDefaultCompany;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Models\MachineCount;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineSignal;
use Override;

/**
 * @extends Factory<MachineCount>
 */
final class MachineCountFactory extends Factory
{
    use UsesDefaultCompany;

    /**
     * @var class-string<MachineCount>
     */
    protected $model = MachineCount::class;

    /**
     * @return array<model-property<MachineCount>, mixed>
     */
    #[Override]
    public function definition(): array
    {
        $device = MachineDevice::factory()->create();
        $signal = MachineSignal::factory()->create(['device_id' => $device->id, 'role' => SignalRole::GoodCount->value, 'config' => ['mode' => 'cumulative']]);

        return [
            'company_id' => $device->company_id,
            'signal_id' => $signal->id,
            'device_id' => $device->id,
            'work_center_id' => $device->work_center_id,
            'production_order_operation_id' => null,
            'ts' => now(),
            'good' => 0,
            'scrap' => 0,
            'total' => 0,
            'raw_value' => 0,
        ];
    }
}
