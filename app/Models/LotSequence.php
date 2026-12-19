<?php

declare(strict_types=1);

namespace Laraplate\MES\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\MES\Enums\MESTables;
use Override;

/**
 * Last lot sequence number issued per company and day; incremented under a row lock.
 *
 * @property int $id
 * @property int $company_id
 * @property string $day
 * @property int $last_number
 * @property \Carbon\CarbonImmutable|null $created_at
 * @property \Carbon\CarbonImmutable|null $updated_at
 */
final class LotSequence extends Model
{
    /**
     * @var string
     */
    #[Override]
    protected $table = MESTables::LotSequences->value;

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'company_id',
        'day',
        'last_number',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'last_number' => 'integer',
        ];
    }
}
