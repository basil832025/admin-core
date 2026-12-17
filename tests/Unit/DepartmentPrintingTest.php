<?php

namespace Tests\Unit;

use App\Models\Department;
use App\Models\PrintOperationProfile;
use App\Models\Setting;
use App\Models\User;
use App\Services\Printing\PrintOperationService;
use App\Services\PrintNode\PrintNodeService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class DepartmentPrintingTest extends TestCase
{
    #[RunInSeparateProcess]
    public function test_transfer_and_employee_routing_are_isolated(): void
    {
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        $app->instance('config', new Repository(['project' => ['name' => '3piroga']]));
        $app->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
        $db = new Manager($app);
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->bootEloquent();
        $app->instance('db', $db->getDatabaseManager());
        $connection = $db->getConnection();
        $app->instance('db.schema', $connection->getSchemaBuilder());
        $connection->unprepared('
            CREATE TABLE bs_settings (id INTEGER PRIMARY KEY, admin_settings TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE bs_departments (id INTEGER PRIMARY KEY, name TEXT, api_key TEXT, api_base_url TEXT,
                printer_selector TEXT, is_active INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT);
            CREATE TABLE bs_print_operation_profiles (id INTEGER PRIMARY KEY, department_id INTEGER,
                operation_code TEXT, is_active INTEGER, created_at TEXT, updated_at TEXT);
        ');
        Setting::create(['admin_settings' => ['printservice' => ['api_key' => 'old', 'enabled' => true]]]);
        $profile = PrintOperationProfile::create(['operation_code' => 'kitchen', 'is_active' => true]);
        $service = new PrintNodeService();
        self::assertSame('old', $service->getApiKey());

        $first = Department::createWithPrintSettings([
            'name' => 'A', 'import_key' => true, 'api_base_url' => 'https://a.test', 'printer_selector' => 'A1',
        ]);
        $second = Department::createWithPrintSettings([
            'name' => 'B', 'api_key' => 'new', 'api_base_url' => 'https://b.test', 'printer_selector' => 'B1',
        ]);
        self::assertSame($first->id, $profile->fresh()->department_id);
        self::assertNull(Setting::admin('printservice.api_key'));
        self::assertTrue(Setting::admin('printservice.enabled'));
        self::assertArrayNotHasKey('api_key', $first->toArray());
        self::assertNotSame('old', $first->getRawOriginal('api_key'));

        $user = new User();
        $auth = $this->createMock(Factory::class);
        $guard = $this->createMock(\Illuminate\Contracts\Auth\Guard::class);
        $guard->method('user')->willReturn($user);
        $auth->method('guard')->with('admin')->willReturn($guard);
        $app->instance(Factory::class, $auth);
        $operations = $app->make(PrintOperationService::class);
        $user->setRelation('department', $first->fresh());
        self::assertTrue($operations->hasActiveProfile('kitchen'));
        self::assertSame('old', $service->getApiKey());
        $user->setRelation('department', $second->fresh());
        self::assertFalse($operations->hasActiveProfile('kitchen'));
        self::assertSame('new', $service->getApiKey());
        self::assertSame('https://b.test/api/print/v1', $service->getBaseUrl());
        self::assertSame('B1', $service->defaultPrinterSelector());
        self::assertSame('Order', $service->resolvePrinterSelector(null, 'Order'));

        $second->is_active = false;
        $user->setRelation('department', $second);
        try {
            $service->getApiKey();
            self::fail('An inactive department must not print.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('активный отдел', $e->getMessage());
        }

        config(['project.name' => 'duxi']);
        self::assertFalse(Department::routesPrinting());
        self::assertTrue($operations->hasActiveProfile('kitchen'));
        config(['project.name' => '3piroga']);

        $user->setRelation('department', null);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('активный отдел');
        $service->getApiKey();
    }
}
