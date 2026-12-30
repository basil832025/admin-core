<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Filament\Resources\Callcenter\OrderResource;
use App\Models\Shop\Order;
use Illuminate\Support\Str;
use Throwable;

final class TelegramOrders
{
    public function __construct(private TelegramBot $bot) {}

    public static function events(?OrderStatus $before, ?OrderStatus $after, bool $paid): array
    {
        if (! $after || $after === OrderStatus::Cart) {
            return [];
        }
        $events = [];
        if ($before !== $after) {
            $events[] = match (true) {
                $after === OrderStatus::Cancelled => 'cancel',
                ! $before || $before === OrderStatus::Cart => 'new',
                default => 'status',
            };
        }
        if ($paid) {
            $events[] = 'paid';
        }
        return $events;
    }

    public function schedule(Order $order, bool $created): void
    {
        if (! config('telegram.enabled') || (! $created && ! $order->wasChanged(['status','paid_at']))) {
            return;
        }
        try {
            $status = $order->status;
            $events = self::events($created ? null : $order->getOriginal('status'), $status,
                filled($order->paid_at) && ($created || ($order->wasChanged('paid_at') && ! $order->getRawOriginal('paid_at'))));
            if (! $events || ! $this->bot->settings()['enabled']) {
                return;
            }
            $id = $order->getKey();
            $order->getConnection()->afterCommit(function () use ($id, $events, $status) {
                app()->terminating(function () use ($id, $events, $status) {
                    try {
                        $settings = $this->bot->settings();
                        if (! $settings['enabled']) {
                            return;
                        }
                        $order = Order::with(['items.product', 'clients'])->find($id);
                        if (! $order) {
                            return;
                        }
                        foreach ($settings['targets'] as $target) {
                            $selected = array_intersect($events, $target['events']);
                            if (! $selected) {
                                continue;
                            }
                            $label = implode(' · ', array_map(fn ($key) => TelegramBot::EVENTS[$key], $selected));
                            $text = $this->message($order, $settings['template'], $label, $status);
                            try {
                                $this->bot->send($settings['token'], $target, $text, $label.' №'.$order->number);
                            } catch (Throwable) {
                                logger()->warning('Telegram delivery failed', ['order' => $id]);
                            }
                        }
                    } catch (Throwable) {
                        logger()->warning('Telegram notification unavailable', ['order' => $id]);
                    }
                });
            });
        } catch (Throwable) {
            logger()->warning('Telegram scheduling failed', ['order' => $order->getKey()]);
        }
    }

    private function message(Order $order, string $template, string $event, OrderStatus $status): string
    {
        $lines = [];
        $bottles = [];
        foreach ($order->items as $item) {
            $meta = $item->meta ?? [];
            if (($meta['line_type'] ?? null) === 'bottle') {
                $title = ($meta['bottle_title'] ?? '') ?: 'Стандартний';
                $label = 'Флакон · '.$title.' · '.number_format($item->unit_price, 2, ',', ' ').' грн';
                $bottles[$label] = ($bottles[$label] ?? 0) + (int) $item->qty;
                continue;
            }
            $name = $meta['name'] ?? $item->product?->display_title ?? $item->product?->title ?? 'Товар';
            $lines[] = '• '.trim(($meta['brand'] ?? '').' '.$name.' '.($meta['volume'] ?? '')).' × '.(int) $item->qty;
            if ($box = data_get($meta, 'discovery_box.label')) {
                $lines[] = '• Пакування Discovery · '.$box.' × '.(int) $item->qty;
            }
        }
        foreach ($bottles as $label => $qty) {
            $lines[] = '• '.$label.' × '.$qty;
        }
        return strtr($template, [
            '{event}' => $event,
            '{number}' => $order->number ?: $order->id,
            '{status}' => $status->getLabel(),
            '{payment}' => $order->payment?->label() ?? '',
            '{total}' => number_format($order->resolvePayableAmount(), 2, ',', ' '),
            '{name}' => trim($order->recipient_name.' '.$order->recipient_surname) ?: ($order->clients?->full_name ?? ''),
            '{phone}' => $order->recipient_phone ?: ($order->clients?->phone ?? ''),
            '{items}' => Str::limit(implode("\n", $lines), 2200),
            '{url}' => OrderResource::getUrl('edit', ['record' => $order->id], panel: 'admin'),
        ]);
    }
}
