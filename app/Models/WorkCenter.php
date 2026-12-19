<?php

declare(strict_types=1);

namespace Laraplate\MES\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Laraplate\Core\Contracts\IActivatableModel;
use Laraplate\Core\Models\Concerns\HasActivation;
use Laraplate\Core\Overrides\Model;
use Laraplate\ERP\Concerns\BelongsToCompany;
use Laraplate\ERP\Enums\ERPTables;
use Laraplate\MES\Database\Factories\WorkCenterFactory;
use Laraplate\MES\Enums\MachineState;
use Laraplate\MES\Enums\MESTables;
use Laraplate\MES\Enums\WorkCenterType;
use Override;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property WorkCenterType $type
 * @property numeric-string $capacity_per_hour
 * @property string $capacity_uom
 * @property bool $is_active
 * @property int $micro_stop_threshold_seconds
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 * @property array<array-key, mixed>|null $downtime_states
 */
final class WorkCenter extends Model implements IActivatableModel
{
    use BelongsToCompany, HasActivation;

    /**
     * @var string
     */
    #[Override]
    protected $table = 'mes_work_centers';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'type',
        'capacity_per_hour',
        'capacity_uom',
        'is_active',
        'micro_stop_threshold_seconds',
        'downtime_states',
    ];

    /**
     * Mirrors the column defaults, so a new instance reads them before it is saved.
     *
     * @var array<string, mixed>
     */
    #[Override]
    protected $attributes = [
        'micro_stop_threshold_seconds' => 60,
        'downtime_states' => '["fault","stopped","setup","maintenance"]',
    ];

    /**
     * Validation rules for create and update operations.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Override]
    public function getRules(): array
    {
        $rules = parent::getRules();
        $code_unique = $this->codeUniqueRule();

        $rules['create'] = array_merge($rules['create'], [
            'company_id' => ['required', 'integer', 'exists:' . ERPTables::Companies->value . ',id'],
            'code' => ['required', 'string', 'max:32', ...$code_unique],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', WorkCenterType::validationRule()],
            'capacity_per_hour' => ['required', 'numeric', 'min:0'],
            'capacity_uom' => ['required', 'string', 'max:16'],
            'is_active' => ['sometimes', 'boolean'],
            'micro_stop_threshold_seconds' => ['sometimes', 'integer', 'min:0'],
            'downtime_states' => ['sometimes', 'nullable', 'array'],
            'downtime_states.*' => ['string', Rule::in(MachineState::values())],
        ]);

        $rules['update'] = array_merge($rules['update'], [
            'code' => ['sometimes', 'string', 'max:32', ...$code_unique],
            'name' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'string', WorkCenterType::validationRule()],
            'capacity_per_hour' => ['sometimes', 'numeric', 'min:0'],
            'capacity_uom' => ['sometimes', 'string', 'max:16'],
            'is_active' => ['sometimes', 'boolean'],
            'micro_stop_threshold_seconds' => ['sometimes', 'integer', 'min:0'],
            'downtime_states' => ['sometimes', 'nullable', 'array'],
            'downtime_states.*' => ['string', Rule::in(MachineState::values())],
        ]);

        return $rules;
    }

    /**
     * Calendar availability slots associated with this work center.
     *
     * @return HasMany<WorkCenterCalendar, $this>
     */
    public function calendar(): HasMany
    {
        return $this->hasMany(WorkCenterCalendar::class);
    }

    /**
     * Whether a stop in this state, lasting longer than the micro-stop threshold, is a downtime.
     * A work center stored without a list uses the default four states.
     */
    public function isDowntimeState(MachineState $state): bool
    {
        if (in_array($state, [MachineState::Offline, MachineState::Running], true)) {
            return false;
        }

        $states = is_array($this->downtime_states) && $this->downtime_states !== [] ? $this->downtime_states : ['fault', 'stopped', 'setup', 'maintenance'];

        return in_array($state->value, $states, true);
    }

    /**
     * Create a new factory instance for the model.
     *
     * @return Factory<WorkCenter>
     */
    protected static function newFactory(): Factory
    {
        return WorkCenterFactory::new();
    }

    /**
     * Scope to filter only active work centers.
     *
     * @param  Builder<WorkCenter>  $query
     * @return Builder<WorkCenter>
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
            'type' => WorkCenterType::class,
            'is_active' => 'boolean',
            'capacity_per_hour' => 'decimal:4',
            'micro_stop_threshold_seconds' => 'integer',
            'downtime_states' => 'array',
        ];
    }

    /**
     * The code is unique per company (index `mes_work_centers_company_code_UN`, soft-deleted rows
     * included), ignoring the record itself on update. Without a company yet (the generic CRUD
     * builds its request rules on an empty model) the rule is left to the save-time validation,
     * which runs once the company is known.
     *
     * @return list<Unique>
     */
    private function codeUniqueRule(): array
    {
        // Read through getAttribute(): the rule is built before the company is set on a new record.
        if ($this->getAttribute('company_id') === null) {
            return [];
        }

        return [
            Rule::unique(MESTables::WorkCenters->value, 'code')
                ->where('company_id', $this->company_id)
                ->ignore($this->getKey()),
        ];
    }
}
