<?php

namespace App\Filament\Resources\Shop;

use Filament\Navigation\NavigationItem;
use Filament\Pages\SubNavigationPosition;

trait HasSmsNavigation
{
    public function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }

    public function getSubNavigation(): array
    {
        if (! SmsBlockedIpResource::canViewAny()) {
            return [];
        }

        return [
            NavigationItem::make('Логи SMS')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->url(SmsLogResource::getUrl())
                ->isActiveWhen(fn () => static::getResource() === SmsLogResource::class),
            NavigationItem::make('Заблоковані IP')
                ->icon('heroicon-o-shield-exclamation')
                ->url(SmsBlockedIpResource::getUrl())
                ->isActiveWhen(fn () => static::getResource() === SmsBlockedIpResource::class),
        ];
    }
}
