<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\QualityPlans\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;

final class QualityPlansTable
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
                    TextColumn::make('name')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('routingOperation.description')
                        ->label(__('mes.fields.routing_operation'))
                        ->placeholder(__('mes.help.final'))
                        ->toggleable(),
                    TextColumn::make('version')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('valid_from')
                        ->date()
                        ->sortable(),
                ]);
            },
        );
    }
}
