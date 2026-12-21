<?php

namespace App\Filament\Resources;

use BezhanSalleh\FilamentShield\Contracts\HasShieldPermissions;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Forms\ShieldSelectAllToggle;
use App\Filament\Resources\RoleResource\Pages;
use BezhanSalleh\FilamentShield\Support\Utils;
use BezhanSalleh\FilamentShield\Traits\HasShieldFormComponents;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Pages\SubNavigationPosition;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;
use App\Support\AdminStartPage;

class RoleResource extends Resource implements HasShieldPermissions
{
    use HasShieldFormComponents;

    public static function shouldRegisterNavigation(): bool
    {
        return true;
    }
    protected static ?string $recordTitleAttribute = 'name';
    protected static ?string $navigationGroup = null;
    protected static bool $shouldRegisterNavigation = true;
    public static function getPermissionPrefixes(): array
    {
        return [
            'view',
            'view_any',
            'create',
            'update',
            'delete',
            'delete_any',
        ];
    }
    public static function getCustomPermissionOptions(): ?array
    {
        $allow = [
            'access_admin',
            'access_callcenter_orders',
            'access_synced_site_directories',
            'access_logistics_orders',
            'set_order_status*',   // все статусы
            'order_status_downgrade',
            'refund_payparts_payment',
            'bulk_update_product_prices',
            'page_*',
            'fiscal_*',
            'view_any_shop::cashalot::*',
            '*_shop::prro',
        ];

        $translations = [
            'access_admin' => 'Доступ в админку',
            'access_callcenter_orders' => 'Доступ: Колцентр (заказы)',
            'access_synced_site_directories' => 'Доступ: Справочники сайтов',
            'access_logistics_orders' => 'Доступ: Логистика (заказы)',
            'set_order_status' => 'Установить статус заказа',
            'set_order_status_assembled' => 'Статус: Собран',
            'set_order_status_baking' => 'Статус: Выпекается',
            'set_order_status_cancelled' => 'Статус: Отменён',
            'set_order_status_delivered' => 'Статус: Доставлен',
            'set_order_status_filling' => 'Статус: Начинка',
            'set_order_status_molding' => 'Статус: Лепка',
            'set_order_status_new' => 'Статус: Новый',
            'set_order_status_on_hold' => 'Статус: Отложен',
            'set_order_status_prepared' => 'Статус: Приготовлен',
            'set_order_status_processing' => 'Статус: На кухне',
            'set_order_status_shipped' => 'Статус: Отправлен',
            'order_status_downgrade' => 'Статус: Возврат статуса назад',
            'refund_payparts_payment' => 'Оплата частями: полный возврат',
            'bulk_update_product_prices' => 'Товари: масова зміна цін',
            'page_cashalotshiftcontrol' => 'ПРРО: управління змінами',
            'view_any_shop::cashalot::log' => 'ПРРО: фіскальні чеки',
            'view_any_shop::cashalot::command::log' => 'ПРРО: журнал команд',
            'fiscal_manual' => 'ПРРО: ручна фіскалізація',
            'fiscal_retry' => 'ПРРО: повторна спроба',
            'fiscal_return' => 'ПРРО: повернення',
            'fiscal_email' => 'ПРРО: повторний лист',
            'page_characteristics' => 'Сторінка: Характеристики',
            'page_generalsettings' => 'Сторінка: Загальні налаштування',
            'page_reference' => 'Сторінка: Довідники',
            'page_productcategorytree' => 'Сторінка: Дерево категорій товарів',
            'view_any_shop::prro' => 'ПРРО: перегляд списку',
            'view_shop::prro' => 'ПРРО: перегляд запису',
            'create_shop::prro' => 'ПРРО: створення',
            'update_shop::prro' => 'ПРРО: редагування',
            'delete_shop::prro' => 'ПРРО: видалення',
        ];

        return collect(FilamentShield::getCustomPermissions())
            ->merge(['view_any_shop::cashalot::log', 'view_any_shop::cashalot::command::log',
                'view_any_shop::prro', 'update_shop::prro', 'create_shop::prro', 'delete_shop::prro', 'page_CashalotShiftControl', 'fiscal_manual', 'fiscal_retry', 'fiscal_return', 'fiscal_email'])
            ->map(fn ($perm) => is_string($perm) ? trim($perm) : null)
            ->filter(fn (?string $perm) => filled($perm))
            ->filter(fn (string $perm) => Str::is($allow, Str::of($perm)->lower()->toString()))
            ->unique()
            ->mapWithKeys(function (string $perm) use ($translations): array {
                $permKey = Str::of($perm)->lower()->replace(' ', '_')->toString();
                $label = $translations[$permKey]
                    ?? Arr::first($translations, fn ($value, $key) => Str::is($key, $permKey));

                return [
                    $perm => $label ?? $perm,
                ];
            })
            ->all();
    }
    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.groups.settings');
    }
    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Grid::make()
                    ->schema([
                        Forms\Components\Section::make()
                            ->schema([
                                Forms\Components\TextInput::make('name')
                                    ->label(__('filament-shield::filament-shield.field.name'))
                                    ->unique(
                                        ignoreRecord: true, /** @phpstan-ignore-next-line */
                                        modifyRuleUsing: fn (Unique $rule) => Utils::isTenancyEnabled() ? $rule->where(Utils::getTenantModelForeignKey(), Filament::getTenant()?->id) : $rule
                                    )
                                    ->required()
                                    ->maxLength(255),

                                Forms\Components\TextInput::make('guard_name')
                                    ->label(__('filament-shield::filament-shield.field.guard_name'))
                                    ->default(Utils::getFilamentAuthGuard())
                                    ->nullable()
                                    ->maxLength(255),

                                Forms\Components\Select::make('admin_start_page')
                                    ->label(__('admin_start_page.label_role'))
                                    ->options(AdminStartPage::options())
                                    ->searchable()
                                    ->nullable()
                                    ->helperText(__('admin_start_page.help_role')),

                                Forms\Components\Select::make(config('permission.column_names.team_foreign_key'))
                                    ->label(__('filament-shield::filament-shield.field.team'))
                                    ->placeholder(__('filament-shield::filament-shield.field.team.placeholder'))
                                    /** @phpstan-ignore-next-line */
                                    ->default([Filament::getTenant()?->id])
                                    ->options(fn (): Arrayable => Utils::getTenantModel() ? Utils::getTenantModel()::pluck('name', 'id') : collect())
                                    ->hidden(fn (): bool => ! (static::shield()->isCentralApp() && Utils::isTenancyEnabled()))
                                    ->dehydrated(fn (): bool => ! (static::shield()->isCentralApp() && Utils::isTenancyEnabled())),
                                ShieldSelectAllToggle::make('select_all')
                                    ->onIcon('heroicon-s-shield-check')
                                    ->offIcon('heroicon-s-shield-exclamation')
                                    ->label(__('filament-shield::filament-shield.field.select_all.name'))
                                    ->helperText(fn (): HtmlString => new HtmlString(__('filament-shield::filament-shield.field.select_all.message')))
                                    ->dehydrated(fn (bool $state): bool => $state),

                            ])
                            ->columns([
                                'sm' => 2,
                                'lg' => 3,
                            ]),
                    ]),
                static::getShieldFormComponents(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->weight('font-medium')
                    ->label(__('filament-shield::filament-shield.column.name'))
                    ->formatStateUsing(fn ($state): string => Str::headline($state))
                    ->searchable(),
                Tables\Columns\TextColumn::make('guard_name')
                    ->badge()
                    ->color('warning')
                    ->label(__('filament-shield::filament-shield.column.guard_name')),
                Tables\Columns\TextColumn::make('team.name')
                    ->default('Global')
                    ->badge()
                    ->color(fn (mixed $state): string => str($state)->contains('Global') ? 'gray' : 'primary')
                    ->label(__('filament-shield::filament-shield.column.team'))
                    ->searchable()
                    ->visible(fn (): bool => static::shield()->isCentralApp() && Utils::isTenancyEnabled()),
                Tables\Columns\TextColumn::make('permissions_count')
                    ->badge()
                    ->label(__('filament-shield::filament-shield.column.permissions'))
                    ->counts('permissions')
                    ->colors(['success']),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label(__('filament-shield::filament-shield.column.updated_at'))
                    ->dateTime(),
            ])
            ->filters([
                //
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\DeleteBulkAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRoles::route('/'),
            'create' => Pages\CreateRole::route('/create'),
            'view' => Pages\ViewRole::route('/{record}'),
            'edit' => Pages\EditRole::route('/{record}/edit'),
        ];
    }

    public static function getCluster(): ?string
    {
        return Utils::getResourceCluster() ?? static::$cluster;
    }

    public static function getModel(): string
    {
        return Utils::getRoleModel();
    }

    public static function getModelLabel(): string
    {
        return __('filament-shield::filament-shield.resource.label.role');
    }

    public static function getPluralModelLabel(): string
    {
        return __('filament-shield::filament-shield.resource.label.roles');
    }






    /* public static function getNavigationGroup(): ?string
     {
         return Utils::isResourceNavigationGroupEnabled()
             ? __('filament-shield::filament-shield.nav.group')
             : '';
     }*/

    public static function getNavigationLabel(): string
    {
        return __('filament-shield::filament-shield.nav.role.label');
    }

    public static function getNavigationIcon(): string
    {
        return __('filament-shield::filament-shield.nav.role.icon');
    }

    public static function getNavigationSort(): ?int
    {
        return Utils::getResourceNavigationSort();
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return Utils::getSubNavigationPosition() ?? static::$subNavigationPosition;
    }

    public static function getSlug(): string
    {
        return Utils::getResourceSlug();
    }

    public static function getNavigationBadge(): ?string
    {
        return Utils::isResourceNavigationBadgeEnabled()
            ? strval(static::getEloquentQuery()->count())
            : null;
    }

    public static function isScopedToTenant(): bool
    {
        return Utils::isScopedToTenant();
    }

    public static function canGloballySearch(): bool
    {
        return Utils::isResourceGloballySearchable() && count(static::getGloballySearchableAttributes()) && static::canViewAny();
    }
}
