<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\WorkCenters\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;
use Laraplate\MES\Data\WorkCenterKpis;
use Laraplate\MES\Models\WorkCenter;
use Laraplate\MES\Services\WorkCenterKpiStore;

final class WorkCentersTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $default_columns): void {
                $default_columns->unshift(...[
                    TextColumn::make('code')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('name')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('type')
                        ->badge()
                        ->sortable(),
                    TextColumn::make('capacity_per_hour')
                        ->numeric(decimalPlaces: 4)
                        ->sortable(),
                    TextColumn::make('capacity_uom')
                        ->toggleable(),
                    TextColumn::make('oee_today')
                        ->state(static fn (WorkCenter $record): ?string => ($kpis = resolve(WorkCenterKpiStore::class)->get($record->id, now())) instanceof WorkCenterKpis
                            ? number_format($kpis->oee * 100, 1) . '%' . ($kpis->incomplete_data ? ' (incomplete)' : '')
                            : null)
                        ->placeholder('-')
                        ->toggleable(),
                ]);
            },
        );
    }
}
