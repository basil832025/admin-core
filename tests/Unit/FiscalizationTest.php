<?php

namespace Tests\Unit;

use App\Models\Shop\CashalotCommandLog;
use App\Models\Shop\CashalotLog;
use App\Models\Shop\Order;
use App\Models\Shop\Prro;
use App\Services\CashalotApiClient;
use App\Services\FiscalizationService;
use Illuminate\Config\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;

final class FiscalizationTest extends TestCase
{
    private Order $order;

    private Prro $register;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('config', new Repository([
            'database' => ['default' => 'isolated', 'connections' => [
                'isolated' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ]],
            'app' => ['cipher' => 'AES-256-CBC', 'key' => random_bytes(32)],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'cashalot' => ['enabled' => true, 'api_url' => 'https://cashalot.test/', 'send_to_consumer' => false],
        ]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        foreach (['Database\Database', 'Encryption\Encryption', 'Cache\Cache', 'Filesystem\Filesystem'] as $name) {
            $app->register("Illuminate\\{$name}ServiceProvider");
        }
        $factory = $this->createStub(\Illuminate\Contracts\Auth\Factory::class);
        $factory->method('guard')->willReturn($this->createStub(\Illuminate\Contracts\Auth\Guard::class));
        $app->instance('auth', $factory);
        $app->boot();
        Http::preventStrayRequests();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['*create_shop_prros_table', '*create_cashalot_logs_table', '*create_cashalot_command_logs_table',
            '*add_consumer_send_fields_to_cashalot_logs_table', '*add_payment_type_and_check_sum_to_cashalot_logs_table',
            '*add_fiscal_providers'] as $name) {
            (require glob(base_path("database/migrations/{$name}.php"))[0])->up();
        }
        DB::statement('CREATE TABLE bs_shop_orders (id INTEGER PRIMARY KEY, deleted_at DATETIME, payment INTEGER, grand_total REAL)');
        DB::table('bs_shop_orders')->insert(['id' => 12, 'payment' => 11, 'grand_total' => 95]);
        $this->order = Order::findOrFail(12);
        $item = new class extends Model {};
        $item->forceFill(['qty' => 2, 'unit_price' => 50, 'title' => 'Product'])->setRelation('product', null);
        $this->order->setRelation('items', new Collection([$item]))->setRelation('lastLiqpayLog', null);
        $this->register = Prro::create(['organization_name' => 'Demo', 'registered_at' => '2026-01-01',
            'provider' => 'checkbox', 'prro_number' => '123', 'checkbox_license' => 'demo-license',
            'checkbox_pin' => 'demo-pin', 'is_test' => true, 'is_active' => true, 'use_for_liqpay' => true]);
    }

    protected function tearDown(): void
    {
        Model::clearBootedModels();
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Application::setInstance(null);
        parent::tearDown();
    }

    private function fakeCheckbox(bool $timeout = false): void
    {
        Http::fake([
            '*/signinPinCode' => Http::response(['access_token' => 'demo-token']),
            '*/cash-registers/info' => Http::response(['id' => 'register', 'fiscal_number' => '123', 'is_test' => true]),
            '*/cashier/shift' => Http::response(['status' => 'OPENED', 'cash_register' => ['fiscal_number' => '123']]),
            '*/receipts/sell' => function ($request) use ($timeout) {
                if ($timeout) {
                    throw new \Illuminate\Http\Client\ConnectionException('timeout');
                }

                return Http::response(['id' => $request['id'], 'total_sum' => 9500,
                    'fiscal_code' => 'F123', 'status' => 'DONE']);
            },
            '*/receipts/*' => fn ($request) => Http::response(['id' => basename($request->url()),
                'total_sum' => 9500, 'fiscal_code' => 'F123', 'status' => 'DONE']),
        ]);
    }

    public function test_sale_is_unique_and_refund_uses_original_register(): void
    {
        $this->fakeCheckbox();
        $service = new FiscalizationService;
        $sale = $service->fiscalizePaidOrder($this->order, ['status' => 'sandbox']);
        self::assertSame('success', $sale->status, json_encode($sale));
        self::assertSame(500, $sale->request_payload['discounts'][0]['value']);
        self::assertSame(2000, $sale->request_payload['goods'][0]['quantity']);
        self::assertSame($sale->id, $service->fiscalizePaidOrder($this->order)->id);
        $this->register->update(['use_for_liqpay' => false]);
        $refund = $service->fiscalizeReturnCheck($this->order, $sale);
        self::assertSame('success', $refund->status);
        self::assertSame($sale->external_id, $refund->request_payload['related_receipt_id']);
        self::assertTrue($refund->request_payload['goods'][0]['is_return']);
        self::assertSame(2, CashalotLog::count());
        self::assertStringNotContainsString('demo-', CashalotCommandLog::all()->toJson());
        self::assertStringNotContainsString('demo-', json_encode(DB::table('bs_shop_prros')->first()));
    }

