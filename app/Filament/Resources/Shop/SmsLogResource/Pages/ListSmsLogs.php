<?php

namespace App\Filament\Resources\Shop\SmsLogResource\Pages;

use App\Filament\Resources\Shop\SmsLogResource;
use Filament\Resources\Pages\ListRecords;

class ListSmsLogs extends ListRecords
{
    protected static string $resource = SmsLogResource::class;

    protected function getHeaderWidgets(): array
    {
        return SmsLogResource::getWidgets();
    }
}
