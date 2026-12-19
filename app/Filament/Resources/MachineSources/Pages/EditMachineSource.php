<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineSources\Pages;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Concerns\ChecksMesPolicy;
use Laraplate\MES\Filament\Resources\MachineSources\MachineSourceResource;
use Laraplate\MES\Machine\MachineMessageReprocessor;
use Laraplate\MES\Models\MachineSource;
use Override;

final class EditMachineSource extends EditRecord
{
    use ChecksMesPolicy;
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = MachineSourceResource::class;

    /**
     * @return array<int, Action>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('reprocess_range')
                ->label(__('mes.actions.reprocessRange'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->schema([
                    DateTimePicker::make('from')->required(),
                    DateTimePicker::make('to')->required()->after('from'),
                ])
                ->visible(fn (): bool => $this->policyAllows('reprocessRange', $this->record))
                ->action(function (array $data): void {
                    /** @var MachineSource $source */
                    $source = $this->record;
                    $reprocessor = resolve(MachineMessageReprocessor::class);
                    $from = Carbon::parse($data['from']);
                    $to = Carbon::parse($data['to']);

                    if ($reprocessor->isReprocessingRange($source, $from, $to)) {
                        Notification::make()->title(__('mes.messages.reprocessingAlreadyRunning'))->warning()->send();

                        return;
                    }

                    $queued = $reprocessor->reprocessRange($source, $from, $to);

                    Notification::make()->title(__('mes.messages.messagesQueuedForReprocessing', ['count' => $queued]))->success()->send();
                }),
            DeleteAction::make(),
        ];
    }
}
