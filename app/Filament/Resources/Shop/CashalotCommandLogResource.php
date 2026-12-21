<?php

namespace App\Filament\Resources\Shop;

use App\Filament\Resources\Shop\CashalotCommandLogResource\Pages;
use App\Models\Shop\CashalotCommandLog;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CashalotCommandLogResource extends Resource
{
    protected static ?string $model = CashalotCommandLog::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Журнал команд ПРРО';

    protected static ?string $pluralModelLabel = 'Журнал команд ПРРО';

    protected static ?string $navigationGroup = null;

    protected static ?int $navigationSort = 98;

    protected static function canAccessModule(): bool
    {
        $user = Filament::auth()->user();

        if (! $user) {
            return false;
        }

        return (method_exists($user, 'hasRole') && $user->hasRole(config('shield.super_admin.name', 'super_admin')))
            || $user->can('view_any_shop::cashalot::command::log');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccessModule();
    }

    public static function canView(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return static::canAccessModule();
    }

    public static function canViewAny(): bool
    {
        return static::canAccessModule();
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Деталі')
                    ->schema([
                        Forms\Components\TextInput::make('provider')->label('Сервіс')->disabled(),
                        Forms\Components\TextInput::make('admin_user_id')->label('ID оператора')->disabled(),
                        Forms\Components\TextInput::make('duration_ms')->label('Тривалість, мс')->disabled(),
                        Forms\Components\TextInput::make('command')->label('Команда')->disabled(),
                        Forms\Components\TextInput::make('status')->label('Статус')->disabled(),
                        Forms\Components\TextInput::make('prro_num_fiscal')->label('ПРРО')->disabled(),
                        Forms\Components\TextInput::make('result_num_fiscal')->label('NumFiscal')->disabled(),
                        Forms\Components\TextInput::make('shift_id')->label('ShiftId')->disabled(),
                        Forms\Components\TextInput::make('error_code')->label('ErrorCode')->disabled(),
                        Forms\Components\Textarea::make('error_message')->label('ErrorMessage')->rows(3)->disabled(),
                    ])->columns(2),

                Forms\Components\Section::make('Payloads')
                    ->schema([
                        Forms\Components\Textarea::make('request_payload')
                            ->label('Request')
                            ->rows(12)
                            ->disabled()
                            ->formatStateUsing(fn ($state): string => is_array($state)
                                ? json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                                : (string) $state),
                        Forms\Components\Textarea::make('response_payload')
                            ->label('Response')
                            ->rows(12)
                            ->disabled()
                            ->formatStateUsing(fn ($state): string => is_array($state)
                                ? json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                                : (string) $state),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('provider')->label('Сервіс')->badge(),
                Tables\Columns\TextColumn::make('prro.organization_name')->label('Організація')->placeholder('—'),
                Tables\Columns\TextColumn::make('duration_ms')->label('мс')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('admin_user_id')->label('ID оператора'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Час')
                    ->dateTime('d.m.Y H:i:s')
                    ->sortable(),

                Tables\Columns\TextColumn::make('command')
                    ->label('Команда')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('prro_num_fiscal')
                    ->label('ПРРО')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Статус')
                    ->sortable(),

                Tables\Columns\TextColumn::make('error_code')
                    ->label('ErrorCode')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('result_num_fiscal')
                    ->label('NumFiscal')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('shift_id')
                    ->label('ShiftId')
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('provider')->label('Сервіс')
                    ->options(['cashalot' => 'Cashalot', 'checkbox' => 'Checkbox']),
                Tables\Filters\SelectFilter::make('prro_id')->label('Каса')
                    ->options(fn () => \App\Models\Shop\Prro::all()->mapWithKeys(fn ($p) => [$p->id => $p->organization_name.' • '.$p->prro_number])->all()),
                Tables\Filters\SelectFilter::make('command')->label('Команда')
                    ->options(fn () => CashalotCommandLog::distinct()->pluck('command', 'command')->all()),
                Tables\Filters\SelectFilter::make('status')->label('Стан')->options(['success' => 'Успіх', 'failed' => 'Помилка']),
                Tables\Filters\Filter::make('period')->form([
                    Forms\Components\DatePicker::make('from')->label('Від'),
                    Forms\Components\DatePicker::make('to')->label('До'),
                ])->query(fn ($query, array $data) => $query
                    ->when($data['from'], fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
                    ->when($data['to'], fn ($q, $date) => $q->whereDate('created_at', '<=', $date))),
            ])
            ->defaultSort('id', 'desc')
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCashalotCommandLogs::route('/'),
            'view' => Pages\ViewCashalotCommandLog::route('/{record}'),
        ];
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.groups.settings');
    }
}
