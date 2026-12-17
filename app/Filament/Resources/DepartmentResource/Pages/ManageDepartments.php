<?php

namespace App\Filament\Resources\DepartmentResource\Pages;

use App\Filament\Resources\DepartmentResource;
use App\Models\Department;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDepartments extends ManageRecords
{
    protected static string $resource = DepartmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->createAnother(false)
                ->modalDescription(fn () => Department::routesPrinting() ? null :
                    'Первый отдел получит общие профили печати. Подключение в общих настройках будет удалено. Для печати назначьте отдел каждому сотруднику, включая себя.')
                ->using(fn (array $data) => Department::createWithPrintSettings($data)),
        ];
    }
}
