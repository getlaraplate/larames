<?php

declare(strict_types=1);

namespace Laraplate\MES\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\MES\Database\Factories\LotLineageFactory;
use Override;

/**
 * @property int $id
 * @property int $parent_lot_id
 * @property int $child_lot_id
 * @property int|null $production_order_id
 * @property numeric-string|null $quantity
 * @property \Carbon\CarbonImmutable|null $created_at
 * @property \Carbon\CarbonImmutable|null $updated_at
 */
final class LotLineage extends Model implements IsPartOfParent
{
    use HasFactory;

    /**
     * @var string
     */
    #[Override]
    protected $table = 'mes_lot_lineages';

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'parent_lot_id',
        'child_lot_id',
        'production_order_id',
        'quantity',
    ];

    /**
     * The consumed (input) lot.
     *
     * @return BelongsTo<LotNumber, $this>
     */
    public function parentLot(): BelongsTo
    {
        return $this->belongsTo(LotNumber::class, 'parent_lot_id');
    }

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'childLot';
    }

    /**
     * The produced (output) lot.
     *
     * @return BelongsTo<LotNumber, $this>
     */
    public function childLot(): BelongsTo
    {
        return $this->belongsTo(LotNumber::class, 'child_lot_id');
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return Factory<LotLineage>
     */
    protected static function newFactory(): Factory
    {
        return LotLineageFactory::new();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
        ];
    }
}
