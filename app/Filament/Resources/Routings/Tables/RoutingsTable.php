<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\Routings\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;

final class RoutingsTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $default_columns): void {
                $default_columns->unshift(...[
                    TextColumn::make('item.name')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('version')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('valid_from')
                        ->date()
                        ->sortable(),
                    TextColumn::make('valid_to')
                        ->date()
                        ->sortable(),
                ]);
            },
        );
    }
}
