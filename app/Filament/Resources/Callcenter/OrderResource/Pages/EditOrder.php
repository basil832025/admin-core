<?php

namespace App\Filament\Resources\Callcenter\OrderResource\Pages;

use App\Filament\Resources\Callcenter\OrderResource;
use App\Filament\Resources\Callcenter\OrderResource\Concerns\HasHistoryOrderActions;
use App\Filament\Resources\Callcenter\OrderResource\Concerns\HasMenuCatalogActions;
use App\Filament\Resources\Callcenter\OrderResource\Concerns\HasPromotionsActions;
use App\Enums\PaymentMethodEnum;
use App\Enums\PrintOperationCode;
use App\Models\Kitchen\KitchenTicket;
use App\Models\Shop\ClientAddress;
use App\Models\Shop\OrderItem;
use App\Models\Shop\OrderAdjustment;
use App\Services\Callcenter\ExternalSyncService;
use App\Services\FiscalizationService;
use App\Services\NovaPostApiClient;
use App\Services\OrderPricing;
use App\Services\OrderZoneSyncService;
use App\Services\PrintNode\KitchenDuplicatePrintService;
use App\Models\Setting;
use Filament\Actions\Action;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\DB;

class EditOrder extends EditRecord
{
    use HasHistoryOrderActions;
    use HasMenuCatalogActions;
    use HasPromotionsActions;

    public ?string $pendingStatus = null;

    public ?string $prevStatus = null;

    private bool $zoneNeedsRefresh = false;

    protected static string $resource = OrderResource::class;

    public function getHeading(): string | Htmlable
    {
        $number = trim((string) ($this->record?->number ?? ''));
        $sourceName = trim((string) ($this->record?->source?->name ?? ''));

        if ($sourceName === '') {
            $sourceName = trim((string) (Setting::value('site_name') ?: 'Основний сайт'));
        }

        $sourceName = $this->displaySourceName($sourceName);

        if ($number === '') {
            return parent::getHeading();
        }

        if ($sourceName === '') {
            return __('callcenter.pages.edit.heading', ['number' => $number]);
        }

        return new HtmlString(
            e(__('callcenter.pages.edit.heading', ['number' => $number])) . ' · <span style="color:#2563eb;font-weight:700;">' . e($sourceName) . '</span>'
        );
    }

    public function getTitle(): string | Htmlable
    {
        $number = trim((string) ($this->record?->number ?? ''));
        $sourceName = trim((string) ($this->record?->source?->name ?? ''));

        if ($sourceName === '') {
            $sourceName = trim((string) (Setting::value('site_name') ?: 'Основний сайт'));
        }

        $sourceName = $this->displaySourceName($sourceName);

        if ($number === '') {
            return parent::getTitle();
        }

        return __('callcenter.pages.edit.heading', ['number' => $number]) . ($sourceName !== '' ? (' · ' . $sourceName) : '');
    }

    protected function displaySourceName(string $sourceName): string
    {
        return $sourceName === 'DuxiAdminCore' ? 'SeviaAdmin' : $sourceName;
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (! $this->record?->exists) {
            return;
        }

        try {
            app(ExternalSyncService::class)->repairImportedOrderByLocalId((int) $this->record->id);
            $this->record->refresh();
        } catch (\Throwable) {
            // keep edit page usable even if self-heal fails
        }

        app(OrderZoneSyncService::class)->syncIfNeeded($this->record, false);
        $this->record->refresh();
    }

