<?php

namespace App\Filament\Resources\Shop\CashalotLogResource\Pages;

use App\Filament\Resources\Shop\CashalotLogResource;
use App\Models\Shop\CashalotLog;
use App\Services\FiscalizationService;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Filament\Resources\Pages\ListRecords;

class ListCashalotLogs extends ListRecords
{
    protected static string $resource = CashalotLogResource::class;

    #[Locked]
    public array $reviewedSales = [];

    #[Locked]
    public array $pendingSales = [];

    #[Locked]
    public int $processedSales = 0;

    public function getSubheading(): ?string
    {
        return $this->pendingSales
            ? "Cashalot · Успішно: {$this->processedSales}. Залишилось: ".count($this->pendingSales).'. Не закривайте сторінку.'
            : null;
    }

    public function processNextSale(): void
    {
        abort_unless(CashalotLogResource::canViewAny() && CashalotLog::allowed('fiscal_retry'), 403);
        $item = array_shift($this->pendingSales);
        if (! $item) {
            return;
        }

        try {
            $log = CashalotLog::findOrFail($item['id']);
            app(FiscalizationService::class)->resubmitReviewed($log, $item['fingerprint']);
            if ($log->refresh()->status !== 'success' || ! $log->num_fiscal) {
                throw new \LogicException($log->error_message ?: 'Немає підтвердження реєстрації. Звірте журнал.');
            }
        } catch (\Throwable $e) {
            $remaining = count($this->pendingSales);
            $this->pendingSales = [];
            Notification::make()->danger()->persistent()
                ->title("Зупинено на замовленні №{$item['order']}. Успішно: {$this->processedSales}. Не розпочато: $remaining.")
                ->body(get_class($e) === \LogicException::class ? $e->getMessage() : 'Звірте стан чека та журнал команд перед наступною спробою.')
                ->send();

            return;
        }

        $this->processedSales++;
        if ($this->pendingSales) {
            $this->js('$wire.processNextSale()');
        } else {
            Notification::make()->success()->title("Фіскалізовано чеків: {$this->processedSales}")->send();
        }
    }
}
