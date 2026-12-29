<?php

namespace Tests\Unit;

use App\Support\Presenters\PrroStatusPresenter;
use PHPUnit\Framework\TestCase;

final class PrroStatusTest extends TestCase
{
    public function test_closed_shift_with_report(): void
    {
        $status = PrroStatusPresenter::present(['ErrorCode' => 'Ok', 'ShiftState' => 0, 'Closed' => false,
            'ZRepPresent' => true, 'NextLocalNum' => 1612, 'OfflineDocumentsPresent' => false,
            'LicenseExpiration' => '2027-04-16T00:00:00'], 'cashalot', '123', false);
        self::assertSame('Зміна закрита', $status['title']);
        self::assertSame('Сформовано', $status['rows']['Z-звіт']);
        self::assertSame('Черга порожня', $status['rows']['Офлайн-документи']);
        self::assertSame('16.04.2027', $status['rows']['Дата завершення ліцензії']);
    }

    public function test_error_zeroes_do_not_indicate_a_closed_shift(): void
    {
        $status = PrroStatusPresenter::present(['ErrorCode' => 'InconsistentRegistrarState',
            'ShiftState' => 0, 'NextLocalNum' => 0], 'cashalot', '123', false);
        self::assertSame('danger', $status['color']);
        self::assertStringContainsString('не підтверджено', $status['hint']);
        self::assertArrayNotHasKey('Наступний номер документа', $status['rows']);
    }

    public function test_z_report_does_not_close_shift(): void
    {
        $status = PrroStatusPresenter::present(['ErrorCode' => 'Ok', 'ShiftState' => 1,
            'ZRepPresent' => true, 'OfflineDocumentsPresent' => true], 'cashalot', '123', false);
        self::assertSame('Зміна ще відкрита', $status['title']);
        self::assertSame('warning', $status['color']);
        self::assertNotEmpty($status['warnings']);
    }

    public function test_checkbox_displays_signature_separately(): void
    {
        $status = PrroStatusPresenter::present(['status' => 'OPENED', 'online' => false], 'checkbox', '123', true);
        self::assertSame('Зміна відкрита', $status['title']);
        self::assertSame('Немає зв’язку', $status['rows']['Підпис']);
        self::assertArrayNotHasKey('Z-звіт', $status['rows']);
    }
}
