<?php

declare(strict_types=1);

namespace Laraplate\MES\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Laraplate\ERP\Models\Company;
use Laraplate\ERP\Models\Item;
use Laraplate\MES\Models\Bom;
use Override;

/**
 * @extends Factory<Bom>
 */
final class BomFactory extends Factory
{
    /**
     * @var class-string<Bom>
     */
    protected $model = Bom::class;

    /**
     * @return array<model-property<Bom>, mixed>
     */
    #[Override]
    public function definition(): array
    {
        $company_id = Company::query()->withoutGlobalScopes()->first()?->id
            ?? Company::query()->withoutGlobalScopes()->create([
                'slug' => Str::limit(fake()->unique()->slug(), 64, ''),
                'name' => fake()->company(),
                'fiscal_country' => 'IT',
                'default_currency' => 'EUR',
            ])->id;

        return [
            'company_id' => $company_id,
            'item_id' => Item::query()->withoutGlobalScopes()->create([
                'company_id' => $company_id,
                'name' => fake()->words(3, true),
                'sku' => mb_strtoupper(fake()->unique()->bothify('SKU-####')),
                'uom' => 'pcs',
                'costing_method' => 'fifo',
            ])->id,
            'version' => 'v' . fake()->numberBetween(1, 9),
            'valid_from' => now()->subDay()->toDateString(),
            'valid_to' => null,
            'is_active' => true,
        ];
    }

    /**
     * Inactive BOM state.
     */
    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
