<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\QualityChecks\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;

final class QualityChecksTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $default_columns): void {
                $default_columns->unshift(...[
                    TextColumn::make('productionOrder.number')
                        ->label(__('mes.fields.production_order'))
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('name')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('status')
                        ->badge()
                        ->sortable(),
                    TextColumn::make('checked_at')
                        ->dateTime()
                        ->sortable(),
                ]);
            },
        );
    }
}