    /*   protected function getRedirectUrl(): string
       {
           return $this->getResource()::getUrl('index');
       }*/
    protected function getHeaderActions(): array
    {
        return [
            $this->getCancelFormAction()
                ->label(__('order.actions.cancel'))
                ->color('warning')
                ->url($this->getResource()::getUrl('index')),

            $this->openMenuCatalogAction(),

            $this->openPromotionsAction(),

            Action::make('cashalot_return')
                ->label('Отменить фискальный чек')
                ->icon('heroicon-o-receipt-refund')
                ->color('warning')
                ->visible(function (): bool {
                    $record = $this->record;
                    if (! $record) {
                        return false;
                    }

                    $user = auth('admin')->user();
                    $allowed = $user instanceof \App\Models\User
                        && ((method_exists($user, 'hasRole') && $user->hasRole(config('shield.super_admin.name', 'super_admin')))
                            || $user->can('fiscal_return'));

                    $hasSaleCashalot = $record->cashalotLogs()
                        ->where('status', 'success')
                        ->sales()
                        ->exists();

                    $hasReturnCashalot = $record->cashalotLogs()
                        ->where('status', 'success')
                        ->returns()
                        ->exists();

                    return $allowed && $hasSaleCashalot && ! $hasReturnCashalot;
                })
                ->requiresConfirmation()
                ->modalHeading(fn (): string => 'Отмена фискального чека по заказу №' . ($this->record?->number ?: $this->record?->id))
                ->modalDescription(fn (): string => sprintf(
                    'Отменить фискальный чек на %.2f грн? После подтверждения будет сформирован сторно-чек ПРРО. Повторно запускать операцию нельзя, пока возврат не завершен.',
                    (float) ($this->record?->grand_total ?? 0)
                ))
                ->modalSubmitActionLabel('Отменить чек')
                ->action(function (): void {
                    $record = $this->record;
                    $user = auth('admin')->user();

                    try {
                        if (! $record) {
                            throw new \RuntimeException('Заказ не найден.');
                        }

                        $allowed = $user instanceof \App\Models\User
                            && ((method_exists($user, 'hasRole') && $user->hasRole(config('shield.super_admin.name', 'super_admin')))
                                || $user->can('fiscal_return'));

                        if (! $allowed) {
                            throw new \RuntimeException('Недостаточно прав для отмены фискального чека.');
                        }

                        $cashalotLog = $record->cashalotLogs()
                            ->where('status', 'success')
                            ->sales()
                            ->latest('id')
                            ->first();

                        if (! $cashalotLog) {
                            throw new \RuntimeException('Не найден успешный фискальный чек для сторно.');
                        }

                        $returnLog = app(FiscalizationService::class)
                            ->fiscalizeReturnCheck($record, $cashalotLog, $user?->id);

                        Notification::make()
                            ->title($returnLog?->status === 'success'
                                ? 'Фискальный чек отменен'
                                : 'Сторно чека принято и ожидает обработки')
                            ->{$returnLog?->status === 'success' ? 'success' : 'warning'}()
                            ->send();
                    } catch (\Throwable $e) {
                        Log::error('Cashalot return failed', [
                            'order_id' => $record?->id,
                            'user_id' => $user?->id,
                            'error' => $e->getMessage(),
                        ]);

                        Notification::make()
                            ->danger()
                            ->title('Отмена фискального чека не выполнена')
                            ->body($e->getMessage())
                            ->persistent()
                            ->send();
                    }
                }),

            Action::make('print_kitchen')
                ->visible(fn (): bool => (string) config('callcenter.order_form_mode', 'food') !== 'nova_post')
                ->label(function (): string {
                    $count = (int) ($this->record?->kitchen_print_count ?? 0);
                    $base = __('callcenter.actions.print_kitchen');

                    if ($count > 1) {
                        return $base . ' (' . $count . ') ' . __('callcenter.actions.duplicate');
                    }

                    if ($count > 0) {
                        return $base.' ('.$count.')';
                    }

                    return $base;
                })
                ->icon('heroicon-o-printer')
                ->color(fn (): string => ((int) ($this->record?->kitchen_print_count ?? 0)) > 0 ? 'warning' : 'gray')
                ->extraAttributes([
                    'data-hotkey' => 'cc-print-kitchen',
                    'data-hotkey-label' => 'Alt+R',
                ])
                ->modalHeading(__('callcenter.print.kitchen.preview_heading'))
                ->modalDescription(__('callcenter.print.kitchen.preview_description'))
                ->modalSubmitAction(false)
                ->modalCancelAction(false)
                ->fillForm(function (): array {
                    if (! $this->record?->exists) {
                        return [
                            'copies' => 1,
                            'preview' => '',
                        ];
                    }

                    $preview = app(KitchenDuplicatePrintService::class)
                        ->buildKitchenPreview($this->record, auth('admin')->user()?->name);

                    return [
                        'copies' => (int) ($preview['copies'] ?? 1),
                        'preview' => (string) ($preview['text'] ?? ''),
                        'preview_html' => (string) ($preview['preview_html'] ?? ''),
                    ];
                })
                ->form([
                    Hidden::make('preview_html')
                        ->dehydrated(false),
                    Grid::make(12)
                        ->schema([
                            TextInput::make('copies')
                                ->label(__('callcenter.print.kitchen.copies'))
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(20)
                                ->step(1)
                                ->required()
                                ->columnSpan(3),

                            Actions::make([
                                FormAction::make('printKitchenTop')
                                    ->label(__('callcenter.print.print'))
                                    ->color('primary')
                                    ->icon('heroicon-o-printer')
                                    ->action(function (callable $get, $livewire): void {
                                        $copies = max(1, (int) ($get('copies') ?? 1));
                                        $this->sendKitchenPrintFromModal($copies);

                                        if (method_exists($livewire, 'unmountAction')) {
                                            $livewire->unmountAction();
                                        }
                                    }),
                                FormAction::make('closeKitchenTop')
                                    ->label(__('order.actions.cancel'))
                                    ->color('gray')
                                    ->action(function ($livewire): void {
                                        if (method_exists($livewire, 'unmountAction')) {
                                            $livewire->unmountAction();
                                        }
                                    }),
                            ])
                                ->alignment('left')
                                ->extraAttributes([
                                    'class' => 'pt-6',
                                ])
                                ->columnSpan(9),
                        ]),
                    Placeholder::make('preview_render')
                        ->label(__('callcenter.print.preview'))
                        ->content(fn (callable $get): HtmlString => $this->buildKitchenPreviewIframe((string) ($get('preview_html') ?? '')))
                        ->dehydrated(false)
                        ->columnSpanFull(),
                ])
                ->action(function (array $data): void {
                    $this->sendKitchenPrintFromModal((int) ($data['copies'] ?? 1));
                }),

            Action::make('print_client_receipt_sidebar')
                ->label(__('callcenter.order.print_client_receipt'))
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->extraAttributes(['class' => 'hidden'])
                ->modalHeading(__('callcenter.print.client.preview_heading'))
                ->modalDescription(__('callcenter.print.client.preview_description'))
                ->modalSubmitAction(false)
                ->modalCancelAction(false)
                ->fillForm(function (): array {
                    if (! $this->record?->exists) {
                        return [
                            'copies' => 1,
                            'preview_html' => '',
                        ];
                    }

                    $preview = app(KitchenDuplicatePrintService::class)
                        ->buildOperationPreview($this->record, PrintOperationCode::ClientReceipt->value, auth('admin')->user()?->name);

                    return [
                        'copies' => (int) ($preview['copies'] ?? 1),
                        'preview_html' => (string) ($preview['preview_html'] ?? ''),
                    ];
                })
                ->form([
                    Hidden::make('preview_html')
                        ->dehydrated(false),
                    Grid::make(12)
                        ->schema([
                            TextInput::make('copies')
                                ->label('Количество копий')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(20)
                                ->step(1)
                                ->required()
                                ->columnSpan(3),

                            Actions::make([
                                FormAction::make('printClientTop')
                                    ->label('Печать')
                                    ->color('primary')
                                    ->icon('heroicon-o-printer')
                                    ->action(function (callable $get, $livewire): void {
                                        $copies = max(1, (int) ($get('copies') ?? 1));
                                        $this->sendClientReceiptFromSidebar($copies);

                                        if (method_exists($livewire, 'unmountAction')) {
                                            $livewire->unmountAction();
                                        }
                                    }),
                                FormAction::make('closeClientTop')
                                    ->label('Закрыть')
                                    ->color('gray')
                                    ->action(function ($livewire): void {
                                        if (method_exists($livewire, 'unmountAction')) {
                                            $livewire->unmountAction();
                                        }
                                    }),
                            ])
                                ->alignment('left')
                                ->extraAttributes([
                                    'class' => 'pt-6',
                                ])
                                ->columnSpan(9),
                        ]),
                    Placeholder::make('preview_render_client')
                        ->label('Предпросмотр чека')
                        ->content(fn (callable $get): HtmlString => $this->buildKitchenPreviewIframe((string) ($get('preview_html') ?? '')))
                        ->dehydrated(false)
                        ->columnSpanFull(),
                ]),

            Action::make('print_logistic_receipt_sidebar')
                ->label('Чек для логиста')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->extraAttributes(['class' => 'hidden'])
                ->modalHeading('Предпросмотр чека для логиста')
                ->modalDescription('Проверьте содержимое чека и укажите количество копий перед печатью.')
                ->modalSubmitAction(false)
                ->modalCancelAction(false)
                ->fillForm(function (): array {
                    if (! $this->record?->exists) {
                        return [
                            'copies' => 1,
                            'preview_html' => '',
                        ];
                    }

                    $preview = app(KitchenDuplicatePrintService::class)
                        ->buildOperationPreview($this->record, PrintOperationCode::LogisticReceipt->value, auth('admin')->user()?->name);

                    return [
                        'copies' => (int) ($preview['copies'] ?? 1),
                        'preview_html' => (string) ($preview['preview_html'] ?? ''),
                    ];
                })
                ->form([
                    Hidden::make('preview_html')
                        ->dehydrated(false),
                    Grid::make(12)
                        ->schema([
                            TextInput::make('copies')
                                ->label('Количество копий')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(20)
                                ->step(1)
                                ->required()
                                ->columnSpan(3),

                            Actions::make([
                                FormAction::make('printLogisticTop')
                                    ->label('Печать')
                                    ->color('primary')
                                    ->icon('heroicon-o-printer')
                                    ->action(function (callable $get, $livewire): void {
                                        $copies = max(1, (int) ($get('copies') ?? 1));
                                        $this->sendLogisticReceiptFromSidebar($copies);

                                        if (method_exists($livewire, 'unmountAction')) {
                                            $livewire->unmountAction();
                                        }
                                    }),
                                FormAction::make('closeLogisticTop')
                                    ->label('Закрыть')
                                    ->color('gray')
                                    ->action(function ($livewire): void {
                                        if (method_exists($livewire, 'unmountAction')) {
                                            $livewire->unmountAction();
                                        }
                                    }),
                            ])
                                ->alignment('left')
                                ->extraAttributes([
                                    'class' => 'pt-6',
                                ])
                                ->columnSpan(9),
                        ]),
                    Placeholder::make('preview_render_logistic')
                        ->label('Предпросмотр чека')
                        ->content(fn (callable $get): HtmlString => $this->buildKitchenPreviewIframe((string) ($get('preview_html') ?? '')))
                        ->dehydrated(false)
                        ->columnSpanFull(),
                ]),

            Action::make('print_client_and_logistic_receipts_sidebar')
                ->label('Клиентский + логиста чек')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->extraAttributes([
                    'class' => 'hidden',
                    'data-hotkey' => 'cc-print-client-logistic',
                    'data-hotkey-label' => 'Alt+P',
                ])
                ->modalWidth('7xl')
                ->modalHeading('Предпросмотр клиентского и логистического чека')
                ->modalDescription('Будут напечатаны два отдельных чека на одном принтере. Проверьте содержимое и укажите количество копий.')
                ->modalSubmitAction(false)
                ->modalCancelAction(false)
                ->fillForm(function (): array {
                    if (! $this->record?->exists) {
                        return [
                            'copies' => 1,
                            'preview_html' => '',
                        ];
                    }

                    $preview = app(KitchenDuplicatePrintService::class)
                        ->buildCombinedOperationPreview(
                            $this->record,
                            PrintOperationCode::ClientReceipt->value,
                            PrintOperationCode::LogisticReceipt->value,
                            auth('admin')->user()?->name,
                        );

                    return [
                        'copies' => (int) ($preview['copies'] ?? 1),
                        'preview_html' => (string) ($preview['preview_html'] ?? ''),
                    ];
                })
                ->form([
                    Hidden::make('preview_html')
                        ->dehydrated(false),
                    Grid::make(12)
                        ->schema([
                            TextInput::make('copies')
                                ->label('Количество копий')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(20)
                                ->step(1)
                                ->required()
                                ->columnSpan(3),

                            Actions::make([
                                FormAction::make('printClientAndLogisticTop')
                                    ->label('Печать')
                                    ->color('primary')
                                    ->icon('heroicon-o-printer')
                                    ->action(function (callable $get, $livewire): void {
                                        $copies = max(1, (int) ($get('copies') ?? 1));
                                        $this->sendClientAndLogisticReceiptsFromSidebar($copies);

                                        if (method_exists($livewire, 'unmountAction')) {
                                            $livewire->unmountAction();
                                        }
                                    }),
                                FormAction::make('closeClientAndLogisticTop')
                                    ->label('Закрыть')
                                    ->color('gray')
                                    ->action(function ($livewire): void {
                                        if (method_exists($livewire, 'unmountAction')) {
                                            $livewire->unmountAction();
                                        }
                                    }),
                            ])
                                ->alignment('left')
                                ->extraAttributes([
                                    'class' => 'pt-6',
                                ])
                                ->columnSpan(9),
                        ]),
                    Placeholder::make('preview_render_client_and_logistic')
                        ->label('Предпросмотр чеков')
                        ->content(fn (callable $get): HtmlString => $this->buildKitchenPreviewIframe((string) ($get('preview_html') ?? '')))
                        ->dehydrated(false)
                        ->columnSpanFull(),
                ]),

            Action::make('send_cashalot_receipt_sidebar')
                ->label(__('callcenter.order.send_cashalot_receipt'))
                ->icon('heroicon-o-receipt-percent')
                ->color('gray')
                ->extraAttributes(['class' => 'hidden'])
                ->visible(fn () => \App\Models\Shop\CashalotLog::allowed('fiscal_manual'))
                ->form([\Filament\Forms\Components\Select::make('prro_id')->label('Каса')
                    ->options(fn () => \App\Models\Shop\Prro::options())
                    ->default(fn () => \App\Models\Shop\Prro::automatic()?->id)->required()])
                ->action(fn (array $data) => $this->sendCashalotReceiptFromSidebar((int) $data['prro_id'])),

            Action::make('open_order_journal_sidebar')
                ->label(__('order.tabs.journal'))
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->extraAttributes(['class' => 'hidden'])
                ->slideOver()
                ->modalWidth('7xl')
                ->modalHeading(__('order.journal.heading'))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('order.actions.cancel'))
                ->modalContent(fn () => view('filament.callcenter.order-journal-slide-over', [
                    'record' => $this->record,
                ])),

            $this->getSaveFormAction()
                ->label(__('order.actions.save'))
                ->extraAttributes([
                    'data-hotkey' => 'cc-save',
                    'data-hotkey-label' => 'Alt+S',
                ])
                ->formId('form'),
            OrderResource::deleteOrderAction(),
        ];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    public function changeDiscoverySetQuantity(string $setId, int $delta): void
    {
        $items = $this->discoverySetItems($setId);

        if ($items->isEmpty()) {
            return;
        }

        $currentQty = max(1, (int) $items->min('qty'));
        $this->setDiscoverySetQuantity($setId, $currentQty + $delta);
    }

