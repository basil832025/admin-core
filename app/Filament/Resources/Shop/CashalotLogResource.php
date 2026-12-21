<?php

namespace App\Filament\Resources\Shop;

use App\Filament\Resources\Shop\CashalotLogResource\Pages;
use App\Models\Shop\CashalotLog;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class CashalotLogResource extends Resource
{
    protected static ?string $model = CashalotLog::class;

    protected static ?string $navigationGroup = null;

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationLabel = 'Фіскальні чеки';

    protected static ?string $pluralModelLabel = 'Фіскальні чеки';

    protected static ?string $slug = 'shop/cashalot-logs';

    protected static ?int $navigationSort = 21;

    protected static function canAccessModule(): bool
    {
        $user = Filament::auth()->user();

        if (! $user) {
            return false;
        }

        return (method_exists($user, 'hasRole') && $user->hasRole(config('shield.super_admin.name', 'super_admin')))
            || $user->can('view_any_shop::cashalot::log');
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

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('provider')->label('Сервіс')->badge(),
                Tables\Columns\TextColumn::make('prro.organization_name')->label('Організація')->placeholder('—'),
                Tables\Columns\TextColumn::make('duration_ms')->label('мс')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('operation')->label('Операція')
                    ->getStateUsing(fn ($record) => $record->operation ?? ($record->payment_type === 'Cashalot return' ? 'return' : 'sale'))
                    ->formatStateUsing(fn ($state) => $state === 'sale' ? 'Продаж' : 'Повернення'),
                Tables\Columns\TextColumn::make('email_status')->label('Email'),
                Tables\Columns\IconColumn::make('test_mode')->boolean()->label('Тест'),
                TextColumn::make('created_at')
                    ->label('Дата')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Фіскалізація')
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'unknown' => 'Потрібна перевірка', 'retry' => 'Повторна спроба',
                        'pending' => 'В обробці', 'queued' => 'В черзі', 'success' => 'Успішно',
                        'failed' => 'Помилка', 'skipped' => 'Пропущено', default => $state,
                    })->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'success' => 'success',
                        'pending', 'retry', 'queued', 'unknown' => 'warning',
                        'failed' => 'danger',
                        default => 'secondary',
                    })
                    ->sortable(),

                TextColumn::make('order.number')
                    ->label('Замовлення')
                    ->url(fn (CashalotLog $record) => $record->order
                        ? \App\Filament\Resources\Callcenter\OrderResource::getUrl('edit', ['record' => $record->order])
                        : null)
                    ->openUrlInNewTab(),

                TextColumn::make('num_fiscal')
                    ->label('Фіскальний №')
                    ->copyable(),

                TextColumn::make('check_sum')
                    ->label('Сума')
                    ->money('UAH')
                    ->sortable(),

                TextColumn::make('payment_type')
                    ->label('Оплата')
                    ->badge()
                    ->sortable(),

                TextColumn::make('receipt_url')
                    ->label('Чек')
                    ->formatStateUsing(fn (?string $state): string => $state ? 'Відкрити' : '—')
                    ->url(fn (CashalotLog $record): ?string => $record->receipt_url)
                    ->openUrlInNewTab(),

                TextColumn::make('consumer_status')
                    ->label('Відправка клієнту')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'sent' => 'success',
                        'failed' => 'danger',
                        'skipped' => 'gray',
                        default => 'secondary',
                    }),

                TextColumn::make('consumer_service_type')
                    ->label('Канал')
                    ->formatStateUsing(fn ($state): string => match ((int) $state) {
                        1 => 'Viber',
                        0 => 'SMS',
                        default => '—',
                    }),

                TextColumn::make('consumer_phone')
                    ->label('Телефон')
                    ->copyable(),

                TextColumn::make('consumer_error_message')
                    ->label('Помилка відправки')
                    ->limit(70)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->wrap(),

                TextColumn::make('error_message')
                    ->label('Помилка фіскалізації')
                    ->limit(70)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->wrap(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('provider')->label('Сервіс')
                    ->options(['cashalot' => 'Cashalot', 'checkbox' => 'Checkbox']),
                Tables\Filters\SelectFilter::make('prro_id')->label('Каса')
                    ->options(fn () => \App\Models\Shop\Prro::all()->mapWithKeys(fn ($p) => [$p->id => $p->organization_name.' • '.$p->prro_number])->all()),
                SelectFilter::make('status')
                    ->label('Фіскалізація')
                    ->multiple()
                    ->options([
                        'success' => 'success',
                        'pending' => 'В обробці',
                        'unknown' => 'Потрібна перевірка',
                        'queued' => 'В черзі',
                        'retry' => 'Повторна спроба',
                        'failed' => 'failed',
                        'skipped' => 'skipped',
                    ]),

                SelectFilter::make('payment_type')
                    ->label('Оплата')
                    ->multiple()
                    ->options([
                        'Готівка' => 'Готівка',
                        'POS-термінал' => 'POS-термінал',
                        'LiqPay' => 'LiqPay',
                        'Оплата частинами PrivatBank' => 'Оплата частинами PrivatBank',
                    ]),

                SelectFilter::make('consumer_status')
                    ->label('Відправка клієнту')
                    ->multiple()
                    ->options([
                        'sent' => 'sent',
                        'failed' => 'failed',
                        'skipped' => 'skipped',
                    ]),

                Filter::make('created_at')
                    ->form([
                        DatePicker::make('from')->label('З'),
                        DatePicker::make('until')->label('По'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['from'] ?? null) {
                            $indicators['from'] = 'З '.Carbon::parse($data['from'])->toFormattedDateString();
                        }

                        if ($data['until'] ?? null) {
                            $indicators['until'] = 'По '.Carbon::parse($data['until'])->toFormattedDateString();
                        }

                        return $indicators;
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('verify')->label('Перевірити')
                    ->visible(fn ($record) => $record->provider === 'checkbox' && in_array($record->status, ['pending', 'unknown'], true)
                        && CashalotLog::allowed('fiscal_retry'))
                    ->action(fn ($record) => app(\App\Services\FiscalizationService::class)->process($record, true)),
                Tables\Actions\Action::make('retry')->label('Повторити')->requiresConfirmation()
                    ->visible(fn ($record) => $record->status === 'retry' && CashalotLog::allowed('fiscal_retry'))
                    ->action(fn ($record) => app(\App\Services\FiscalizationService::class)->process($record, true)),
                Tables\Actions\Action::make('email')->label('Надіслати Email')->requiresConfirmation()
                    ->visible(fn ($record) => $record->status === 'success' && $record->operation !== 'return' && $record->payment_type !== 'Cashalot return'
                        && CashalotLog::allowed('fiscal_email'))
                    ->action(fn ($record) => app(\App\Services\FiscalizationService::class)->email($record, true)),
                Tables\Actions\Action::make('bindLegacy')->label('Вказати касу продажу')
                    ->visible(fn ($record) => $record->provider === 'cashalot' && ! $record->prro_id
                        && $record->status === 'success' && $record->payment_type !== 'Cashalot return'
                        && CashalotLog::allowed('fiscal_return') && CashalotLog::allowed('update_shop::prro'))
                    ->form([\Filament\Forms\Components\Select::make('prro_id')->label('Каса з оригіналу чека')
                        ->options(fn () => \App\Models\Shop\Prro::where('provider', 'cashalot')->where('is_active', true)
                            ->pluck('prro_number', 'id'))->required(),
                        \Filament\Forms\Components\Checkbox::make('confirmed')->accepted()
                            ->label('Я звірив фіскальний номер каси з оригіналом чека')])
                    ->action(function ($record, array $data) {
                        $register = \App\Models\Shop\Prro::where('provider', 'cashalot')->where('is_active', true)
                            ->findOrFail($data['prro_id']);
                        $test = (bool) data_get($record->request_payload, 'CHECKHEAD.TESTING', false);
                        abort_if($record->register_number && $record->register_number !== $register->prro_number, 422);
                        abort_if($register->is_test && ! $test, 422);
                        CashalotLog::whereKey($record->id)->whereNull('prro_id')->update([
                            'prro_id' => $register->id, 'register_number' => $register->prro_number,
                            'test_mode' => $test, 'operation' => 'sale', 'operator_id' => auth('admin')->id(),
                        ]);
                    }),
                Tables\Actions\Action::make('refund')->label('Повернення')->requiresConfirmation()
                    ->modalDescription('Лише фіскальний чек повернення. Кошти через банк не повертаються.')
                    ->visible(fn ($record) => $record->status === 'success' && $record->operation !== 'return' && $record->payment_type !== 'Cashalot return'
                        && $record->prro_id && CashalotLog::allowed('fiscal_return')
                        && ! CashalotLog::where('source_id', $record->id)->exists())
                    ->action(fn ($record) => app(\App\Services\FiscalizationService::class)
                        ->fiscalizeReturnCheck($record->order, $record, auth('admin')->id())),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCashalotLogs::route('/'),
            'view' => Pages\ViewCashalotLog::route('/{record}'),
        ];
    }

    public static function form(\Filament\Forms\Form $form): \Filament\Forms\Form
    {
        return $form;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.groups.shop');
    }
}
