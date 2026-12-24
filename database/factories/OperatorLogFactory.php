<?php

declare(strict_types=1);

namespace Laraplate\MES\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\MES\Enums\OperatorLogAction;
use Laraplate\MES\Models\OperatorLog;
use Laraplate\MES\Models\ProductionOrderOperation;
use Override;

/**
 * @extends Factory<OperatorLog>
 */
final class OperatorLogFactory extends Factory
{
    /**
     * @var class-string<OperatorLog>
     */
    protected $model = OperatorLog::class;

    /**
     * @return array<model-property<OperatorLog>, mixed>
     */
    #[Override]
    public function definition(): array
    {
        return [
            'user_id' => null,
            'production_order_operation_id' => ProductionOrderOperation::factory(),
            'shift_instance_id' => null,
            'action' => fake()->randomElement(OperatorLogAction::cases())->value,
            'logged_at' => now(),
        ];
    }
}
