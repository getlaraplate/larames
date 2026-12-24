<?php

declare(strict_types=1);

namespace Laraplate\MES\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\MES\Database\Factories\Concerns\UsesDefaultCompany;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineSignal;
use Override;

/**
 * @extends Factory<MachineSignal>
 */
final class MachineSignalFactory extends Factory
{
    use UsesDefaultCompany;

    /**
     * @var class-string<MachineSignal>
     */
    protected $model = MachineSignal::class;

    /**
     * @return array<model-property<MachineSignal>, mixed>
     */
    #[Override]
    public function definition(): array
    {
        return [
            'company_id' => $this->defaultCompanyId(),
            'device_id' => MachineDevice::factory(),
            'key' => mb_strtolower(fake()->unique()->bothify('sig_####')),
            'role' => SignalRole::GoodCount->value,
            'data_type' => 'number',
            'config' => ['mode' => 'delta'],
        ];
    }
}