    public function test_unknown_response_only_triggers_lookup(): void
    {
        $this->fakeCheckbox(true);
        $service = new FiscalizationService;
        $log = $service->fiscalizePaidOrder($this->order);
        self::assertSame('unknown', $log->status, json_encode($log));
        $service->process($log);
        self::assertSame('success', $log->status);
        self::assertSame(1, CashalotCommandLog::where('command', 'receipts/sell')->count());
    }

    public function test_sandbox_cannot_reach_production_checkbox(): void
    {
        $this->register->update(['is_test' => false]);
        $log = (new FiscalizationService)->fiscalizePaidOrder($this->order, ['status' => 'sandbox']);
        self::assertSame('retry', $log->status);
        Http::assertNothingSent();
    }

    public function test_cashalot_uses_original_protocol_without_logging_keys(): void
    {
        $this->register->update(['provider' => 'cashalot', 'protected_key' => 'hidden-value',
            'protected_password' => 'hidden-password', 'certificate_base64' => 'hidden-certificate']);
        Http::fakeSequence()->push(['ErrorCode' => 'Ok', 'ShiftState' => 1, 'NextLocalNum' => 15])
            ->push(['ErrorCode' => 'OK', 'NumFiscal' => 'C123']);
        $log = (new FiscalizationService)->fiscalizePaidOrder($this->order);
        self::assertSame('success', $log->status, json_encode($log));
        Http::assertSent(fn ($request) => $request['Command'] === 'RegisterCheck' && $request['PrivateKey'] === 'hidden-value' && $request['Check']['CHECKHEAD']['TESTING']);
        self::assertStringNotContainsString('hidden-', json_encode(DB::table('bs_cashalot_command_logs')->get()));
    }

    public function test_sevia_bottle_is_a_separate_good_and_shipping_is_excluded(): void
    {
        config(['project.name' => 'duxi']);
        $options = [(object) ['id' => 8, 'price' => 5, 'title' => 'Standard'],
            (object) ['id' => 9, 'price' => 10, 'title' => 'Premium']];
        $meta = \App\Services\SeviaBottles::resolve([], $options);
        self::assertSame(8, $meta['bottle_id']);
        self::assertSame(10.0, \App\Services\SeviaBottles::resolve(['bottle_id' => 9, 'bottle_price' => 1], $options)['bottle_price']);
        $this->fakeCheckbox();
        $item = $this->order->items->first();
        $item->forceFill(['qty' => 1, 'unit_price' => 90]);
        $bottle = clone $item;
        $bottle->forceFill(['title' => $meta['bottle_title'], 'unit_price' => $meta['bottle_price'], 'product_id' => 8]);
        $this->order->items->push($bottle);
        $this->order->forceFill(['shipping_method' => 'nova_post', 'shipping_price' => 70]);
        $payload = (new FiscalizationService)->fiscalizePaidOrder($this->order)->request_payload;
        self::assertCount(2, $payload['goods']);
        self::assertSame(500, $payload['goods'][1]['good']['price']);
        self::assertEmpty($payload['discounts'] ?? []);
        self::assertSame(9500, $payload['payments'][0]['value']);
    }

    public function test_sevia_carrier_quote_does_not_generate_a_fictitious_discount(): void
    {
        config(['project.name' => 'duxi']);
        $this->fakeCheckbox();
        $this->order->forceFill(['shipping_method' => 'nova_post', 'shipping_price' => 70, 'shipping_total' => 70]);
        $log = (new FiscalizationService)->fiscalizePaidOrder($this->order);
        self::assertCount(1, $log->request_payload['goods']);
        self::assertSame(500, $log->request_payload['discounts'][0]['value']);
        self::assertSame(9500, $log->request_payload['payments'][0]['value']);
    }

