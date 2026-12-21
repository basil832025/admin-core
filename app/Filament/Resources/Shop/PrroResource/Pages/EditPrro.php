<?php

namespace App\Filament\Resources\Shop\PrroResource\Pages;

use App\Filament\Resources\Shop\PrroResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditPrro extends EditRecord
{
    protected static string $resource = PrroResource::class;

    public array $visibleSecrets = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['provider'] ??= 'cashalot';

        return array_diff_key($data, array_flip(['key_path', 'key_password', 'key_base64', 'protected_key',
            'protected_password', 'checkbox_license', 'checkbox_pin', 'certificate_base64']));
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! array_key_exists('provider', $this->record->getAttributes())) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'data.provider' => 'Спочатку застосуйте міграцію ПРРО. Дані каси не змінено.',
            ]);
        }

        return PrroResource::prepareFormData($data, $this->record);
    }
}
