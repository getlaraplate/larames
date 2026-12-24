<?php

declare(strict_types=1);

namespace Laraplate\MES\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\MES\Database\Factories\Concerns\UsesDefaultCompany;
use Laraplate\MES\Enums\MachineIncidentType;
use Laraplate\MES\Models\MachineIncident;
use Laraplate\MES\Models\MachineSource;
use Override;

/**
 * @extends Factory<MachineIncident>
 */
final class MachineIncidentFactory extends Factory
{
    use UsesDefaultCompany;

    /**
     * @var class-string<MachineIncident>
     */
    protected $model = MachineIncident::class;

    /**
     * @return array<model-property<MachineIncident>, mixed>
     */
    #[Override]
    public function definition(): array
    {
        return [
            'company_id' => $this->defaultCompanyId(),
            'source_id' => MachineSource::factory(),
            'type' => MachineIncidentType::SeqGap->value,
            'detail' => [],
            'occurred_at' => now(),
        ];
    }
}
