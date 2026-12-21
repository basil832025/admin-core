<?php

namespace App\Services;

use App\Mail\OrderClientMail;
use App\Models\Shop\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class SeviaOrderConfirmation
{
    public static function send(Order $order, bool $force = false, bool $retryOnly = false, ?string $attemptId = null): bool
    {
        $key = 'order_client_mail_sent:' . config('project.name') . ':' . $order->id;
        $context = ['order_id' => $order->id, 'attempt_id' => $attemptId ?? (string) \Illuminate\Support\Str::uuid()];
        Log::info('Sevia client confirmation: requested', $context + ['force' => $force, 'retry_only' => $retryOnly]);
        $lock = Cache::lock($key . ':lock', 180);
        if (! $lock->get()) {
            Log::warning('Sevia client confirmation: send already in progress', $context);
            return false;
        }

        try {
            if (! $force && Cache::has($key)) {
                Log::info('Sevia client confirmation: already sent', $context);
                return true;
            }
            if ($retryOnly && ! Cache::has($key . ':failed')) {
                Log::info('Sevia client confirmation: no failed attempt to retry', $context);
                return false;
            }

            $email = trim((string) $order->clients?->email);
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Log::warning('Sevia client confirmation: missing or invalid email', $context);
                return false;
            }

            Cache::put($key . ':failed', true, now()->addDay());
            $sent = Mail::to($email)->locale('uk')->send(new OrderClientMail($order, 'uk'));
            if (! $sent) {
                Log::warning('Sevia client confirmation: mail transport did not accept message', $context);
                return false;
            }

            Cache::put($key, true, now()->addDays(30));
            Cache::forget($key . ':failed');
            Log::info('Sevia client confirmation: accepted by transport', $context + [
                'message_id' => $sent->getMessageId(),
                'mailer' => config('mail.default'),
                'recipient_matches_client' => collect($sent->getEnvelope()->getRecipients())
                    ->contains(fn ($address) => strcasecmp($address->getAddress(), $email) === 0),
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('Sevia client confirmation: exception', $context + ['exception_class' => $e::class]);
            throw $e;
        } finally {
            $lock->release();
        }
    }
}
