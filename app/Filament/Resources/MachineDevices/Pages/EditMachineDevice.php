<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineDevices\Pages;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\MES\Filament\Concerns\ChecksMesPolicy;
use Laraplate\MES\Filament\Resources\MachineDevices\MachineDeviceResource;
use Laraplate\MES\Machine\MachineProfileService;
use Laraplate\MES\Models\MachineDevice;
use Laraplate\MES\Models\MachineProfile;
use Override;

final class EditMachineDevice extends EditRecord
{
    use ChecksMesPolicy;
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = MachineDeviceResource::class;

    /**
     * @return array<int, Action>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('apply_profile')
                ->label(__('mes.actions.applyProfile'))
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->schema([
                    Select::make('profile_id')
                        ->options(static fn (): array => MachineProfile::query()->get()->mapWithKeys(static fn (MachineProfile $profile): array => [$profile->id => "{$profile->vendor} {$profile->model} {$profile->version}"])->all())
                        ->required(),
                ])
                ->visible(fn (): bool => $this->policyAllows('applyProfile', $this->record))
                ->action(function (array $data): void {
                    /** @var MachineDevice $device */
                    $device = $this->record;

                    try {
                        resolve(MachineProfileService::class)->apply($device, MachineProfile::query()->findOrFail((int) $data['profile_id']));
                    } catch (ValidationException $validationException) {
                        Notification::make()->title(__('mes.messages.profileNotApplied'))->body(collect($validationException->errors())->flatten()->implode(' '))->danger()->send();

                        return;
                    }

                    Notification::make()->title(__('mes.messages.profileApplied'))->success()->send();
                }),
            DeleteAction::make(),
        ];
    }
}
