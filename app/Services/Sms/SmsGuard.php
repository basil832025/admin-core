<?php

namespace App\Services\Sms;

use App\Models\Shop\SmsBlockedIp;
use App\Models\Shop\SmsLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class SmsGuard
{
    public static function key(string $suffix): string
    {
        return 'sms:'.config('project.name').':'.$suffix;
    }

    public function authorize(Request $request, string $phone, string $type): void
    {
        $ip = (string) $request->ip();
        if (SmsBlockedIp::rejectRepeat($ip, $phone)) {
            $this->reject('blocked_ip');
        }

        $key = self::key('attempts:').$ip;
        if (RateLimiter::hit($key, 60) > 10) {
            $this->deny($request, $phone, $type, 'ip_requests');
        }

        if ($failure = $this->verificationFailure($request)) {
            $this->deny($request, $phone, $type, $failure);
        }

        $reason = Cache::lock(self::key('reservations').':lock', 10)->block(2, function () use ($phone, $ip) {
            $now = now()->timestamp;
            $day = collect(Cache::get(self::key('reservations'), []))->where('time', '>', $now - 86400)->values();
            $hour = $day->where('time', '>', $now - 3600);
            $source = $hour->whereStrict('ip', $ip);
            $target = $day->whereStrict('phone', $phone);

            $reason = match (true) {
                $day->count() >= config('services.sms.daily_limit') => 'global_day',
                $hour->count() >= config('services.sms.hourly_limit') => 'global_hour',
                $target->count() >= 5 => 'phone_day',
                $target->where('time', '>', $now - 3600)->count() >= 3 => 'phone_hour',
                $target->where('time', '>', $now - 60)->isNotEmpty() => 'cooldown',
                $source->count() >= 10 => 'ip_hour',
                ! $source->containsStrict('phone', $phone) && $source->unique('phone')->count() >= 4 => 'ip_phones',
                default => null,
            };

            if (! $reason) {
                // Reserve before dispatch. A provider timeout may still mean a paid SMS.
                $day->push(['time' => $now, 'phone' => $phone, 'ip' => $ip]);
                abort_unless(Cache::put(self::key('reservations'), $day->all(), 86400), 503);
            }

            return $reason;
        });

        if ($reason) {
            $this->deny($request, $phone, $type, $reason);
        }

        $request->attributes->set('sms_audit', $this->audit($request));
    }

    private function verificationFailure(Request $request): ?string
    {
        $token = $request->header('X-SMS-Turnstile');
        $secret = config('services.turnstile.secret_key');
        if (! $secret) {
            return 'turnstile_unavailable';
        }
        if (! $token || strlen($token) > 2048) {
            return 'turnstile';
        }

        try {
            $response = Http::asForm()->timeout(6)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $request->ip(),
            ]);

            if (! $response->successful() || ! is_bool($response->json('success'))
                || array_intersect((array) $response->json('error-codes'), ['internal-error', 'invalid-input-secret', 'missing-input-secret', 'bad-request'])) {
                return 'turnstile_unavailable';
            }
            if (! $response->json('success')) {
                return in_array('timeout-or-duplicate', (array) $response->json('error-codes'), true)
                    ? 'turnstile_expired' : 'turnstile';
            }

            return $response->json('action') === 'sms' && $response->json('hostname') === $request->getHost()
                ? null : 'turnstile_mismatch';
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return 'turnstile_unavailable';
        }
    }

    private function logBlock(Request $request, string $phone, string $type, string $reason): void
    {
        $ip = (string) $request->ip();
        $log = [
            'phone' => $phone, 'normalized_phone' => $phone, 'message_type' => $type,
            'channel' => 'esputnik', 'provider_status' => 'BLOCKED', 'success' => false,
            'context' => $this->audit($request) + ['blocked_reason' => $reason],
            'error_message' => $reason,
        ];
        $sourceViolation = in_array($reason, ['turnstile', 'ip_requests', 'ip_hour', 'ip_phones'], true);
        $network = $sourceViolation && SmsBlockedIp::installed() ? SmsIpDirectory::lookup($ip) : null;
        if (! $network || $network['country'] === 'UA' || ! preg_match('/^[A-Z]{2}$/', $network['country'])
            || in_array($network['country'], ['ZZ', 'XX', 'EU', 'AP'], true)) {
            SmsLog::create($log);

            return;
        }

        DB::transaction(function () use ($ip, $phone, $network, $reason, $log) {
            // A unique IP and row lock serialize simultaneous first failures.
            $entry = SmsBlockedIp::query()->lockForUpdate()->firstOrCreate(['ip' => $ip], [
                ...$network, 'reason' => $reason, 'last_phone' => $phone, 'last_blocked_at' => now(),
            ]);
            if (! $entry->wasRecentlyCreated && ! $entry->released_at) {
                $entry->countRepeat($phone);

                return;
            }
            if ($entry->released_at) {
                $entry->released_at = null;
                $entry->blocks++;
                $entry->fill([...$network, 'reason' => $reason, 'last_phone' => $phone, 'last_blocked_at' => now()])->save();
            }
            SmsLog::create($log);
        }, 3);
    }

    private function audit(Request $request): array
    {
        return ['ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 300)];
    }

    private function deny(Request $request, string $phone, string $type, string $reason): never
    {
        // Bound log writes even if a bot rotates numbers without solving the challenge.
        if (RateLimiter::hit(self::key('logs:').$request->ip(), 60) <= 10
            && RateLimiter::hit(self::key('logs'), 60) <= 100) {
            $this->logBlock($request, $phone, $type, $reason);
        }

        $global = str_starts_with($reason, 'global_');
        if (($global || RateLimiter::hit(self::key('denials'), 600) >= 5)
            && Cache::add(self::key('alert:').($global ? $reason : 'abuse'), true, 3600)) {
            $project = config('project.name');
            Log::warning('SMS protection', ['project' => $project, 'reason' => $reason]);
        }

        $this->reject($reason);
    }

    private function reject(string $reason): never
    {
        $captcha = str_starts_with($reason, 'turnstile');
        throw new HttpResponseException(response()->json([
            'ok' => false,
            'message' => $captcha ? 'Не вдалося пройти перевірку. Спробуйте ще раз.' : 'Ліміт SMS вичерпано. Спробуйте пізніше.',
        ], $captcha ? 422 : 429));
    }
}