    public function test_pending_receipt_is_polled_without_another_sale(): void
    {
        Http::fake([
            '*/signinPinCode' => Http::response(['access_token' => 'demo-token']),
            '*/cash-registers/info' => Http::response(['id' => 'reg', 'fiscal_number' => '123', 'is_test' => true]),
            '*/cashier/shift' => Http::sequence()->push(null, 204)->push(['status' => 'OPENED', 'cash_register' => ['fiscal_number' => '123']]),
            '*/shifts' => Http::response(['id' => 'abc', 'status' => 'OPENING'], 202),
            '*/receipts/sell' => fn ($request) => Http::response(['id' => $request['id'], 'status' => 'CREATED'], 201),
            '*/receipts/*' => fn ($request) => Http::response(['id' => basename($request->url()), 'status' => 'DONE',
                'total_sum' => 9500, 'fiscal_code' => 'C123']),
        ]);
        $service = new FiscalizationService;
        $log = $service->fiscalizePaidOrder($this->order);
        self::assertSame('success', $log->status, json_encode($log));
        self::assertSame('C123', $log->num_fiscal);
        self::assertSame(1, CashalotCommandLog::where('command', 'receipts/'.$log->external_id)->count());
        $service->process($log);
        self::assertSame('success', $log->status);
        self::assertSame(1, CashalotCommandLog::where('command', 'shifts')->count());
        self::assertSame(1, CashalotCommandLog::where('command', 'receipts/sell')->count());
    }

    public function test_legacy_sales_and_command_secrets(): void
    {
        $existing = CashalotLog::create(['status' => 'success', 'shop_order_id' => 12, 'payment_type' => 'LiqPay']);
        $service = new FiscalizationService;
        self::assertSame($existing->id, $service->fiscalizePaidOrder($this->order)->id);
        Http::assertNothingSent();
        $command = CashalotCommandLog::create(['command' => 'example', 'request_payload' => [
            'Password' => 'hidden', 'PrivateKey' => 'hidden', 'nested' => ['Certificate' => 'hidden'], 'NumFiscal' => 'test']]);
        self::assertStringNotContainsString('hidden', $command->fresh()->toJson());
        self::assertSame('test', $command->fresh()->request_payload['NumFiscal']);
        $this->expectException(\LogicException::class);
        $service->fiscalizeReturnCheck($this->order, $existing);
    }

    public function test_checkbox_shift_checks_register_and_preserves_signed_service_amount(): void
    {
        Http::fake([
            '*/signinPinCode' => Http::response(['access_token' => 'demo-token']),
            '*/cash-registers/info' => Http::response(['id' => 'reg', 'fiscal_number' => '123', 'is_test' => true]),
            '*/cashier/shift' => Http::response(['id' => 's', 'status' => 'OPENED', 'cash_register' => ['fiscal_number' => '123']]),
            '*/receipts/service' => Http::response(['id' => 'r', 'status' => 'DONE']),
            '*/shifts/s/close' => Http::response(['id' => 's', 'status' => 'CLOSED', 'z_report' => ['id' => 'z']]),
        ]);
        $client = new \App\Services\CheckboxApiClient($this->register);
        $client->command('RegisterCheck:ServiceIssue', ['service_issue_sum' => '12.34']);
        Http::assertSent(fn ($request) => data_get($request->data(), 'payment.value') === -1234);
        self::assertSame('z', $client->command('CloseShift')['z_report']['id']);
    }

    public function test_inconsistent_payment_cannot_create_a_receipt(): void
    {
        $receipt = (new FiscalizationService)->fiscalizePaidOrder($this->order, ['amount' => 5, 'currency' => 'UAH']);
        self::assertSame('failed', $receipt->status);
        self::assertSame('INVALID_CHECK', $receipt->error_code);
        Http::assertNothingSent();
    }

    public function test_cashalot_delivery_failure_does_not_cancel_sale(): void
    {
        config(['cashalot.send_to_consumer' => true]);
        $this->register->update(['provider' => 'cashalot', 'protected_key' => 'demo-key',
            'protected_password' => 'demo-password', 'certificate_base64' => 'cert']);
        Http::fakeSequence()->push(['ErrorCode' => 'Ok', 'ShiftState' => 1, 'NextLocalNum' => 15])
            ->push(['ErrorCode' => 'OK', 'NumFiscal' => 'SALE']);
        CashalotLog::updating(function ($log) {
            if ($log->consumer_status === 'skipped') {
                throw new \RuntimeException('Simulated delivery failure');
            }
        });
        $service = new FiscalizationService;
        $log = $service->fiscalizePaidOrder($this->order);
        self::assertSame('success', $log->fresh()->status);
        self::assertSame('failed', $log->fresh()->consumer_status);
        self::assertSame($log->id, $service->fiscalizePaidOrder($this->order)->id);
        Http::assertSentCount(2);
    }

