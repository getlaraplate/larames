<?php

declare(strict_types=1);

namespace Laraplate\MES\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\MES\Database\Factories\Concerns\UsesDefaultCompany;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineSource;
use Laraplate\MES\Models\WorkCenter;
use Override;

/**
 * @extends Factory<MachineDevice>
 */
final class MachineDeviceFactory extends Factory
{
    use UsesDefaultCompany;

    /**
     * @var class-string<MachineDevice>
     */
    protected $model = MachineDevice::class;

    /**
     * @return array<model-property<MachineDevice>, mixed>
     */
    #[Override]
    public function definition(): array
    {
        return [
            'company_id' => $this->defaultCompanyId(),
            'source_id' => MachineSource::factory(),
            'external_id' => mb_strtolower(fake()->unique()->bothify('dev-####')),
            'work_center_id' => WorkCenter::factory(),
            'is_active' => true,
        ];
    }
}
