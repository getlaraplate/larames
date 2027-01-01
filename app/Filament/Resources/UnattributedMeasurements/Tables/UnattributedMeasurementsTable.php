<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\UnattributedMeasurements\Tables;

use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\MES\Models\QualityCheck;
use Laraplate\MES\Models\QualityCheckMeasurement;
use Laraplate\MES\Models\QualityPlanCharacteristic;
use Laraplate\MES\Models\UnattributedMeasurement;
use Laraplate\MES\Services\UnattributedMeasurementAssigner;

final class UnattributedMeasurementsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['signal.characteristic', 'signal.device.workCenter']))
            ->defaultSort('ts', 'desc')
            ->columns([
                TextColumn::make('signal.key')->searchable()->sortable(),
                TextColumn::make('signal.characteristic.characteristic'),
                TextColumn::make('workCenterName')->label(__('mes.fields.work_center'))->state(static fn (UnattributedMeasurement $record): ?string => $record->signal?->device?->workCenter?->name),
                TextColumn::make('production_order_operation_id')->placeholder('-')->sortable(),
                TextColumn::make('value')->numeric(decimalPlaces: 4),
                TextColumn::make('serial')->placeholder('-')->searchable(),
                TextColumn::make('ts')->dateTime()->sortable(),
                TextColumn::make('assigned_at')->dateTime()->placeholder('-')->sortable(),
            ])
            ->filters([
                TernaryFilter::make('assigned')
                    ->queries(
                        true: static fn (Builder $query): Builder => $query->whereNotNull('assigned_at'),
                        false: static fn (Builder $query): Builder => $query->whereNull('assigned_at'),
                    ),
            ])
            ->recordActions([
                Action::make('assign')
                    ->label(__('mes.actions.assign'))
                    ->icon(Heroicon::OutlinedLink)
                    ->visible(static fn (UnattributedMeasurement $record): bool => $record->assigned_at === null && $record->signal?->quality_plan_characteristic_id !== null && self::canAssign($record))
                    ->schema([
                        Select::make('quality_check_id')
                            ->options(static fn (UnattributedMeasurement $record): array => self::checkOptions($record))
                            ->searchable()
                            ->required(),
                    ])
                    ->action(static function (UnattributedMeasurement $record, array $data): void {
                        $check = QualityCheck::query()->whereKey($data['quality_check_id'])->firstOrFail();

                        try {
                            resolve(UnattributedMeasurementAssigner::class)->assign($record, $check);
                        } catch (DomainException $domain_exception) {
                            Notification::make()->title($domain_exception->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('mes.messages.measurementAssigned'))->success()->send();
                    }),
            ]);
    }

    /**
     * The checks that can take the measurement: same company, and a plan that holds the characteristic of its signal.
     *
     * @return array<int, string>
     */
    private static function checkOptions(UnattributedMeasurement $record): array
    {
        $characteristic_id = $record->signal?->quality_plan_characteristic_id;

        if ($characteristic_id === null) {
            return [];
        }

        return QualityCheck::query()
            ->where('company_id', $record->company_id)
            ->whereIn('quality_plan_id', QualityPlanCharacteristic::query()->whereKey($characteristic_id)->select('quality_plan_id'))
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->mapWithKeys(static fn (QualityCheck $check): array => [$check->id => "#{$check->id} {$check->name} ({$check->status->value})"])
            ->all();
    }

    private static function canAssign(UnattributedMeasurement $record): bool
    {
        return PanelAbilities::may(ActionEnum::Update, $record)
            && PanelAbilities::may(ActionEnum::Insert, QualityCheckMeasurement::class);
    }
}
