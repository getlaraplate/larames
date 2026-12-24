<?php

declare(strict_types=1);

namespace Laraplate\MES\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\ERP\Models\Item;
use Laraplate\MES\Database\Factories\NonConformanceFactory;
use Laraplate\MES\Enums\NonConformanceDisposition;
use Laraplate\MES\Enums\NonConformanceStatus;
use Override;

/**
 * @property int $id
 * @property int $company_id
 * @property int $production_order_id
 * @property int|null $quality_check_id
 * @property int $item_id
 * @property int|null $rework_production_order_id
 * @property NonConformanceStatus $status
 * @property string $quantity
 * @property string $description
 * @property NonConformanceDisposition|null $disposition
 * @property \Carbon\CarbonImmutable|null $resolved_at
 * @property \Carbon\CarbonImmutable|null $created_at
 * @property \Carbon\CarbonImmutable|null $updated_at
 */
final class NonConformance extends Model
{
    use HasFactory;

    /**
     * @var string
     */
    #[Override]
    protected $table = 'mes_non_conformances';

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'company_id',
        'production_order_id',
        'quality_check_id',
        'item_id',
        'rework_production_order_id',
        'status',
        'disposition',
        'quantity',
        'description',
        'resolved_at',
    ];

    /**
     * @return BelongsTo<ProductionOrder, $this>
     */
    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    /**
     * @return BelongsTo<QualityCheck, $this>
     */
    public function qualityCheck(): BelongsTo
    {
        return $this->belongsTo(QualityCheck::class);
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * The rework production order created when the disposition is rework.
     *
     * @return BelongsTo<ProductionOrder, $this>
     */
    public function reworkOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'rework_production_order_id');
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return Factory<NonConformance>
     */
    protected static function newFactory(): Factory
    {
        return NonConformanceFactory::new();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'status' => NonConformanceStatus::class,
            'disposition' => NonConformanceDisposition::class,
            'quantity' => 'decimal:4',
            'resolved_at' => 'datetime',
        ];
    }
}
