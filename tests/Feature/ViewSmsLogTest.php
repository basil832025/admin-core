<?php

namespace Tests\Feature;

use App\Filament\Resources\Shop\SmsLogResource\Pages\ViewSmsLog;
use App\Models\Shop\SmsLog;
use Filament\Infolists\Infolist;
use Tests\TestCase;

class ViewSmsLogTest extends TestCase
{
    public function test_nested_sms_details_and_blocked_records_render_safely(): void
    {
        $page = new ViewSmsLog();
        $record = new SmsLog([
            'context' => ['ip' => '192.0.2.1', 'meta' => ['source' => 'вхід']],
            'provider_payload' => ['phoneNumbers' => ['380000000000']],
            'provider_response' => ['results' => ['status' => '<script>test</script>']],
        ]);
        $list = $page->infolist(Infolist::make($page)->name('infolist')->record($record));
        foreach (['provider_payload', 'provider_response', 'context'] as $field) {
            $entry = $list->getComponent($field);
            $html = $entry->toHtml();
            $this->assertStringNotContainsString('<script>test</script>', $html);
            $this->assertSame($record->$field, json_decode($entry->getState(), true, flags: JSON_THROW_ON_ERROR));
        }

        $blocked = new SmsLog(['context' => ['blocked_reason' => 'phone_hour']]);
        $list = $page->infolist(Infolist::make($page)->name('infolist')->record($blocked));
        $this->assertStringContainsString('phone_hour', $list->getComponent('context')->toHtml());
        $this->assertStringContainsString('—', $list->getComponent('provider_response')->toHtml());
    }
}
