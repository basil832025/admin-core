<?php

namespace App\Filament\Resources\Shop\PromoCodeResource\Pages;

use App\Filament\Resources\Shop\PromoCodeResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditPromoCode extends EditRecord
{
    protected static string $resource = PromoCodeResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (($data['discount_type'] ?? 'percent') === 'fixed') {
            $data['percent'] = 0;
        } else {
            $data['amount'] = null;
        }

        if (($data['discount_type'] ?? 'percent') === 'gift') {
            $data['percent'] = 0;
        } elseif (config('project.name') === '3piroga') {
            $data['gift_product_id'] = null;
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('generatePersonalCodes')
                ->label('Сгенерировать персональные коды')
                ->visible(fn () => config('project.name') === '3piroga'
                    && ($this->record->rules['audience'] ?? null) === 'phone'
                    && PromoCodeResource::canCreate())
                ->form([
                    \Filament\Forms\Components\Textarea::make('phones')
                        ->label('Телефоны, по одному на строку')->required()->maxLength(25000),
                ])
                ->action(function (array $data) {
                    abort_unless(PromoCodeResource::canCreate(), 403);
                    $phones = collect(preg_split('/\R/', $data['phones']))
                        ->map(fn ($phone) => preg_replace('/\D/', '', $phone))
                        ->filter()->unique()->values();

                    if ($phones->isEmpty() || $phones->count() > 1000 || $phones->contains(fn ($phone) => strlen($phone) < 9 || strlen($phone) > 15)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'phones' => 'Введите от 1 до 1000 действительных телефонов.',
                        ]);
                    }

                    $rows = \Illuminate\Support\Facades\DB::transaction(fn () => $phones->map(function ($phone) {
                        $copy = $this->record->replicate();
                        $copy->code = strtoupper(bin2hex(random_bytes(8)));
                        $copy->rules = array_replace($copy->rules ?? [], ['audience' => 'phone', 'phone' => $phone]);
                        $copy->max_uses = 1;
                        $copy->per_client_limit = 1;
                        $copy->save();

                        return [$copy->code, $phone];
                    })->all());

                    return response()->streamDownload(function () use ($rows) {
                        $file = fopen('php://output', 'w');
                        fputcsv($file, ['Code', 'Phone'], ',', '"', '');
                        foreach ($rows as $row) {
                            fputcsv($file, $row, ',', '"', '');
                        }
                        fclose($file);
                    }, 'personal-promo-codes.csv');
                }),
            Actions\DeleteAction::make(),
        ];
    }
}