    public function test_editing_legacy_cashalot_preserves_credentials_without_uploaded_files(): void
    {
        $this->register->update(['provider' => 'cashalot', 'key_base64' => 'legacy-key',
            'key_password' => 'legacy-password', 'certificate_base64' => 'legacy-cert']);
        $data = \App\Filament\Resources\Shop\PrroResource::prepareFormData([
            'organization_name' => 'Renamed', 'key_password' => '', 'key_path' => null, 'certificate_path' => null,
        ], $this->register);
        $this->register->update($data);
        $config = app(\App\Services\PrroConfigService::class)->getForCashalot();
        self::assertSame('legacy-key', $config['key']);
        self::assertSame('legacy-password', $config['password']);
        self::assertSame('legacy-cert', $config['certificate']);
    }

    public function test_open_shift_rejection_is_visible_without_credentials(): void
    {
        Http::fake([
            '*/signinPinCode' => Http::response(['access_token' => 'demo-token']),
            '*/cash-registers/info' => Http::response(['id' => 'reg', 'fiscal_number' => '123', 'is_test' => true]),
            '*/cashier/shift' => Http::response(null, 204),
            '*/shifts' => Http::response(['message' => 'Касу заблоковано demo-license demo-pin demo-token', 'private' => 'hidden'], 400),
        ]);
        try {
            (new \App\Services\CheckboxApiClient($this->register))->command('OpenShift');
            self::fail('Expected Checkbox rejection');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Касу заблоковано', $e->getMessage());
            self::assertStringNotContainsString('demo-', $e->getMessage());
            self::assertSame($e->getMessage(), CashalotCommandLog::where('command', 'shifts')->sole()->error_message);
            self::assertStringNotContainsString('hidden', CashalotCommandLog::all()->toJson());
        }
    }

