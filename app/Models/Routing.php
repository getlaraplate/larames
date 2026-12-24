<?php

declare(strict_types=1);

namespace Laraplate\MES\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laraplate\Core\Contracts\IActivatableModel;
use Laraplate\Core\Models\Concerns\HasActivation;
use Laraplate\Core\Overrides\Model;
use Laraplate\ERP\Concerns\BelongsToCompany;
use Laraplate\ERP\Enums\ERPTables;
use Laraplate\ERP\Models\Item;
use Laraplate\MES\Database\Factories\RoutingFactory;
use Override;

/**
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property string $version
 * @property \Carbon\CarbonImmutable $valid_from
 * @property \Carbon\CarbonImmutable|null $valid_to
 * @property bool $is_active
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 */
final class Routing extends Model implements IActivatableModel
{
    use BelongsToCompany, HasActivation;

    /**
     * @var string
     */
    #[Override]
    protected $table = 'mes_routings';

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'company_id',
        'item_id',
        'version',
        'valid_from',
        'valid_to',
        'is_active',
    ];

    /**
     * Validation rules for create and update operations.
     *
     * @return array<string, array<string, list<string>>>
     */
    #[Override]
    public function getRules(): array
    {
        $rules = parent::getRules();

        $rules['create'] = array_merge($rules['create'], [
            'company_id' => ['required', 'integer', 'exists:' . ERPTables::Companies->value . ',id'],
            'item_id' => ['required', 'integer', 'exists:' . ERPTables::Items->value . ',id'],
            'version' => ['required', 'string', 'max:32'],
            'valid_from' => ['required', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $rules['update'] = array_merge($rules['update'], [
            'version' => ['sometimes', 'string', 'max:32'],
            'valid_from' => ['sometimes', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return $rules;
    }

    /**
     * The finished/semi-finished item this routing produces.
     *
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Operations belonging to this routing, ordered by sequence.
     *
     * @return HasMany<RoutingOperation, $this>
     */
    public function routingOperations(): HasMany
    {
        return $this->hasMany(RoutingOperation::class)->orderBy('sequence');
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return Factory<Routing>
     */
    protected static function newFactory(): Factory
    {
        return RoutingFactory::new();
    }

    /**
     * Scope to filter only active routings.
     *
     * @param  Builder<Routing>  $query
     * @return Builder<Routing>
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_to' => 'date',
            'is_active' => 'boolean',
        ];
    }
}
