<?php

namespace App\Filament\Resources\Shop\SmsLogResource\Pages;

use App\Filament\Resources\Shop\SmsBlockedIpResource;
use App\Filament\Resources\Shop\SmsLogResource;
use App\Services\Sms\SmsIpDirectory;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListSmsLogs extends ListRecords
{
    protected static string $resource = SmsLogResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('blockedIps')->label('Заблоковані IP SMS')
                ->icon('heroicon-o-shield-exclamation')
                ->visible(fn () => SmsBlockedIpResource::canViewAny())
                ->url(fn () => SmsBlockedIpResource::getUrl()),
            Action::make('downloadIpDirectory')
                ->label('Завантажити довідник IP')
                ->icon('heroicon-o-arrow-down-tray')
                ->visible(fn () => ! app(SmsIpDirectory::class)->available()
                    && Filament::auth()->user()?->hasRole(config('shield.super_admin.name', 'super_admin')))
                ->action(function (SmsIpDirectory $directory) {
                    abort_unless(Filament::auth()->user()?->hasRole(config('shield.super_admin.name', 'super_admin')), 403);
                    try {
                        $directory->update();
                    } catch (\Throwable $e) {
                        report($e);
                        Notification::make()->danger()->title('Не вдалося завантажити довідник IP')
                            ->body('Перевірте доступ до iptoasn.com і права на storage/app/private.')->send();

                        return;
                    }

                    Notification::make()->success()->title('Довідник IP завантажено')->send();

                    return redirect(SmsLogResource::getUrl());
                }),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return SmsLogResource::getWidgets();
    }
}
