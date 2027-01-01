<?php

declare(strict_types=1);

namespace Laraplate\MES\Filament\Resources\MachineProfiles\Pages;

use function Laraplate\ERP\Helpers\current_company_id;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\ERP\Models\Company;
use Laraplate\MES\Filament\Resources\MachineProfiles\MachineProfileResource;
use Laraplate\MES\Machine\MachineProfileService;
use Laraplate\MES\Models\MachineProfile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;

final class ListMachineProfiles extends ListRecords
{
    #[Override]
    protected static string $resource = MachineProfileResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('import')
                ->label(__('mes.actions.importProfile'))
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->authorize(static fn (): bool => PanelAbilities::may(ActionEnum::Insert, MachineProfile::class))
                ->schema([
                    Select::make('company_id')
                        ->options(static fn (): array => Company::query()->withoutGlobalScopes()->get()->pluck('name', 'id')->all())
                        ->default(static fn (): ?int => current_company_id())
                        ->required(),
                    FileUpload::make('file')
                        ->label(__('mes.fields.profile_file'))
                        ->acceptedFileTypes(['application/json', 'text/plain'])
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $file = $data['file'];

                    try {
                        $json = $file instanceof TemporaryUploadedFile ? (string) file_get_contents($file->getRealPath()) : '';
                        $profile = resolve(MachineProfileService::class)->import((int) $data['company_id'], $json);
                    } catch (ValidationException $validationException) {
                        Notification::make()
                            ->title(__('mes.messages.profileNotImported'))
                            ->body(collect($validationException->errors())->flatten()->implode(' '))
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('mes.messages.profileImported', ['vendor' => $profile->vendor, 'model' => $profile->model, 'version' => $profile->version]))
                        ->success()
                        ->send();
                }),
        ];
    }
}