    public function setDiscoverySetQuantity(string $setId, mixed $qty): void
    {
        $qty = max(1, (int) $qty);

        DB::transaction(function () use ($setId, $qty): void {
            $this->discoverySetItems($setId)
                ->each(fn (OrderItem $item) => $item->update(['qty' => $qty]));
        });

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function removeDiscoverySet(string $setId): void
    {
        DB::transaction(function () use ($setId): void {
            $this->discoverySetItems($setId)
                ->each(fn (OrderItem $item) => $item->delete());
        });

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function changeDiscoveryBox(string $setId, string $key): void
    {
        abort_unless(\App\Services\Discovery::enabled() && OrderResource::canEdit($this->record), 403);
        $item = $this->discoverySetItems($setId)->first(fn ($row) => data_get($row->meta, 'discovery_slot') === 1);
        if (! $item) {
            return;
        }
        $box = \App\Services\Discovery::boxes()[$key] ?? null;
        if (! $box && ($key !== 'none' || \App\Services\Discovery::settings()['required'])) {
            return;
        }
        $meta = \App\Services\Discovery::package($item->meta, $box ? $box + ['key' => $key] : null);
        $item->update([
            'meta' => $meta,
            'unit_price' => \App\Services\Discovery::price($meta['discovery_original_price'], $meta['discovery_discount'])
                + data_get($meta, 'discovery_box.paid', 0),
        ]);
        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function replaceDiscoverySetSlot(string $setId, int $orderItemId, mixed $productId): void
    {
        $productId = (int) $productId;

        if ($productId <= 0) {
            return;
        }

        $item = $this->discoverySetItems($setId)
            ->firstWhere('id', $orderItemId);

        if (! $item) {
            return;
        }

        abort_unless(OrderResource::canEdit($this->record), 403);
        $data = OrderResource::discoveryProductOptionData($productId, $setId, $item->meta ?? []);

        if (! $data || (data_get($item->meta, 'discovery_duplicates') === false
            && $this->discoverySetItems($setId)->where('id', '!=', $orderItemId)
                ->contains('meta.discovery_root', $data['meta']['discovery_root']))) {
            return;
        }

        $item->update([
            'product_id' => $data['product_id'],
            'unit_price' => $data['unit_price'],
            'meta' => $data['meta'],
        ]);

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function saveDiscoverySetComposition(string $setId, array $slots): void
    {
        $items = $this->discoverySetItems($setId);

        if ($items->isEmpty() || count($slots) !== $items->count() || count(array_unique(array_column($slots, 'itemId'))) !== $items->count()) {
            return;
        }

        $itemsById = $items->keyBy('id');

        abort_unless(OrderResource::canEdit($this->record), 403);
        DB::transaction(function () use ($setId, $slots, $itemsById): void {
            foreach ($slots as $slot) {
                $orderItemId = (int) ($slot['itemId'] ?? 0);
                $productId = (int) ($slot['productId'] ?? 0);

                if ($orderItemId <= 0 || $productId <= 0 || ! $itemsById->has($orderItemId)) {
                    continue;
                }

                $item = $itemsById->get($orderItemId);
                if ((int) $item->product_id === $productId) {
                    continue;
                }
                $data = OrderResource::discoveryProductOptionData($productId, $setId, $item->meta ?? []);

                if (! $data) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['slots' => 'Аромат недоступний для цього сету.']);
                }

                $item->update([
                    'product_id' => $data['product_id'],
                    'unit_price' => $data['unit_price'],
                    'meta' => $data['meta'],
                ]);
            }
            if (data_get($itemsById->first()->meta, 'discovery_duplicates') === false
                && $itemsById->pluck('meta.discovery_root')->unique()->count() !== $itemsById->count()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['slots' => 'Оберіть різні аромати.']);
            }
        });

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function changeRegularOrderItemQuantity(int $orderItemId, int $delta): void
    {
        $item = $this->regularOrderItem($orderItemId);

        if (! $item) {
            return;
        }

        $this->setRegularOrderItemQuantity($orderItemId, max(1, (int) $item->qty + $delta));
    }

    public function setRegularOrderItemQuantity(int $orderItemId, mixed $qty): void
    {
        $item = $this->regularOrderItem($orderItemId);

        if (! $item) {
            return;
        }

        $item->update(['qty' => max(1, (int) $qty)]);

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function setRegularOrderItemPrice(int $orderItemId, mixed $price): void
    {
        $item = $this->regularOrderItem($orderItemId);

        if (! $item) {
            return;
        }

        $item->update([
            'unit_price' => max(0, (float) str_replace(',', '.', (string) $price)),
        ]);

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function setRegularOrderItemTotal(int $orderItemId, mixed $total): void
    {
        $item = $this->regularOrderItem($orderItemId);

        if (! $item || (float) $item->qty <= 0) {
            return;
        }

        $lineTotal = max(0, (float) str_replace(',', '.', (string) $total));
        $item->update([
            'unit_price' => round($lineTotal / (float) $item->qty, 2),
        ]);

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function setRegularOrderItemDiscount(int $orderItemId, mixed $discount): void
    {
        $item = $this->regularOrderItem($orderItemId);

        if (! $item) {
            return;
        }

        $adjustment = OrderAdjustment::query()->firstOrNew([
            'shop_order_id' => $item->shop_order_id,
            'shop_order_item_id' => $item->id,
            'type' => 'manual_item_override',
        ]);
        $raw = trim((string) $discount);
        $amount = min(
            max(0, (float) str_replace(',', '.', $raw)),
            max(0, round((float) $item->unit_price * (float) $item->qty, 2))
        );

        if ($raw === '' || $amount <= 0) {
            if ($adjustment->exists) {
                $adjustment->delete();
            }
        } else {
            $adjustment->fill([
                'label' => 'Ручна знижка на товар',
                'amount' => -1 * $amount,
                'meta' => [
                    'amount' => $amount,
                    'mode' => 'override',
                    'source' => 'callcenter',
                ],
            ])->save();
        }

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    public function removeRegularOrderItem(int $orderItemId): void
    {
        $item = $this->regularOrderItem($orderItemId);

        if (! $item) {
            return;
        }

        $item->delete();

        OrderResource::refreshOrderAfterItemsChange($this);
    }

    protected function discoverySetItems(string $setId): \Illuminate\Support\Collection
    {
        if (! $this->record?->exists || $setId === '') {
            return collect();
        }

        return $this->record->items()
            ->get()
            ->filter(fn (OrderItem $item): bool => (bool) data_get($item->meta, 'discovery_53')
                && (string) data_get($item->meta, 'discovery_set_id') === $setId)
            ->values();
    }

    protected function regularOrderItem(int $orderItemId): ?OrderItem
    {
        if (! $this->record?->exists || $orderItemId <= 0) {
            return null;
        }

        $item = $this->record->items()
            ->whereKey($orderItemId)
            ->first();

        if (! $item || ((bool) data_get($item->meta, 'discovery_53') && filled(data_get($item->meta, 'discovery_set_id')))) {
            return null;
        }

        return $item;
    }

    protected function getFooterWidgets(): array
    {
        return [
            //    OrderActivityWidget::class,   // покажется над формой
        ];
    }

    public function syncAddressOnSave(array $data): array
    {
        $addr = $data['address'] ?? null;               // поля формы address.*
        $select = $data['selected_address_id'] ?? null;   // '-1' = новый адрес
        $clientId = $data['clients_id'] ?? $this->record->clients_id ?? null;
        $this->zoneNeedsRefresh = false;

        if ($addr && $clientId) {
            $addr = $this->normalizeAddressCoordinates($addr);

            if ((string) $select === '-1' || empty($select)) {
                // создать новый адрес
                $new = ClientAddress::create($addr + ['client_id' => $clientId]);
                $data['client_address_id'] = $new->id;
                $this->zoneNeedsRefresh = true;
            } elseif (is_numeric($select)) {
                // обновить выбранный существующий
                if ($existing = ClientAddress::find((int) $select)) {
                    $this->zoneNeedsRefresh = $this->hasAddressChanged($existing, $addr)
                        || (int) $this->record->client_address_id !== (int) $existing->id;
                    $existing->update($addr);
                    $data['client_address_id'] = $existing->id;
                }
            }
        }

        if ($this->zoneNeedsRefresh) {
            $data['delivery_zone_id'] = null;
            $data['zone_resolution_method'] = null;
            $data['zone_resolved_at'] = null;
        }

        // эти поля не нужны для mass-assign на Order
        unset($data['address'], $data['selected_address_id']);

        return $data;
    }

    private function buildKitchenPreviewIframe(string $previewHtml): HtmlString
    {
        if (trim($previewHtml) === '') {
            return new HtmlString('<div style="font-size:12px;color:#64748b;">Предпросмотр будет показан после генерации.</div>');
        }

        $sanitized = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $previewHtml) ?? $previewHtml;
        $srcDoc = '<!doctype html><html><head><meta charset="UTF-8"><style>html,body{margin:0;padding:0;background:#f8fafc;}*{box-sizing:border-box;}</style></head><body>'
            .$sanitized
            .'</body></html>';

        $escapedSrcDoc = htmlspecialchars($srcDoc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return new HtmlString(
            '<iframe title="Kitchen receipt preview" sandbox="allow-same-origin" srcdoc="'.$escapedSrcDoc.'" '
            .'style="width:100%;height:780px;border:1px solid #d1d5db;border-radius:8px;background:#fff;"></iframe>'
        );
    }

    protected function sendKitchenPrintFromModal(int $copies): void
    {
        if (! $this->record?->exists) {
            return;
        }

        try {
            $copies = max(1, $copies);

            $result = app(KitchenDuplicatePrintService::class)
                ->sendKitchenPrint($this->record, auth('admin')->user()?->name, 'manual', $copies);

            $this->record->refresh();

            $count = (int) ($result['count'] ?? $this->record->kitchen_print_count ?? 0);
            $title = ($result['duplicate'] ?? false)
                ? 'Дубликат отправлен на печать'
                : 'Чек кухни отправлен на печать';

            Notification::make()
                ->success()
                ->title($title)
                ->body('Количество печатей: '.$count.'. Дубликатов в задании: '.$copies)
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('Ошибка печати кухни')
                ->body($exception->getMessage())
                ->send();
        }
    }

    public function sendClientReceiptFromSidebar(int $copies = 1): void
    {
        $this->sendOperationReceiptFromSidebar(PrintOperationCode::ClientReceipt->value, 'Клиентский чек отправлен на печать', $copies);
    }

    public function sendLogisticReceiptFromSidebar(int $copies = 1): void
    {
        $this->sendOperationReceiptFromSidebar(PrintOperationCode::LogisticReceipt->value, 'Чек для логиста отправлен на печать', $copies);
    }

    public function sendClientAndLogisticReceiptsFromSidebar(int $copies = 1): void
    {
        if (! $this->record?->exists) {
            return;
        }

        try {
            $result = app(KitchenDuplicatePrintService::class)
                ->sendCombinedOperationReceipts(
                    $this->record,
                    PrintOperationCode::ClientReceipt->value,
                    PrintOperationCode::LogisticReceipt->value,
                    auth('admin')->user()?->name,
                    max(1, $copies),
                );

            Notification::make()
                ->success()
                ->title('Клиентский и логистический чеки отправлены на печать')
                ->body('Client Job ID: '.(string) ($result['client_printjob_id'] ?? '-').'; Logistic Job ID: '.(string) ($result['logistic_printjob_id'] ?? '-'))
                ->send();
        } catch (
            \Throwable $exception
        ) {
            Notification::make()
                ->danger()
                ->title('Ошибка печати')
                ->body($exception->getMessage())
                ->send();
        }
    }

    private function sendCashalotReceiptFromSidebar(int $registerId): void
    {
        abort_unless(\App\Models\Shop\CashalotLog::allowed('fiscal_manual'), 403);
        if (! $this->record?->exists) {
            return;
        }

        $payment = data_get($this->data, 'payment', $this->record->payment);
        $fiscalizeInCashalot = (bool) data_get($this->data, 'fiscalize_in_cashalot', $this->record->fiscalize_in_cashalot);

        if (! $this->isCashalotFiscalPayment($payment) || ! $fiscalizeInCashalot) {
            Notification::make()
                ->warning()
                ->title('ПРРО: чек не відправлено')
                ->body('Для відправки потрібна оплата готівкою або POS-терміналом і увімкнений прапорець фіскалізації.')
                ->send();

            return;
        }

        try {
            $existingSuccess = $this->record->cashalotLogs()
                ->where('status', 'success')
                ->latest('id')
                ->first();

            if ($existingSuccess) {
                Notification::make()
                    ->info()
                    ->title('Чек уже фіскалізовано')
                    ->body('Фіскальний номер: ' . (string) ($existingSuccess->num_fiscal ?? '-'))
                    ->send();

                return;
            }

            $paymentValue = $payment instanceof PaymentMethodEnum ? $payment->value : (int) $payment;

            $this->record->forceFill([
                'payment' => $paymentValue,
                'fiscalize_in_cashalot' => true,
            ])->saveQuietly();

            $this->record->refresh();
            $log = app(FiscalizationService::class)->fiscalizeOfflinePaidOrder($this->record,
                \App\Models\Shop\Prro::where('is_active', true)->findOrFail($registerId));

            if ($log === null) {
                Notification::make()
                    ->warning()
                    ->title('ПРРО вимкнено')
                    ->body('Перевірте налаштування cashalot.enabled.')
                    ->send();

                return;
            }

            if ($log->status === 'success') {
                Notification::make()
                    ->success()
                    ->title('Чек ПРРО відправлено')
                    ->body('Фіскальний номер: ' . (string) ($log->num_fiscal ?? '-'))
                    ->send();

                return;
            }

            Notification::make()
                ->danger()
                ->title('ПРРО: помилка фіскалізації')
                ->body(trim((string) ($log->error_message ?? $log->error_code ?? 'Невідома помилка')))
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('ПРРО: exception')
                ->body($exception->getMessage())
                ->send();
        }
    }

    private function sendOperationReceiptFromSidebar(string $operationCode, string $successTitle, int $copies = 1): void
    {
        if (! $this->record?->exists) {
            return;
        }

        try {
            $result = app(KitchenDuplicatePrintService::class)
                ->sendOperationReceipt($this->record, $operationCode, auth('admin')->user()?->name, max(1, $copies));

            Notification::make()
                ->success()
                ->title($successTitle)
                ->body('Job ID: '.(string) ($result['printjob_id'] ?? '-'))
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('Ошибка печати')
                ->body($exception->getMessage())
                ->send();
        }
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! $this->isCashalotFiscalPayment($data['payment'] ?? null)) {
            $data['fiscalize_in_cashalot'] = false;
        }

        if (! (bool) data_get($this->data, 'date_order_manually_changed', false) && ! empty($data['dat'])) {
            $data['date_order'] = $data['dat'];
        }

        if ((string) config('callcenter.order_form_mode', 'food') === 'nova_post') {
            $shippingMethod = (string) ($data['shipping_method'] ?? 'nova_post');

            if (in_array($shippingMethod, ['self_pickup', 'pickup'], true)) {
                $data['shipping_method'] = 'self_pickup';
                $data['self_pickup'] = true;
                $data['shipping_price'] = 0;
                $data['shipping_total'] = 0;
            } else {
                $data['shipping_method'] = 'nova_post';
                $data['self_pickup'] = false;
            }

            return $this->syncAddressOnSave($data);
        }

        if ((bool) ($data['self_pickup'] ?? false)) {
            $data['shipping_method'] = in_array((string) ($data['shipping_method'] ?? ''), ['pickup', 'bolt', 'glovo'], true)
                ? (string) $data['shipping_method']
                : 'pickup';
            $data['shipping_price'] = 0;
            $data['shipping_total'] = 0;
        } else {
            $data['shipping_method'] = 'delivery';
        }

        return $this->syncAddressOnSave($data);
    }

    private function isCashalotFiscalPayment(mixed $payment): bool
    {
        $value = $payment instanceof PaymentMethodEnum ? $payment->value : (int) $payment;

        return in_array($value, [
            PaymentMethodEnum::CASH->value,
            PaymentMethodEnum::POS->value,
        ], true);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        foreach (['dat', 'date_order'] as $field) {
            $raw = $this->record?->getRawOriginal($field);

            if (! empty($raw)) {
                $data[$field] = (string) $raw;

                continue;
            }

            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse((string) $data[$field], config('app.timezone'))->toDateString();
            }
        }

        $data['address'] = is_array($data['address'] ?? null) ? $data['address'] : [];

        $data['address'] += [
            'street_place_id' => null,
            'street' => null,
            'house' => null,
            'apartment' => null,
            'intercom' => null,
            'floor' => null,
            'entrance' => null,
            'zip' => null,
            'city' => 'Київ',
            'country' => null,
            'note' => null,
            'type' => null,
            'is_private_house' => false,
            'latitude' => null,
            'longitude' => null,
            'formatted_address' => null,
        ];

        if (empty($data['date_order']) && ! empty($data['dat'])) {
            $data['date_order'] = $data['dat'];
        }

        if ((string) config('callcenter.order_form_mode', 'food') === 'nova_post') {
            $data['shipping_method'] = ! empty($data['self_pickup'])
                ? 'self_pickup'
                : (in_array((string) ($data['shipping_method'] ?? ''), ['nova_post', 'self_pickup'], true)
                    ? (string) $data['shipping_method']
                    : 'nova_post');

            return $data;
        }

        $data['shipping_method'] = ! empty($data['self_pickup'])
            ? (in_array((string) ($data['shipping_method'] ?? ''), ['pickup', 'bolt', 'glovo'], true)
                ? (string) $data['shipping_method']
                : 'pickup')
            : 'delivery';

        return $data;
    }

    public function createNovaPostTtn(array $data = []): void
    {
        try {
            if (! $this->record?->exists) {
                throw new \RuntimeException('Замовлення не знайдено.');
            }

            if (filled($this->record->nova_ttn)) {
                throw new \RuntimeException('ТТН для цього замовлення вже створена.');
            }

            $this->save();
            $this->record->refresh();

            $result = app(NovaPostApiClient::class)->createInternetDocument($this->record, $data);

            $this->record->forceFill([
                'nova_ttn' => $result['number'],
                'nova_status' => 'created',
                'nova_payer' => mb_strtolower((string) ($data['payer_type'] ?? $this->record->nova_payer ?: 'recipient')),
                'nova_declared_value' => $data['cost'] ?? $this->record->nova_declared_value ?: $this->record->grand_total,
                'nova_cod_amount' => $data['cod_amount'] ?? $this->record->nova_cod_amount ?: null,
                'nova_ttn_created_at' => now(),
                'nova_tariff_type' => match ((string) $this->record->nova_delivery_type) {
                    'postomat' => 'Warehouse-Postomat',
                    default => 'Warehouse-Warehouse',
                },
            ])->save();

            data_set($this->data, 'nova_ttn', $this->record->nova_ttn);
            data_set($this->data, 'nova_status', $this->record->nova_status);
            data_set($this->data, 'nova_payer', $this->record->nova_payer);
            data_set($this->data, 'nova_declared_value', $this->record->nova_declared_value);
            data_set($this->data, 'nova_cod_amount', $this->record->nova_cod_amount);
            data_set($this->data, 'nova_ttn_created_at', $this->record->nova_ttn_created_at);
            data_set($this->data, 'nova_tariff_type', $this->record->nova_tariff_type);

            Notification::make()
                ->success()
                ->title('ТТН створена')
                ->body('Номер: ' . $result['number'])
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('Не вдалося створити ТТН')
                ->body($exception->getMessage())
                ->send();
        }
    }

    public function cancelNovaPostTtn(): void
    {
        try {
            if (! $this->record?->exists) {
                throw new \RuntimeException('Замовлення не знайдено.');
            }

            $ttn = trim((string) $this->record->nova_ttn);
            if ($ttn === '') {
                throw new \RuntimeException('ТТН для скасування не вказана.');
            }

            if ((string) $this->record->nova_status === 'cancelled') {
                throw new \RuntimeException('ТТН вже скасована.');
            }

            app(NovaPostApiClient::class)->cancelInternetDocument($ttn);

            $notes = trim((string) $this->record->notes);
            $cancelNote = '[' . now()->format('d.m.Y H:i') . '] Скасована ТТН Нової пошти: ' . $ttn;

            $this->record->forceFill([
                'nova_ttn' => null,
                'nova_status' => 'cancelled',
                'nova_ttn_created_at' => null,
                'nova_tariff_type' => null,
                'notes' => $notes !== '' ? $notes . PHP_EOL . $cancelNote : $cancelNote,
            ])->save();

            data_set($this->data, 'nova_ttn', null);
            data_set($this->data, 'nova_status', 'cancelled');
            data_set($this->data, 'nova_ttn_created_at', null);
            data_set($this->data, 'nova_tariff_type', null);
            data_set($this->data, 'notes', $this->record->notes);

            Notification::make()
                ->success()
                ->title('ТТН скасована')
                ->body('Номер: ' . $ttn)
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('Не вдалося скасувати ТТН')
                ->body($exception->getMessage())
                ->send();
        }
    }

    public function refreshNovaPostStatus(): void
    {
        try {
            if (! $this->record?->exists) {
                throw new \RuntimeException('Замовлення не знайдено.');
            }

            if (blank($this->record->nova_ttn)) {
                throw new \RuntimeException('ТТН не вказана.');
            }

            $previousStatus = $this->record->status;
            $result = app(NovaPostApiClient::class)->updateOrderTrackingStatus($this->record);
            $this->record->refresh();

            data_set($this->data, 'nova_status', $this->record->nova_status);
            if (config('project.name') === 'duxi' && $this->record->status !== $previousStatus) {
                data_set($this->data, 'status', $this->record->status->value);
                data_set($this->data, 'status_ui', $this->record->status->value);
                $this->prevStatus = $this->record->status->value;
            }

            Notification::make()
                ->success()
                ->title('Статус НП оновлено')
                ->body(trim((string) ($result['status_text'] ?? '')) ?: ('Статус: ' . $this->record->nova_status))
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('Не вдалося оновити статус НП')
                ->body($exception->getMessage())
                ->send();
        }
    }
    protected function afterSave(): void
    {
        $this->syncClientAddressCoordinatesFromOrder();
        app(OrderZoneSyncService::class)->syncIfNeeded($this->record, $this->zoneNeedsRefresh);
        $this->record->refresh();
        $this->record->recalculateTotalPrice();
        app(OrderPricing::class)->recalc($this->record);
        if ($this->refreshOrderCoupon()) {
            $this->fillCouponOrderState();
        }

        $ticket = KitchenTicket::query()->where('order_id', $this->record->id)->first();

        if ($ticket) {
            $ticket->syncItemsFromOrder();
        }
    }

    protected function normalizeAddressCoordinates(array $address): array
    {
        foreach (['latitude', 'longitude'] as $key) {
            $raw = $address[$key] ?? null;

            if ($raw === null || $raw === '') {
                continue;
            }

            $normalized = (float) str_replace(',', '.', (string) $raw);
            $address[$key] = $normalized !== 0.0 ? $normalized : $raw;
        }

        return $address;
    }

    protected function hasAddressChanged(ClientAddress $existing, array $newData): bool
    {
        $fields = [
            'street',
            'house',
            'apartment',
            'city',
            'latitude',
            'longitude',
            'street_place_id',
            'formatted_address',
        ];

        foreach ($fields as $field) {
            $old = $existing->getAttribute($field);
            $new = $newData[$field] ?? null;

            if (in_array($field, ['latitude', 'longitude'], true)) {
                $old = $old !== null && $old !== '' ? round((float) $old, 7) : null;
                $new = $new !== null && $new !== '' ? round((float) $new, 7) : null;
            } else {
                $old = is_string($old) ? trim($old) : $old;
                $new = is_string($new) ? trim($new) : $new;
            }

            if ($old !== $new) {
                return true;
            }
        }

        return false;
    }

    protected function syncClientAddressCoordinatesFromOrder(): void
    {
        if (! $this->record?->client_address_id) {
            return;
        }

        $orderAddress = (array) ($this->record->address ?? []);
        $lat = $orderAddress['latitude'] ?? null;
        $lng = $orderAddress['longitude'] ?? null;

        if (! $lat || ! $lng) {
            return;
        }

        $clientAddress = ClientAddress::find($this->record->client_address_id);

        if (! $clientAddress) {
            return;
        }

        $clientAddress->update([
            'latitude' => (float) $lat,
            'longitude' => (float) $lng,
            'formatted_address' => $orderAddress['formatted_address'] ?? $clientAddress->formatted_address,
            'street_place_id' => $orderAddress['street_place_id'] ?? $clientAddress->street_place_id,
        ]);
    }

    public function persistKitchenNoteInline(int $orderItemId, ?string $note = null): void
    {
        if (! $this->record?->exists || $orderItemId <= 0) {
            return;
        }

        $item = OrderItem::query()
            ->where('shop_order_id', $this->record->id)
            ->whereKey($orderItemId)
            ->first();

        if (! $item) {
            return;
        }

        $normalized = trim((string) $note);

        $item->update([
            'kitchen_note' => $normalized !== '' ? $normalized : null,
        ]);
    }
}
