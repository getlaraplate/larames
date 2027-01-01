<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\UnmappedSignals\Tables;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\MES\Enums\SignalRole;
use Laraplate\MES\Machine\UnmappedSignalMapper;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineSignal;
use Laraplate\MES\Models\QualityPlanCharacteristic;
use Laraplate\MES\Models\UnmappedSignal;
use Laraplate\MES\Models\WorkCenter;

final class UnmappedSignalsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(self::withConfiguredDevice(...))
            ->defaultSort('last_seen_at', 'desc')
            ->columns([
                TextColumn::make('source.name')->sortable(),
                TextColumn::make('device_external_id')->searchable()->sortable(),
                TextColumn::make('signal_key')->searchable()->sortable(),
                TextColumn::make('last_value')->limit(40),
                TextColumn::make('last_seen_at')->dateTime()->sortable(),
                TextColumn::make('seen_count')->numeric()->sortable(),
            ])
            ->recordActions([
                Action::make('map')
                    ->label(__('mes.actions.map'))
                    ->icon(Heroicon::OutlinedLink)
                    ->visible(static fn (UnmappedSignal $record): bool => ! str_contains($record->signal_key, '#') && self::canMap($record))
                    ->schema([
                        Select::make('work_center_id')
                            ->label(__('mes.fields.work_center_for_new_device'))
                            ->options(static fn (): array => WorkCenter::query()->get()->pluck('name', 'id')->all())
                            ->searchable()
                            ->required(static fn (UnmappedSignal $record): bool => ! MachineDevice::query()->where('source_id', $record->source_id)->where('external_id', $record->device_external_id)->exists())
                            ->visible(static fn (UnmappedSignal $record): bool => ! MachineDevice::query()->where('source_id', $record->source_id)->where('external_id', $record->device_external_id)->exists()),
                        Select::make('role')
                            ->options(array_combine(SignalRole::values(), SignalRole::values()))
                            ->required(),
                        Select::make('data_type')
                            ->options(['number' => 'number', 'boolean' => 'boolean', 'string' => 'string'])
                            ->default('number')
                            ->required(),
                        TextInput::make('unit')->maxLength(16),
                        Textarea::make('config')
                            ->rows(4)
                            ->rule('json')
                            ->helperText(__('mes.help.signalConfigLikeForm'))
                            ->dehydrateStateUsing(static fn (mixed $state): mixed => is_string($state) && $state !== '' ? json_decode($state, true) : null),
                        Select::make('quality_plan_characteristic_id')
                            ->options(static fn (): array => QualityPlanCharacteristic::query()->get()->pluck('characteristic', 'id')->all())
                            ->searchable(),
                    ])
                    ->action(static function (UnmappedSignal $record, array $data): void {
                        try {
                            $signal = resolve(UnmappedSignalMapper::class)->map($record, $data);
                        } catch (ValidationException $validationException) {
                            Notification::make()->title(__('mes.messages.signalNotMapped'))->body(collect($validationException->errors())->flatten()->implode(' '))->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('mes.messages.signalMapped', ['key' => $signal->key]))->success()->send();
                    }),
            ]);
    }

    /**
     * Each row with the device its signal comes from, null while it is not configured: read with the list, not row by row.
     *
     * @param  Builder<UnmappedSignal>  $query
     * @return Builder<UnmappedSignal>
     */
    private static function withConfiguredDevice(Builder $query): Builder
    {
        $device = new MachineDevice;

        return $query->addSelect(['configured_device_id' => MachineDevice::query()
            ->select($device->qualifyColumn('id'))
            ->whereColumn($device->qualifyColumn('source_id'), $query->qualifyColumn('source_id'))
            ->whereColumn($device->qualifyColumn('external_id'), $query->qualifyColumn('device_external_id'))
            ->limit(1)]);
    }

    /**
     * Mapping creates the signal, and its device where that is not configured yet.
     */
    private static function canMap(UnmappedSignal $record): bool
    {
        return PanelAbilities::may(ActionEnum::Insert, MachineSignal::class)
            && ($record->getAttribute('configured_device_id') !== null || PanelAbilities::may(ActionEnum::Insert, MachineDevice::class));
    }
}
