<?php

namespace App\Filament\Resources\Shop\SmsLogResource\Pages;

use App\Filament\Resources\Shop\HasSmsNavigation;
use App\Filament\Resources\Shop\SmsLogResource;
use App\Models\Shop\SmsLog;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;

class ViewSmsLog extends ViewRecord
{
    use HasSmsNavigation;

    protected static string $resource = SmsLogResource::class;

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Основне')
                ->schema([
                    TextEntry::make('created_at')->label('Дата')->dateTime('d.m.Y H:i:s'),
                    TextEntry::make('message_type')->label('Тип'),
                    TextEntry::make('normalized_phone')->label('Телефон'),
                    TextEntry::make('client.name')->label('Клієнт')->placeholder('—'),
                    TextEntry::make('context.ip')->label('IP')->placeholder('—')->copyable(),
                    TextEntry::make('ip_network.country')->label('Країна IP')
                        ->placeholder(static function (SmsLog $record): string {
                            if (blank($record->context['ip'] ?? null)) {
                                return 'IP не записано';
                            }

                            return app(\App\Services\Sms\SmsIpDirectory::class)->available()
                                ? 'Мережу не знайдено' : 'Довідник IP недоступний';
                        }),
                    TextEntry::make('ip_network.network')->label('Оператор мережі')->placeholder('—'),
                    TextEntry::make('context.blocked_reason')->label('Причина блокування')->placeholder('—'),
                    TextEntry::make('context.user_agent')->label('User-Agent')->placeholder('—')->columnSpanFull(),
                    TextEntry::make('sender')->label('Sender')->placeholder('—'),
                    TextEntry::make('http_status')->label('HTTP')->placeholder('—'),
                    TextEntry::make('provider_status')->label('Статус провайдера')->placeholder('—'),
                    TextEntry::make('delivery_status')->label('Delivery')->placeholder('—'),
                    TextEntry::make('provider_request_id')->label('Request ID')->placeholder('—'),
                    TextEntry::make('delivery_checked_at')->label('Перевірено')->dateTime('d.m.Y H:i:s')->placeholder('—'),
                    TextEntry::make('message_preview')->label('Превʼю SMS')->placeholder('—'),
                    TextEntry::make('message_text')->label('Текст SMS')->placeholder('—')->columnSpanFull(),
                    TextEntry::make('error_message')->label('Помилка')->placeholder('—')->columnSpanFull(),
                ])
                ->columns(2),
            Section::make('Context')
                ->collapsed()
                ->schema([
                    self::jsonEntry('context'),
                ]),
            Section::make('Payload')
                ->collapsed()
                ->schema([
                    self::jsonEntry('provider_payload'),
                ]),
            Section::make('Response')
                ->collapsed()
                ->schema([
                    self::jsonEntry('provider_response'),
                ]),
        ]);
    }

    private static function jsonEntry(string $field): TextEntry
    {
        // TextEntry joins arrays before formatting, so provide a scalar state.
        return TextEntry::make($field)
            ->state(static fn (SmsLog $record): ?string => $record->$field === null
                ? null
                : json_encode($record->$field, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))
            ->placeholder('—')
            ->extraAttributes(['class' => 'whitespace-pre-wrap break-all'])
            ->columnSpanFull();
    }
}
