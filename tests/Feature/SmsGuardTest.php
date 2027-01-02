<?php

namespace Tests\Feature;

use App\Models\Shop\SmsLog;
use App\Services\Sms\SmsGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SmsGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'project.name' => '3piroga', 'cache.default' => 'array', 'cache.limiter' => 'array',
            'database.default' => 'sms_test',
            'database.connections.sms_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'services.turnstile.secret_key' => 'test',
            'services.sms.alert_email' => 'admin@example.test',
            'services.sms.daily_limit' => 150, 'services.sms.hourly_limit' => 30,
            'logging.default' => 'null',
        ]);
        DB::statement('create table bs_sms_logs (id integer primary key, phone, normalized_phone, message_type, channel, provider_status, success, context, error_message, created_at, updated_at)');
        Http::preventStrayRequests();
        Http::fake(['challenges.cloudflare.com/*' => fn ($request) => Http::response([
            'success' => $request['response'] === 'test', 'hostname' => 'example.test', 'action' => 'sms',
        ])]);
        Mail::fake();
    }

    private function attempt(int $number = 1, int $ip = 1, string $token = 'test', string $type = 'login'): ?string
    {
        $request = Request::create('https://example.test/', 'POST', [], [], [], [
            'REMOTE_ADDR' => '192.0.2.'.$ip, 'HTTP_X_SMS_TURNSTILE' => $token,
        ]);
        try {
            app(SmsGuard::class)->authorize($request, sprintf('38050000%04d', $number), $type);
            return null;
        } catch (HttpResponseException $e) {
            $this->assertContains($e->getResponse()->status(), [422, 429]);
            return SmsLog::latest('id')->firstOrFail()->context['blocked_reason'];
        }
    }

    public function test_shared_rolling_phone_limits(): void
    {
        $this->assertNull($this->attempt());
        $this->assertSame('cooldown', $this->attempt(ip: 2));
        foreach (['register', 'password_reset'] as $type) {
            $this->travel(61)->seconds();
            $this->assertNull($this->attempt(type: $type));
        }
        $this->assertSame('phone_hour', $this->attempt(ip: 3));
        $this->travel(61)->minutes();
        $this->assertNull($this->attempt());
        $this->travel(61)->seconds();
        $this->assertNull($this->attempt());
        $this->assertSame('phone_day', $this->attempt());
        $this->travel(25)->hours();
        $this->assertNull($this->attempt());
    }

    public function test_source_and_global_limits(): void
    {
        foreach (range(1, 4) as $number) {
            $this->assertNull($this->attempt($number));
        }
        $this->assertSame('ip_phones', $this->attempt(5));
        config(['services.sms.hourly_limit' => 4, 'services.sms.daily_limit' => 5]);
        $this->assertSame('global_hour', $this->attempt(5, 2));
        $this->travel(61)->minutes();
        $this->assertNull($this->attempt(5, 2));
        $this->assertSame('global_day', $this->attempt(6, 3));
    }

    public function test_challenge_and_project_scope(): void
    {
        $this->assertSame('turnstile', $this->attempt(token: ''));
        $this->assertSame('192.0.2.1', SmsLog::first()->context['ip']);
        Http::assertNothingSent();
        $this->assertSame('turnstile', $this->attempt(token: 'invalid'));
        config(['project.name' => 'duxi']);
        $this->assertSame('turnstile', $this->attempt(token: ''));
        Http::assertSentCount(1);
    }

    public function test_projects_do_not_share_limits_or_codes(): void
    {
        config(['services.sms.daily_limit' => 1]);
        $firstKey = SmsGuard::key('login_sms:380500000001');
        $this->assertNull($this->attempt());
        $this->assertSame('global_day', $this->attempt(2));
        config(['project.name' => 'duxi']);
        $this->assertNotSame($firstKey, SmsGuard::key('login_sms:380500000001'));
        $this->assertNull($this->attempt());
        $this->assertSame('global_day', $this->attempt(2));
        config(['project.name' => 'another', 'services.sms.daily_limit' => 2]);
        $this->assertNull($this->attempt());
        $this->assertNull($this->attempt(2));
        $this->assertSame('global_day', $this->attempt(3));
    }

    public function test_repeated_blocks_and_global_limits_do_not_send_email(): void
    {
        Mail::swap($mailer = \Mockery::mock());
        $mailer->shouldReceive('raw')->never();
        foreach (range(1, 7) as $i) {
            $this->assertSame('turnstile', $this->attempt(token: ''));
        }
        config(['services.sms.daily_limit' => 0]);
        $this->assertSame('global_day', $this->attempt(2, 2));
        $this->assertSame(8, SmsLog::where('provider_status', 'BLOCKED')->count());
        app()->terminate();
    }
}
