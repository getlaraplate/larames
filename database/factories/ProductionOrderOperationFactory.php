<?php

declare(strict_types=1);

namespace Laraplate\MES\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\MES\Enums\ProductionOrderOperationStatus;
use Laraplate\MES\Models\ProductionOrder;
use Laraplate\MES\Models\ProductionOrderOperation;
use Laraplate\MES\Models\WorkCenter;
use Override;

/**
 * @extends Factory<ProductionOrderOperation>
 */
final class ProductionOrderOperationFactory extends Factory
{
    /**
     * @var class-string<ProductionOrderOperation>
     */
    protected $model = ProductionOrderOperation::class;

    /**
     * @return array<model-property<ProductionOrderOperation>, mixed>
     */
    #[Override]
    public function definition(): array
    {
        return [
            'production_order_id' => ProductionOrder::factory(),
            'routing_operation_id' => null,
            'work_center_id' => WorkCenter::factory(),
            'sequence' => fake()->numberBetween(1, 20),
            'description' => fake()->sentence(3),
            'status' => ProductionOrderOperationStatus::Planned->value,
            'setup_time_minutes' => fake()->numberBetween(0, 30),
            'cycle_time_minutes' => fake()->randomFloat(4, 0.5, 10),
            'is_parallel' => false,
        ];
    }

    /**
     * In-progress operation state.
     */
    public function inProgress(): static
    {
        return $this->state([
            'status' => ProductionOrderOperationStatus::InProgress->value,
            'actual_start_at' => now(),
        ]);
    }
}
