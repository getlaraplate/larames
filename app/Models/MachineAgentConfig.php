<?php

declare(strict_types=1);

namespace Laraplate\MES\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\Core\Contracts\RestrictsCrudWrites;
use Laraplate\Core\Models\Concerns\DeniesGenericCrudWrites;
use Laraplate\Core\Models\User;
use Laraplate\ERP\Concerns\BelongsToCompany;
use Laraplate\MES\Database\Factories\MachineAgentConfigFactory;
use Override;
use stdClass;

/**
 * One version of the `laraplate-edge-config/1` document of a machine source. The document is stored as the same JSON
 * value it was published with (not the same bytes: MySQL reorders keys and keeps the last of duplicate keys) and never
 * interpreted beyond its structure; its `version` field always equals the stored version. It is cast as a
 * JSON tree (`stdClass`), so an empty object and an object with numeric keys are served back as objects, not lists.
 *
 * Written only by {@see \Laraplate\MES\Machine\MachineAgentConfigService}, which numbers the versions and validates
 * the structure: the generic CRUD refuses every write, and the `select` permission the machine agents hold reads
 * only their own source's versions through the ACL the MES seeder gives their role.
 *
 * @property int $id
 * @property int $company_id
 * @property int $source_id
 * @property int $version
 * @property stdClass $document
 * @property ?int $created_by
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property ?\Illuminate\Support\Carbon $updated_at
 */
final class MachineAgentConfig extends Model implements RestrictsCrudWrites
{
    /** @use HasFactory<MachineAgentConfigFactory> */
    use BelongsToCompany, DeniesGenericCrudWrites, HasFactory;

    /**
     * @var string
     */
    #[Override]
    protected $table = 'mes_machine_agent_configs';

    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'company_id',
        'source_id',
        'version',
        'document',
        'created_by',
    ];

    /**
     * @return BelongsTo<MachineSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(MachineSource::class, 'source_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return Factory<MachineAgentConfig>
     */
    protected static function newFactory(): Factory
    {
        return MachineAgentConfigFactory::new();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'document' => 'object',
            'created_by' => 'integer',
        ];
    }
}
