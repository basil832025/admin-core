<?php

namespace App\Filament\Resources\Shop;

use App\Models\Shop\SmsBlockedIp;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class SmsBlockedIpResource extends Resource
{
    protected static ?string $model = SmsBlockedIp::class;
    protected static ?string $navigationIcon = 'heroicon-o-shield-exclamation';
    protected static ?string $pluralModelLabel = 'Заблоковані IP SMS';
    protected static ?string $slug = 'shop/sms-blocked-ips';
    protected static ?int $navigationSort = 25;

    public static function canViewAny(): bool
    {
        return SmsLogResource::canViewAny() && SmsBlockedIp::installed();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    private static function canRelease(): bool
    {
        return (bool) Filament::auth()->user()?->hasRole(config('shield.super_admin.name', 'super_admin'));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('last_blocked_at', 'desc')
            ->columns([
                TextColumn::make('ip')->label('IP')->copyable()->searchable(),
                TextColumn::make('country')->label('Країна мережі')->sortable()
                    ->formatStateUsing(fn (string $state) => \Locale::getDisplayRegion('und_'.$state, 'uk')." ($state)"),
                TextColumn::make('network')->label('Оператор')->searchable()->limit(30)
                    ->tooltip(fn (SmsBlockedIp $record) => $record->network),
                TextColumn::make('blocks')->label('Блокувань')->numeric()->sortable()->badge(),
                TextColumn::make('last_phone')->label('Останній номер')->searchable()->copyable(),
                TextColumn::make('reason')->label('Причина')->badge(),
                TextColumn::make('created_at')->label('Перше блокування')->dateTime('d.m.Y H:i:s')->sortable(),
                TextColumn::make('last_blocked_at')->label('Останнє блокування')->dateTime('d.m.Y H:i:s')->sortable(),
                TextColumn::make('status')->label('Стан')->badge()
                    ->state(fn (SmsBlockedIp $record) => $record->released_at ? 'Розблоковано' : 'Заблоковано')
                    ->color(fn (SmsBlockedIp $record) => $record->released_at ? 'success' : 'danger'),
            ])
            ->filters([
                SelectFilter::make('country')->label('Країна мережі')
                    ->options(fn () => SmsBlockedIp::distinct()->orderBy('country')->pluck('country', 'country')->all()),
                \Filament\Tables\Filters\TernaryFilter::make('released_at')->label('Розблоковано')->nullable(),
            ])
            ->actions([
                Action::make('release')->label('Розблокувати')->requiresConfirmation()
                    ->modalDescription('Наступний запит знову пройде звичайну перевірку. Повторне порушення може заблокувати IP.')
                    ->visible(fn (SmsBlockedIp $record) => ! $record->released_at && self::canRelease())
                    ->action(function (SmsBlockedIp $record) {
                        abort_unless(self::canRelease(), 403);
                        $record->released_at = now();
                        $record->save();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => SmsBlockedIpResource\Pages\ListSmsBlockedIps::route('/')];
    }
}