    public function test_rejection_inspection_reads_existing_receipt_only(): void
    {
        Http::fake([
            '*/signinPinCode' => Http::response(['access_token' => 'demo-token']),
            '*/cash-registers/info' => Http::response(['id' => 'reg', 'fiscal_number' => '123', 'is_test' => true]),
            '*/receipts/old-id' => Http::response(['id' => 'old-id', 'status' => 'ERROR',
                'transaction' => ['response_error_message' => 'Rejected demo-token', 'response_data' => 'hidden']]),
        ]);
        $log = CashalotLog::create(['provider' => 'checkbox', 'status' => 'failed', 'shop_order_id' => 12,
            'prro_id' => $this->register->id, 'register_number' => '123', 'external_id' => 'old-id',
            'response_payload' => ['status' => 'ERROR']]);
        (new FiscalizationService)->inspectRejection($log);
        self::assertSame('Rejected ***', $log->fresh()->error_message);
        self::assertSame('failed', $log->status);
        self::assertSame('Rejected ***', CashalotCommandLog::where('command', 'receipts/old-id')->sole()->error_message);
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'receipts/sell'));
    }

    public function test_rejection_reads_separate_checkbox_transaction_without_saving_signed_data(): void
    {
        $id = 'b9a84d59-20d6-4391-9535-86bfca29df63';
        Http::fake([
            '*/signinPinCode' => Http::response(['access_token' => 'demo-token']),
            '*/cash-registers/info' => Http::response(['id' => 'reg', 'fiscal_number' => '123', 'is_test' => true]),
            '*/receipts/old-id' => Http::response(['id' => 'old-id', 'status' => 'ERROR', 'transaction_id' => $id]),
            '*/transactions/'.$id => Http::response(['id' => $id, 'response_status' => 'REJECTED',
                'response_error_message' => 'Reason demo-token', 'response_data' => 'hidden']),
        ]);
        $log = CashalotLog::create(['provider' => 'checkbox', 'status' => 'failed', 'shop_order_id' => 12,
            'prro_id' => $this->register->id, 'register_number' => '123', 'external_id' => 'old-id',
            'response_payload' => ['status' => 'ERROR']]);
        self::assertSame('Reason ***', (new FiscalizationService)->inspectRejection($log));
        self::assertSame('REJECTED', $log->fresh()->response_payload['transaction']['response_status']);
        self::assertStringNotContainsString('hidden', $log->fresh()->toJson().CashalotCommandLog::all()->toJson());
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_ends_with($r->url(), 'transactions/'.$id));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'receipts/sell'));
    }

    public function test_cashalot_diagnoses_gap_without_resubmitting_sale(): void
    {
        $this->register->update(['provider' => 'cashalot', 'protected_key' => 'demo-key',
            'protected_password' => 'demo-password', 'certificate_base64' => 'cert']);
        $state = ['ErrorCode' => 'Ok', 'ShiftState' => 1, 'NextLocalNum' => 1589, 'OfflineSeed' => 'private-seed'];
        $sequence = Http::fakeSequence()->push($state)
            ->push(['ErrorCode' => 'CheckLocalNumberInvalid', 'NumFiscal' => 'unexpected',
                'ErrorMessage' => 'Некоректний локальний номер документа 1589. Номер документа повинен дорівнювати 1592'])
            ->push($state);
        foreach ([1589, 1590, 1591] as $n) {
            $sequence->push(['ErrorCode' => 'Ok', 'DocClass' => 'Check', 'NumFiscal' => "F$n"]);
        }
        $service = new FiscalizationService;
        $log = $service->fiscalizePaidOrder($this->order);
        self::assertSame('unknown', $log->status);
        self::assertStringContainsString('F1591', $log->error_message);
        $service->process($log, true);
        self::assertSame($log->id, $service->fiscalizePaidOrder($this->order)->id);
        Http::assertSentCount(6);
        self::assertSame([1589, 1590, 1591], CashalotCommandLog::where('command', 'DocumentInfoByLocalNum')
            ->orderBy('id')->get()->map(fn ($row) => $row->request_payload['NumLocal'])->all());
        self::assertStringNotContainsString('private-seed', json_encode(DB::table('bs_cashalot_command_logs')->get()));
    }

    public function test_cleanup_requires_explicit_safe_state_and_rechecks_afterwards(): void
    {
        $closed = ['ErrorCode' => 'Ok', 'ShiftState' => 0, 'NextLocalNum' => 1589];
        $safe = $closed + ['OfflineDocumentsPresent' => false];
        Http::fakeSequence()->push(['ShiftState' => 1] + $safe)->push($closed)
            ->push(['OfflineDocumentsPresent' => true] + $closed)->push($safe)->push($safe)
            ->push(['ErrorCode' => 'Ok'])->push(['NextLocalNum' => 1592] + $safe);
        $api = new CashalotApiClient(['numfiscal' => '123']);
        for ($i = 0; $i < 3; $i++) {
            try {
                $api->previewSynchronization();
                self::fail('Unsafe Cleanup');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('заблоковано', $e->getMessage());
            }
        }
        self::assertSame(1592, $api->synchronize($api->previewSynchronization(), true)['NextLocalNum']);
        self::assertSame(1, CashalotCommandLog::where('command', 'Cleanup')->count());
        Http::assertSent(fn ($r) => $r['Command'] === 'Cleanup' && $r['Remove'] === false);
    }

    public function test_cashalot_blocks_concurrent_commands_and_incomplete_precheck(): void
    {
        $api = new CashalotApiClient(['numfiscal' => '123']);
        $lock = \Illuminate\Support\Facades\Cache::lock('cashalot:'.config('project.name').':123', 60);
        self::assertTrue($lock->get());
        Http::fakeSequence()->push(['ErrorCode' => 'Ok']);
        try {
            $api->openShift();
            self::fail('Concurrent shift operation');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('зайнята', $e->getMessage());
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
        try {
            $api->registerCheck([]);
            self::fail('Missing state');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('стан ПРРО', $e->getMessage());
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => $r['Command'] === 'RegisterCheck');
    }

    private function mismatchResponses(): array
    {
        $state = ['ErrorCode' => 'InconsistentRegistrarState', 'ShiftState' => 0, 'NextLocalNum' => 0,
            'OfflineDocumentsPresent' => false,
            'ErrorMessage' => 'NextLocalNum - локальний 1589, на сервері: 1592 + кількість офлайн документів: 0'];
        $doc = ['ErrorCode' => 'Ok', 'Revoked' => false, 'Storned' => false];

        return [
            $state,
            $doc + ['NumFiscal' => '8547699807', 'DocClass' => 'ZRep', 'CheckDocType' => 'SaleGoods'],
            $doc + ['NumFiscal' => '8547699814', 'DocClass' => 'Check', 'CheckDocType' => 'CloseShift'],
            $doc + ['NumFiscal' => '8554453974', 'DocClass' => 'Check', 'CheckDocType' => 'OpenShift'],
            ['ErrorCode' => 'Ok', 'Shifts' => [['OpenShiftFiscalNum' => '8554453974',
                'Closed' => null, 'CloseShiftFiscalNum' => null, 'Testing' => false]]],
            $state,
            ['ErrorCode' => 'Ok'],
            ['ErrorCode' => 'Ok', 'ShiftState' => 0, 'NextLocalNum' => 1594, 'OfflineDocumentsPresent' => false],
        ];
    }

    public function test_cashalot_verified_shift_recovery(): void
    {
        $sequence = Http::fakeSequence();
        foreach (array_merge(array_slice($this->mismatchResponses(), 0, 6), $this->mismatchResponses()) as $response) {
            $sequence->push($response);
        }
        $api = new CashalotApiClient(['numfiscal' => '4001401122']);
        $preview = $api->previewSynchronization();
        self::assertSame('8554453974', $preview['Documents'][1591]['Fiscal']);
        self::assertTrue($preview['WasOpen']);
        Http::assertNotSent(fn ($r) => $r['Command'] === 'Cleanup');
        $result = $api->synchronize(json_decode(json_encode($preview), true), true);
        self::assertSame('ZRep', $result['Documents'][1589]['Type']);
        self::assertSame(1594, $result['NextLocalNum']);
        $checks = ['TransactionsRegistrarState', 'DocumentInfoByLocalNum', 'DocumentInfoByLocalNum',
            'DocumentInfoByLocalNum', 'Shifts', 'TransactionsRegistrarState'];
        self::assertSame([...$checks, ...$checks, 'Cleanup', 'TransactionsRegistrarState'],
            CashalotCommandLog::orderBy('id')->pluck('command')->all());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blockedRecoveryCases')]
    public function test_cashalot_blocks_unverified_recovery(string $case): void
    {
        $responses = $this->mismatchResponses();
        $first = array_slice($responses, 0, 6);
        switch ($case) {
            case 'document': $responses[1]['NumFiscal'] = '999'; break;
            case 'offline': $responses[0]['OfflineDocumentsPresent'] = true; break;
            case 'count': $responses[0]['ErrorMessage'] .= '1'; break;
            case 'sale': $responses[1]['DocClass'] = 'Check'; break;
            case 'revoked': $responses[2]['Revoked'] = true; break;
            case 'history': $responses[4]['Shifts'][0]['OpenShiftFiscalNum'] = '999'; break;
            case 'changed': $responses[5]['ErrorMessage'] = str_replace('1592', '1593', $responses[5]['ErrorMessage']); break;
        }
        $sequence = Http::fakeSequence();
        foreach (array_merge($first, $responses) as $response) {
            $sequence->push($response);
        }
        $api = new CashalotApiClient(['numfiscal' => '4001401122']);
        $preview = $api->previewSynchronization();
        if ($case === 'wrong') {
            $api = new CashalotApiClient(['numfiscal' => '456']);
        }
        try {
            $api->synchronize($preview, $case !== 'consent');
            self::fail('Unexpected recovery');
        } catch (\RuntimeException $e) {
            self::assertSame(\RuntimeException::class, get_class($e));
        }
        Http::assertNotSent(fn ($r) => $r['Command'] === 'Cleanup');
    }

    public static function blockedRecoveryCases(): array
    {
        return array_map(fn ($case) => [$case], ['offline', 'count', 'sale', 'revoked', 'history', 'changed', 'wrong', 'consent', 'document']);
    }

    private function rejectedSale(): CashalotLog
    {
        $this->register->update(['provider' => 'cashalot', 'protected_key' => 'demo-key',
            'protected_password' => 'demo-password', 'certificate_base64' => 'cert']);
        return CashalotLog::create([
            'provider' => 'cashalot', 'operation' => 'sale', 'shop_order_id' => $this->order->id,
            'prro_id' => $this->register->id, 'register_number' => '123', 'test_mode' => true,
            'external_id' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'unknown',
            'error_code' => 'ShiftNotOpened', 'check_sum' => 95, 'payment_type' => 'LiqPay',
            'response_payload' => ['ErrorCode' => 'ShiftNotOpened', 'NumLocal' => 0, 'Offline' => false],
            'request_payload' => ['CHECKHEAD' => ['TESTING' => true, 'DOCTYPE' => 'SaleGoods', 'DOCSUBTYPE' => 'CheckGoods'],
                'CHECKTOTAL' => ['SUM' => 95], 'CHECKBODY' => [['SUM' => 95]], 'CHECKPAY' => [['SUM' => 95]]],
        ])->fresh();
    }

    public function test_reviewed_sale_reuses_payload_and_blocks_replay(): void
    {
        $log = $this->rejectedSale();
        $review = $log->reviewFingerprint();
        Http::fakeSequence()->push(['ErrorCode' => 'Ok', 'NextLocalNum' => 1594, 'ShiftState' => 1])
            ->push(['ErrorCode' => 'Ok', 'NumFiscal' => 'F123']);
        $service = new FiscalizationService;
        $service->resubmitReviewed($log, $review);
        self::assertSame('success', $log->fresh()->status);
        Http::assertSent(fn ($r) => $r['Command'] === 'RegisterCheck' && ! $r['AutoOpenShift']
            && $r['UID'] === $log->external_id && $r['Check'] === $log->request_payload);
        self::assertSame(['review:ShiftNotOpened', 'resubmit', 'email'], DB::table('bs_shop_fiscal_attempts')->orderBy('id')->pluck('action')->all());
        $this->expectException(\LogicException::class);
        $service->resubmitReviewed($log, $review);
    }

    public function test_closed_shift_never_queues_reviewed_sale(): void
    {
        $log = $this->rejectedSale();
        Http::fakeSequence()->push(['ErrorCode' => 'Ok', 'NextLocalNum' => 1594, 'ShiftState' => 0]);
        try {
            (new FiscalizationService)->resubmitReviewed($log, $log->reviewFingerprint());
            self::fail('Closed shift');
        } catch (\LogicException $e) {
            self::assertStringContainsString('закрито', $e->getMessage());
        }
        self::assertSame('unknown', $log->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_ambiguous_response_cannot_be_resubmitted(): void
    {
        $log = $this->rejectedSale();
        Http::fakeSequence()->push(['ErrorCode' => 'Ok', 'NextLocalNum' => 1594, 'ShiftState' => 1])
            ->pushStatus(504);
        (new FiscalizationService)->resubmitReviewed($log, $log->reviewFingerprint());
        self::assertSame('unknown', $log->refresh()->status);
        self::assertFalse($log->canResubmitCashalot());
    }

    public function test_duplicate_order_is_blocked_before_contacting_cashalot(): void
    {
        $log = $this->rejectedSale();
        $other = $log->replicate();
        $other->external_id = (string) \Illuminate\Support\Str::uuid();
        $other->status = 'success';
        $other->save();
        Http::fake();
        try {
            (new FiscalizationService)->resubmitReviewed($log, $log->reviewFingerprint());
            self::fail('Duplicate order');
        } catch (\LogicException $e) {
            self::assertStringContainsString('інший чек', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_cashalot_x_report_reads_open_shift_without_closing_it(): void
    {
        Http::fakeSequence()->push(['ErrorCode' => 'Ok', 'ShiftState' => 1, 'NextLocalNum' => 1595])
            ->push(['ErrorCode' => 'Ok', 'ShiftOpened' => '2026-12-29T09:00:00+02:00',
                'Visualization' => base64_encode('X-звіт'), 'Totals' => [
                    'ZREPREALIZ' => ['SUM' => 2179.30, 'ORDERSCNT' => 2, 'PAYFORMS' => [
                        ['PAYFORMNM' => 'Картка', 'SUM' => 2000], ['PAYFORMNM' => 'Готівка', 'SUM' => 179.30]]],
                    'ZREPRETURN' => ['SUM' => 20, 'ORDERSCNT' => 1, 'PAYFORMS' => [['PAYFORMNM' => 'Картка', 'SUM' => 20]]],
                    'ZREPBODY' => ['SERVICEINPUT' => 50, 'SERVICEOUTPUT' => 10],
                ]]);
        $report = (new CashalotApiClient(['numfiscal' => '123']))->xReport();
        self::assertSame(217930, $report['sales']);
        self::assertSame(2000, $report['payments'][0]['returns']);
        self::assertSame(5000, $report['in']);
        self::assertSame('X-звіт', $report['text']);
        self::assertSame(['TransactionsRegistrarState', 'LastShiftTotals'],
            CashalotCommandLog::orderBy('id')->pluck('command')->all());
    }

    public function test_cashalot_x_report_skips_closed_shift(): void
    {
        Http::fakeSequence()->push(['ErrorCode' => 'Ok', 'ShiftState' => 0, 'NextLocalNum' => 1595]);
        try {
            (new CashalotApiClient(['numfiscal' => '123']))->xReport();
            self::fail('Closed shift');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('відкритої зміни', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_checkbox_x_report_preserves_kopecks(): void
    {
        Http::fakeSequence()->push(['access_token' => 'demo'])
            ->push(['id' => 'register', 'fiscal_number' => '123', 'is_test' => true])
            ->push(['id' => 'S1', 'status' => 'OPENED', 'cash_register' => ['fiscal_number' => '123']])
            ->push(['shift_id' => 'S1', 'is_z_report' => false, 'sell_receipts_count' => 1, 'return_receipts_count' => 0,
                'payments' => [['label' => 'Картка', 'sell_sum' => 217930, 'return_sum' => 0, 'service_in' => 0, 'service_out' => 0]]], 201);
        $report = (new \App\Services\CheckboxApiClient($this->register))->command('XReport');
        self::assertSame(217930, $report['sales']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/v1/reports'));
        Http::assertSentCount(4);
    }

    public function test_cashalot_shift_times_match_current_id(): void
    {
        Http::fakeSequence()->push(['ErrorCode' => 'Ok', 'ShiftState' => 0, 'ShiftId' => 12])
            ->push(['ErrorCode' => 'Ok', 'Shifts' => [
                ['ShiftId' => 11, 'Opened' => 'wrong'],
                ['ShiftId' => 12, 'Opened' => '2026-12-29T07:00:00Z', 'Closed' => '2026-12-29T20:01:02+02:00'],
            ]]);
        $data = (new CashalotApiClient(['numfiscal' => '123']))->stateWithShiftTimes();
        $view = \App\Support\Presenters\PrroStatusPresenter::present($data, 'cashalot', '123', false);
        self::assertSame(['29.12.2026 09:00:00', '29.12.2026 20:01:02'], array_values($view['times']));
        Http::assertSentCount(2);
    }

    public function test_checkbox_uses_closed_shift_for_selected_register_only(): void
    {
        Http::fakeSequence()->push(['access_token' => 'demo'])
            ->push(['id' => 'reg', 'fiscal_number' => '123', 'is_test' => true, 'has_shift' => false])
            ->push(['full_name' => 'Demo'])->push(['online' => true])->push([], 204)
            ->push(['results' => [
                ['cash_register' => ['id' => 'other'], 'status' => 'CLOSED', 'closed_at' => 'wrong'],
                ['cash_register' => ['id' => 'reg'], 'status' => 'CLOSED', 'closed_at' => '2026-12-29T18:01:02Z'],
            ]]);
        $data = (new \App\Services\CheckboxApiClient($this->register))->command('TransactionsRegistrarState');
        self::assertSame('2026-12-29T18:01:02Z', $data['closed_at']);
    }

    public function test_shift_history_only_saves_confirmed_events_for_this_register(): void
    {
        $opened = ['status' => 'OPENED', 'shift_id' => 'abc', 'opened_at' => '2026-12-29T09:00:00Z'];
        CashalotCommandLog::recordShiftState($this->register, 'CloseShift', $opened);
        CashalotCommandLog::recordShiftState($this->register, 'TransactionsRegistrarState', $opened);
        CashalotCommandLog::recordShiftState($this->register, 'OpenShift', ['ErrorCode' => 'EXCEPTION'] + $opened);
        self::assertNull(CashalotCommandLog::lastShiftState($this->register));
        CashalotCommandLog::recordShiftState($this->register, 'OpenShift', $opened + ['Password' => 'hidden']);
        $event = CashalotCommandLog::lastShiftState($this->register);
        self::assertSame('ShiftOpened', $event->command);
        self::assertArrayNotHasKey('Password', $event->response_payload);
        CashalotCommandLog::recordShiftState($this->register, 'CloseShift',
            ['status' => 'CLOSED', 'closed_at' => '2026-12-29T15:00:00Z'] + $opened);
        self::assertSame('ShiftClosed', CashalotCommandLog::lastShiftState($this->register)->command);
        $this->register->prro_number = 'other';
        self::assertNull(CashalotCommandLog::lastShiftState($this->register));
    }

    public function test_cashalot_cleanup_requires_verified_closed_state_for_history(): void
    {
        $this->register->provider = 'cashalot';
        CashalotCommandLog::recordShiftState($this->register, 'Cleanup', ['ErrorCode' => 'InconsistentRegistrarState', 'ShiftState' => 0]);
        self::assertNull(CashalotCommandLog::lastShiftState($this->register));
        CashalotCommandLog::recordShiftState($this->register, 'Cleanup', ['ErrorCode' => 'Ok', 'ShiftState' => 0, 'ShiftId' => 123]);
        self::assertSame('ShiftClosed', CashalotCommandLog::lastShiftState($this->register)->command);
    }
}
