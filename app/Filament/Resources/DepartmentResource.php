<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DepartmentResource\Pages\ManageDepartments;
use App\Models\Department;
use App\Models\Setting;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class DepartmentResource extends Resource
{
    protected static ?string $model = Department::class;
    protected static ?string $navigationIcon = 'heroicon-o-building-office';
    protected static ?string $modelLabel = 'отдел';
    protected static ?string $pluralModelLabel = 'Отделы';

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.groups.settings');
    }

    public static function canViewAny(): bool
    {
        return PrintOperationProfileResource::canViewAny() && Department::available();
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return static::canViewAny();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('name')->label('Название отдела')->required()->maxLength(255)->unique(ignoreRecord: true),
            Toggle::make('is_active')->label('Отдел активен')->default(true),
            TextInput::make('api_base_url')->label('Base URL PrintService')->url()->required()->maxLength(255)
                ->default(fn () => Setting::admin('printservice.api_base_url'))
                ->helperText('Путь /api/print/v1 добавляется автоматически.'),
            TextInput::make('tenant_code')->label('Tenant code')->maxLength(64)
                ->default(fn () => Setting::admin('printservice.tenant_code'))
                ->helperText('Для отдельной очереди нужен отдельный Tenant и его Site API Key.'),
            Toggle::make('import_key')->label('Перенести сохранённый Site API Key из общих настроек')
                ->visible(fn (string $operation) => $operation === 'create' && ! Department::routesPrinting()
                    && filled(Setting::admin('printservice.api_key')))
                ->default(fn () => ! Department::routesPrinting() && filled(Setting::admin('printservice.api_key')))
                ->live()->columnSpanFull(),
            TextInput::make('api_key')->label('Site API Key')->password()->revealable()->autocomplete('new-password')
                ->hidden(fn (Get $get, string $operation) => $operation === 'create' && (bool) $get('import_key'))
                ->required(fn (string $operation) => $operation === 'create')
                ->afterStateHydrated(function (TextInput $component, ?Department $record) {
                    if ($record && static::canEdit($record)) {
                        $component->state($record->api_key);
                    }
                })
                ->dehydrated(fn ($state, ?Department $record) => filled($state) && $state !== $record?->api_key)
                ->helperText(fn (?Department $record) => filled($record?->api_key)
                    ? 'Ключ сохранён. Введите новый ключ только для замены.'
                    : 'Ключ не задан. Введите Site API Key.'),
            TextInput::make('printer_selector')->label('Принтер по умолчанию')->maxLength(255)
                ->default(fn () => Setting::admin('printservice.printer_id') ?: Setting::admin('printservice.printer_selector'))
                ->helperText('Имя в Windows Agent. Принтер из профиля имеет приоритет.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->label('Отдел')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('api_base_url')->label('PrintService'),
            Tables\Columns\TextColumn::make('tenant_code')->label('Tenant'),
            Tables\Columns\TextColumn::make('printer_selector')->label('Принтер'),
            Tables\Columns\IconColumn::make('is_active')->label('Активен')->boolean(),
        ])->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDepartments::route('/')];
    }
}
