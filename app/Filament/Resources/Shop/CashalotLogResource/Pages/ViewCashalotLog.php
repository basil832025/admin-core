<?php

namespace App\Filament\Resources\Shop\CashalotLogResource\Pages;

use App\Filament\Resources\Shop\CashalotLogResource;
use App\Filament\Resources\Callcenter\OrderResource;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;

class ViewCashalotLog extends ViewRecord
{
    protected static string $resource = CashalotLogResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('inspectRejection')
                ->label('Перевірити причину відмови')
                ->visible(fn () => $this->record->canInspectRejection()
                    && \App\Models\Shop\CashalotLog::allowed('fiscal_retry'))
                ->action(function () {
                    abort_unless(\App\Models\Shop\CashalotLog::allowed('fiscal_retry'), 403);
                    try {
                        $reason = app(\App\Services\FiscalizationService::class)->inspectRejection($this->record);
                        $this->record->refresh();
                        \Filament\Notifications\Notification::make()->title('Checkbox')->body(e($reason))->warning()->send();
                    } catch (\Throwable) {
                        \Filament\Notifications\Notification::make()->title('Перевірте журнал команд та чек у Checkbox')->danger()->send();
                    }
                }),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Основне')
                    ->schema([
                        TextEntry::make('provider')->label('Сервіс'),
                        TextEntry::make('prro.organization_name')->label('Організація'),
                        TextEntry::make('register_number')->label('ПРРО'),
                        TextEntry::make('external_id')->label('ID запиту')->copyable(),
                        TextEntry::make('operation')->label('Операція'),
                        TextEntry::make('source_id')->label('ID чека продажу'),
                        TextEntry::make('payment_type')->label('Оплата'),
                        TextEntry::make('check_sum')->label('Сума')->money('UAH'),
                        TextEntry::make('email_status')->label('Email'),
                        TextEntry::make('fiscalized_at')->label('Фіскалізовано')->dateTime(),
                        TextEntry::make('attempts')->label('Історія спроб')->columnSpanFull()
                            ->state(fn ($record) => \Illuminate\Support\Facades\DB::table('bs_shop_fiscal_attempts')
                                ->where('receipt_id', $record->id)->orderByDesc('id')->get()
                                ->map(fn ($a) => "$a->created_at • $a->action • $a->status • ".($a->user_id ?? 'авто'))->all())
                            ->listWithLineBreaks(),
                        TextEntry::make('created_at')
                            ->label('Дата')
                            ->dateTime('d.m.Y H:i'),
                        TextEntry::make('status')
                            ->label('Фіскалізація')
                            ->badge(),
                        TextEntry::make('num_fiscal')
                            ->label('Фіскальний №')
                            ->copyable(),
                        TextEntry::make('receipt_url')
                            ->label('Чек')
                            ->url(fn ($state) => $state)
                            ->openUrlInNewTab(),
                        TextEntry::make('order.number')
                            ->label('Замовлення')
                            ->url(fn ($record) => $record->order
                                ? OrderResource::getUrl('edit', ['record' => $record->order])
                                : null)
                            ->openUrlInNewTab(),
                        TextEntry::make('error_message')
                            ->label('Помилка фіскалізації')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Відправка клієнту')
                    ->schema([
                        TextEntry::make('consumer_status')
                            ->label('Статус')
                            ->badge(),
                        TextEntry::make('consumer_service_type')
                            ->label('Канал')
                            ->formatStateUsing(fn ($state): string => match ((int) $state) {
                                1 => 'Viber',
                                0 => 'SMS',
                                default => '—',
                            }),
                        TextEntry::make('consumer_phone')
                            ->label('Телефон')
                            ->placeholder('—'),
                        TextEntry::make('sent_to_consumer_at')
                            ->label('Дата відправки')
                            ->dateTime('d.m.Y H:i')
                            ->placeholder('—'),
                        TextEntry::make('consumer_error_code')
                            ->label('Код помилки')
                            ->placeholder('—'),
                        TextEntry::make('consumer_error_message')
                            ->label('Помилка відправки')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Payload')
                    ->collapsed()
                    ->schema([
                        TextEntry::make('request_payload')
                            ->label('Request')
                            ->state(fn ($record): string => $record->request_payload
                                ? json_encode($record->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                                : '—')
                            ->columnSpanFull(),
                        TextEntry::make('response_payload')
                            ->label('Response')
                            ->state(fn ($record): string => $record->response_payload
                                ? json_encode($record->response_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                                : '—')
                            ->columnSpanFull(),
                        TextEntry::make('consumer_response_payload')
                            ->label('Consumer Response')
                            ->state(fn ($record): string => $record->consumer_response_payload
                                ? json_encode($record->consumer_response_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                                : '—')
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
