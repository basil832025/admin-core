<?php

namespace App\Filament\Resources\Shop\SmsBlockedIpResource\Pages;

use App\Filament\Resources\Shop\HasSmsNavigation;
use App\Filament\Resources\Shop\SmsBlockedIpResource;
use Filament\Resources\Pages\ListRecords;

class ListSmsBlockedIps extends ListRecords
{
    use HasSmsNavigation;

    protected static string $resource = SmsBlockedIpResource::class;
}
