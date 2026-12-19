<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineDevices\Tables;

use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;

final class MachineDevicesTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $default_columns): void {
                $default_columns->unshift(...[
                    TextColumn::make('source.name')->sortable(),
                    TextColumn::make('external_id')->searchable()->sortable(),
                    TextColumn::make('workCenter.name')->label(__('mes.fields.work_center')),
                    TextColumn::make('profile_version')->toggleable(),
                    TextColumn::make('last_seen_at')->dateTime()->sortable(),
                    IconColumn::make('is_active')->boolean(),
                ]);
            },
        );
    }
}
