<?php

namespace App\Filament\Resources\Callcenter;

use App\Enums\PrintOperationCode;
use App\Enums\PaymentMethodEnum;
use App\Enums\OrderStatus;
use App\Filament\Resources\Callcenter\OrderResource\Pages;
use App\Filament\Resources\Callcenter\OrderResource\Widgets;
use App\Filament\Resources\Shop\OrderResource as ShopOrderResource;
use App\Models\Setting;
use App\Services\PrintNode\KitchenDuplicatePrintService;
use App\Models\Shop\Client;
use App\Models\Shop\ClientAddress;
use App\Models\Shop\Product;
use App\Models\Shop\OrderAdjustment;
use App\Models\Shop\OrderItem;
use App\Models\Shop\ProductCharacteristicValue;
use App\Models\Shop\TimeDiscount;
use App\Models\Callcenter\Order;
use App\Services\NovaPostApiClient;
use Awcodes\TableRepeater\Components\TableRepeater;
use Awcodes\TableRepeater\Header;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\Group;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\Tabs\Tab;
use Filament\Forms\Components\View;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\Log;
use Livewire\Component as LivewireComponent;
use Throwable;

class OrderResource extends ShopOrderResource
{
    public const LIST_CREATED_FROM = '2026-05-01 00:00:00';

    protected static ?string $model = Order::class;
    protected static ?string $slug = 'callcenter/orders';
    protected static ?string $navigationGroup = null;
    protected static ?int $navigationSort = 1;
    protected static ?string $navigationIcon = 'heroicon-o-phone';

    public static function getNavigationLabel(): string
    {
        return __('callcenter.nav.navigation_label');
    }

    protected static function canAccessModule(): bool
    {
        $user = auth('admin')->user();

        if (! $user instanceof \App\Models\User) {
            return false;
        }

        $permissions = [
            'access_callcenter_orders',
            'view_any_callcenter::order',
            'view_callcenter::order',
        ];

        foreach ($permissions as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canViewAny(): bool
    {
        return static::canAccessModule();
    }

    public static function calcDeliveryBaseForState(array $state, ?\App\Models\Shop\Order $record = null): float
    {
        return parent::calcDeliveryBaseFromStateArray($state, $record);
    }

    protected static function isNovaPostOrderForm(): bool
    {
        return (string) config('callcenter.order_form_mode', 'food') === 'nova_post';
    }

    protected static function normalizeNovaPostShippingMethod(mixed $method, bool $selfPickup = false): string
    {
        if ($selfPickup || in_array($method, ['self_pickup', 'pickup'], true)) {
            return 'self_pickup';
        }

        return 'nova_post';
    }

    protected static function novaPostChoiceCacheKey(string $type, string $ref): string
    {
        return 'nova_post:admin_choice:' . $type . ':' . $ref;
    }

    protected static function rememberNovaPostChoice(string $type, array $choice): string
    {
        $ref = (string) ($choice['ref'] ?? '');

        if ($ref !== '') {
            Cache::put(static::novaPostChoiceCacheKey($type, $ref), $choice, now()->addHours(6));
        }

        return $ref;
    }

    protected static function novaPostChoice(string $type, mixed $ref): ?array
    {
        $ref = trim((string) $ref);

        return $ref !== '' ? Cache::get(static::novaPostChoiceCacheKey($type, $ref)) : null;
    }

    protected static function novaPostCityOptions(string $search): array
    {
        if (mb_strlen(trim($search)) < 2) {
            return [];
        }

        try {
            return collect(app(NovaPostApiClient::class)->searchCities($search, 20))
                ->mapWithKeys(function (array $city): array {
                    $ref = static::rememberNovaPostChoice('city', $city);

                    return $ref !== '' ? [$ref => (string) ($city['label'] ?? $city['display_name'] ?? $city['name'] ?? '')] : [];
                })
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    protected static function novaPostWarehouseOptions(Get $get, string $search, int $limit = 30): array
    {
        $cityRef = trim((string) $get('nova_city_ref'));
        $type = (string) ($get('nova_delivery_type') ?? 'warehouse');

        if ($cityRef === '' || $type === 'courier') {
            return [];
        }

        try {
            return collect(app(NovaPostApiClient::class)->searchWarehouses(
                $cityRef,
                $search,
                $limit,
                $type === 'postomat' ? 'postomat' : 'warehouse'
            ))
                ->mapWithKeys(function (array $warehouse): array {
                    $ref = static::rememberNovaPostChoice('warehouse', $warehouse);

                    return $ref !== '' ? [$ref => (string) ($warehouse['label'] ?? $warehouse['name'] ?? '')] : [];
                })
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    protected static function novaPostStreetOptions(Get $get, string $search): array
    {
        $cityRef = trim((string) $get('nova_city_ref'));

        if ($cityRef === '' || mb_strlen(trim($search)) < 2) {
            return [];
        }

        try {
            return collect(app(NovaPostApiClient::class)->searchStreets($cityRef, $search, 20))
                ->mapWithKeys(function (array $street): array {
                    $ref = static::rememberNovaPostChoice('street', $street);

                    return $ref !== '' ? [$ref => (string) ($street['label'] ?? $street['name'] ?? '')] : [];
                })
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    public static function novaPostTtnActionForm(): array
    {
        return [
            Grid::make(12)->schema([
                TextInput::make('weight')
                    ->label('Вага, кг')
                    ->numeric()
                    ->step(0.1)
                    ->minValue(0.1)
                    ->required()
                    ->columnSpan(3),

                TextInput::make('length_cm')
                    ->label('Довжина, см')
                    ->numeric()
                    ->step(1)
                    ->minValue(1)
                    ->required()
                    ->columnSpan(3),

                TextInput::make('width_cm')
                    ->label('Ширина, см')
                    ->numeric()
                    ->step(1)
                    ->minValue(1)
                    ->required()
                    ->columnSpan(3),

                TextInput::make('height_cm')
                    ->label('Висота, см')
                    ->numeric()
                    ->step(1)
                    ->minValue(1)
                    ->required()
                    ->columnSpan(3),

                TextInput::make('seats_amount')
                    ->label('Кількість місць')
                    ->numeric()
                    ->minValue(1)
                    ->required()
                    ->columnSpan(4),

                Select::make('payer_type')
                    ->label('Платник доставки')
                    ->options([
                        'Recipient' => 'Отримувач',
                        'Sender' => 'Відправник',
                    ])
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        if ($state === 'Sender') {
                            $set('payment_method', 'Cash');
                        }
                    })
                    ->native(false)
                    ->columnSpan(4),

                Select::make('payment_method')
                    ->label('Оплата доставки')
                    ->options([
                        'Cash' => 'Готівка',
                        'NonCash' => 'Безготівково',
                    ])
                    ->required()
                    ->native(false)
                    ->columnSpan(4),

                TextInput::make('cost')
                    ->label('Оціночна вартість')
                    ->numeric()
                    ->step(1)
                    ->minValue(1)
                    ->required()
                    ->suffix('грн')
                    ->columnSpan(6),

                TextInput::make('cod_amount')
                    ->label('Післяплата')
                    ->numeric()
                    ->step(1)
                    ->minValue(0)
                    ->suffix('грн')
                    ->columnSpan(6),

                Textarea::make('description')
                    ->label('Опис відправлення')
                    ->maxLength(120)
                    ->required()
                    ->columnSpanFull(),
            ]),
        ];
    }

    public static function novaPostTtnActionDefaults(?Order $record = null): array
    {
        return [
            'weight' => Setting::admin('nova_post.default_weight') ?: config('services.nova_post.price_weight', '0.5'),
            'length_cm' => Setting::admin('nova_post.default_length_cm') ?: 20,
            'width_cm' => Setting::admin('nova_post.default_width_cm') ?: 15,
            'height_cm' => Setting::admin('nova_post.default_height_cm') ?: 10,
            'seats_amount' => Setting::admin('nova_post.default_seats_amount') ?: 1,
            'payer_type' => static::novaPostApiPayerType($record?->nova_payer, Setting::admin('nova_post.default_payer_type') ?: 'Recipient'),
            'payment_method' => Setting::admin('nova_post.default_payment_method') ?: 'Cash',
            'cost' => $record?->nova_declared_value ?: $record?->grand_total ?: Setting::admin('nova_post.default_cost') ?: config('services.nova_post.price_cost', '500'),
            'cod_amount' => $record?->nova_cod_amount,
            'description' => Setting::admin('nova_post.default_description') ?: 'Парфуми',
        ];
    }

    protected static function novaPostApiPayerType(mixed $orderPayer, string $default): string
    {
        return match (mb_strtolower(trim((string) $orderPayer))) {
            'sender' => 'Sender',
            'recipient' => 'Recipient',
            default => in_array($default, ['Sender', 'Recipient'], true) ? $default : 'Recipient',
        };
    }

    public static function applyAwaitingPaymentQuery($query)
    {
        return $query
            ->where('status', OrderStatus::Cart->value)
            ->where(function ($query): void {
                $query
                    ->where('payment', PaymentMethodEnum::LIQPAY->value)
                    ->orWhere(function ($query): void {
                        $query
                            ->where('payment', PaymentMethodEnum::PAYPARTS->value)
                            ->whereIn('payparts_status', Order::AWAITING_PAYPARTS_STATUSES);
                    });
            });
    }

    public static function form(Form $form): Form
    {
        return $form
            ->components([
                Group::make()
                    ->schema([
                        Section::make(__('order.sections.order_items'))
                            ->schema([
                                Placeholder::make('order_composition_preview')
                                    ->label('')
                                    ->hiddenLabel()
                                    ->dehydrated(false)
                                    ->visible(fn (?Order $record): bool => $record !== null)
                                    ->content(fn (?Order $record): HtmlString => static::renderOrderCompositionPreview($record)),
                                static::getDiscoveryOrderActions(),
                                static::getItemsRepeater(),
                            ]),
                        Section::make(__('order.sections.sum_only'))
                            ->schema(static::getCallcenterTotalsSchema())
                            ->columns(),
                    ])
                    ->columnSpan(['lg' => 9]),

                Group::make()
                    ->schema(fn (): array => static::isNovaPostOrderForm()
                        ? static::getNovaPostInfoSchema()
                        : static::getCallcenterInfoTabSchema())
                    ->columnSpan(['lg' => 9]),

                Group::make()
                    ->schema([
                        Section::make(__('order.sections.statuses'))
                            ->schema(fn (): array => static::isNovaPostOrderForm()
                                ? static::getNovaPostStatusesSchema()
                                : static::getCallcenterStatusesSchema()),

                        Tabs::make('callcenter_right_tabs')
                            ->tabs(static::getCallcenterRightTabs())
                            ->activeTab(fn (): int => request()->routeIs('filament.admin.resources.callcenter.orders.create') ? 2 : 1)
                            ->contained(false),

                        Section::make(__('order.sections.metadata'))
                            ->schema(static::getCallcenterMetadataSchema()),
                    ])
                    ->columnSpan(['lg' => 6]),
            ])
            ->columns(24);
    }

    protected static function getCallcenterInfoTabSchema(): array
    {
        $schema = parent::getInfoTabSchema();
        $historyInjected = false;

        foreach ($schema as $component) {
            if (! $component instanceof Grid) {
                continue;
            }

            $fields = $component->getChildComponents();
            $fields = array_values(array_filter($fields, function ($field): bool {
                return ! (method_exists($field, 'getName') && $field->getName() === 'incoming_phone');
            }));
            $clientsIndex = null;

            foreach ($fields as $index => $field) {
                if (! method_exists($field, 'getName')) {
                    continue;
                }

                $name = $field->getName();

                if ($name === 'number' && $field instanceof TextInput) {
                    $field
                        ->hidden()
                        ->dehydrated(false);

                    continue;
                }

                if ($name === 'clients_id' && $field instanceof Select) {
                    $clientsIndex = $index;

                    $field
                        ->label(__('order.fields.client'))
                        ->extraAttributes([
                            'class' => 'callcenter-client-select',
                        ])
                        ->allowHtml()
                        ->live()
                        ->reactive()
                        ->preload(false)
                        ->columnSpan(8)
                        ->getOptionLabelUsing(function ($value) {
                            if (! $value) {
                                return null;
                            }

                            $client = Client::query()->select('id', 'name', 'surname', 'phone')->find($value);

                            return $client ? ($client->phone_pretty . ' · ' . e($client->full_name)) : null;
                        })
                        ->getOptionLabelFromRecordUsing(fn (Client $client) => $client->phone_pretty . ' · ' . e($client->full_name))
                        ->getSearchResultsUsing(function (string $search): array {
                            $digits = preg_replace('/\D+/', '', $search);

                            if (strlen($digits) < 3) {
                                return [];
                            }

                            return Client::query()
                                ->select('id', 'name', 'surname', 'phone')
                                ->whereRaw("REGEXP_REPLACE(phone, '[^0-9]', '') LIKE ?", ["%{$digits}%"])
                                ->orderBy('name')
                                ->limit(50)
                                ->get()
                                ->mapWithKeys(function (Client $client) use ($digits): array {
                                    $phoneDigits = preg_replace('/\D+/', '', (string) $client->phone);
                                    $highlighted = str_replace(
                                        $digits,
                                        '<span style="background:#fde68a;padding:0 2px;border-radius:3px;">' . $digits . '</span>',
                                        $phoneDigits
                                    );

                                    return [
                                        $client->id => $client->phone_pretty
                                            . ' · '
                                            . e($client->full_name)
                                            . ' <span style="color:#64748b;font-size:11px;">['
                                            . $highlighted
                                            . ']</span>',
                                    ];
                                })
                                ->toArray();
                        })
                    ->helperText(function (Get $get) {
                        $clientId = (int) ($get('clients_id') ?? 0);

                        if ($clientId <= 0) {
                            return null;
                        }

                        $client = Client::query()
                            ->with('group')
                            ->find($clientId);

                        $group = $client?->group;
                        $groupName = $group?->display_name;

                        if (! $groupName) {
                            return null;
                        }

                        $isBlacklist = (bool) ($group->is_blacklist ?? false);
                        $style = $isBlacklist
                            ? 'display:inline-block;margin-top:2px;background:#fee2e2;color:#b91c1c;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700;'
                            : 'display:inline-block;margin-top:2px;background:#eff6ff;color:#1d4ed8;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600;';

                        $label = $isBlacklist
                            ? '👎 Группа клиента: ' . $groupName
                            : 'Группа клиента: ' . $groupName;

                        return new \Illuminate\Support\HtmlString(
                            '<span style="' . e($style) . '">'
                            . e($label)
                            . '</span>'
                        );
                    })
                    ->afterStateUpdated(function ($state, Set $set) {
                        $phone = $state
                            ? Client::query()->whereKey($state)->value('phone')
                            : null;

                        if ($phone) {
                            $set('incoming_phone', $phone);
                        }

                        $set('history_refresh', (string) microtime(true));
                    })
                    ->afterStateHydrated(function (Get $get, Set $set) {
                        $id = $get('clients_id');

                        if ($id) {
                            $set('incoming_phone', Client::query()->whereKey($id)->value('phone') ?? '');
                        }
                    })
                        ->createOptionAction(fn (FormAction $action) => $action
                            ->mountUsing(function (Form $form, LivewireComponent $livewire): void {
                                $incomingPhone = static::extractPhoneFromSuggestion((string) data_get($livewire, 'data.incoming_phone', ''));

                                $form->fill([
                                    'phone' => $incomingPhone,
                                    'is_active' => true,
                                ]);
                            })
                        );

                    continue;
                }

                if ($name === 'client_phone_view' && $field instanceof TextInput) {
                    $field
                        ->hidden()
                        ->dehydrated(false);
                }

            }

            if ($clientsIndex !== null) {
                $phoneInput = TextInput::make('incoming_phone')
                    ->label(__('order.fields.phone'))
                    ->placeholder('+380')
                    ->tel()
                    ->extraInputAttributes([
                        'class' => 'callcenter-phone-input',
                        'autocomplete' => 'off',
                    ])
                    ->dehydrated(false)
                    ->columnSpan(4)
                    ->live(debounce: 300)
                    ->afterStateUpdated(function (?string $state, Set $set) {
                        $phone = static::extractPhoneFromSuggestion($state);

                        if ($phone !== (string) $state) {
                            $set('incoming_phone', $phone);
                        }

                        $digits = static::normalizePhone($phone);

                        if (strlen($digits) < 10) {
                            $set('clients_id', null);
                            return;
                        }

                        $clientId = static::findClientIdByPhone($digits);

                        $set('clients_id', $clientId);
                        $set('history_refresh', (string) microtime(true));
                    });

                array_splice($fields, $clientsIndex, 0, [$phoneInput]);
            }

            $hasSourceField = collect($fields)
                ->contains(fn ($field) => method_exists($field, 'getName') && $field->getName() === 'source_id');

            if (! $hasSourceField) {
                $fields[] = Hidden::make('source_id')
                    ->dehydrated(true);
            }

            if (! $historyInjected) {
                $fields[] = Hidden::make('history_refresh')
                    ->default(fn () => (string) microtime(true))
                    ->live()
                    ->dehydrated(false);

                $historyInjected = true;
            }

            $component->schema($fields);
        }

        $notesPos = null;

        foreach ($schema as $index => $component) {
            if (method_exists($component, 'getName') && $component->getName() === 'notes') {
                $notesPos = $index;
                break;
            }
        }

        $extraNotesFields = [
            Textarea::make('kitchen_note')
                ->label(__('callcenter.order.kitchen_info'))
                ->placeholder(__('callcenter.order.kitchen_info_placeholder'))
                ->rows(3)
                ->columnSpanFull(),

            Textarea::make('courier_comment')
                ->label(__('callcenter.order.client_info'))
                ->placeholder(__('callcenter.order.client_info_placeholder'))
                ->rows(3)
                ->columnSpanFull(),
        ];

        if ($notesPos !== null) {
            array_splice($schema, $notesPos + 1, 0, $extraNotesFields);
        } else {
            $schema = array_merge($schema, $extraNotesFields);
        }

        foreach ($schema as $component) {
            if (! method_exists($component, 'getName')) {
                continue;
            }

            if ($component->getName() !== 'selected_address_id' || ! $component instanceof Select) {
                continue;
            }

            $component->default('-1');
        }

        return $schema;
    }

    protected static function getNovaPostInfoSchema(): array
    {
        return [
            Hidden::make('currency')->default('UAH')->dehydrated(true),
            Hidden::make('source_id')->dehydrated(true),
            Hidden::make('history_refresh')->default(fn () => (string) microtime(true))->live()->dehydrated(false),
            Hidden::make('incoming_phone')->dehydrated(false),
            Hidden::make('client_address_id')->dehydrated(true),
            Hidden::make('self_pickup')->default(false)->dehydrated(true),
            Hidden::make('as_soon_possible')->default(false)->dehydrated(true),
            Hidden::make('dat')->default(fn (?Order $record) => $record?->dat ?? now()->toDateString())->dehydrated(true),
            Hidden::make('time_start')->default(fn (?Order $record) => $record?->time_start ?? now()->format('H:i'))->dehydrated(true),
            Hidden::make('date_order')->default(fn (?Order $record) => $record?->date_order ?? now()->toDateString())->dehydrated(true),
            Hidden::make('time_order')->default(fn (?Order $record) => $record?->time_order ?? now()->format('H:i'))->dehydrated(true),

            Section::make('Клієнт')
                ->schema([
                    Grid::make(12)->schema([
                        TextInput::make('incoming_phone_ui')
                            ->label(__('order.fields.phone'))
                            ->placeholder('+380')
                            ->tel()
                            ->extraInputAttributes([
                                'class' => 'callcenter-phone-input',
                                'autocomplete' => 'off',
                                'wire:ignore' => true,
                            ])
                            ->dehydrated(false)
                            ->columnSpan(4)
                            ->afterStateHydrated(function (TextInput $component, mixed $state, Get $get): void {
                                if (filled($state)) {
                                    return;
                                }
                                $id = $get('clients_id');
                                $phone = $id
                                    ? Client::query()->whereKey($id)->value('phone')
                                    : ((string) ($get('incoming_phone') ?? ''));

                                $component->state($phone ?: '');
                            })
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                $phone = static::extractPhoneFromSuggestion($state);
                                $digits = static::normalizePhone($phone);
                                $set('incoming_phone', $phone);

                                if (strlen($digits) < 10) {
                                    $set('clients_id', null);
                                    return;
                                }

                                $set('clients_id', static::findClientIdByPhone($digits));
                                $set('history_refresh', (string) microtime(true));
                            }),

                        Select::make('clients_id')
                            ->label(__('order.fields.client'))
                            ->extraAttributes(['class' => 'callcenter-client-select'])
                            ->createOptionForm(fn (Form $form) => \App\Filament\Resources\ClientResource::form($form))
                            ->createOptionUsing(fn (array $data) => Client::create($data)->getKey())
                            ->createOptionAction(fn (FormAction $action, Get $get) => $action
                                ->modalHeading('Створення клієнта')
                                ->modalSubmitActionLabel('Створити')
                                ->mountUsing(function (Form $form) use ($get): void {
                                    $form->fill([
                                        'phone' => $get('incoming_phone_ui') ?: $get('incoming_phone'),
                                    ]);
                                }))
                            ->allowHtml()
                            ->searchable()
                            ->preload(false)
                            ->live()
                            ->reactive()
                            ->columnSpan(8)
                            ->getOptionLabelUsing(function ($value) {
                                if (! $value) {
                                    return null;
                                }

                                $client = Client::query()->select('id', 'name', 'surname', 'phone')->find($value);

                                return $client ? ($client->phone_pretty . ' · ' . e($client->full_name)) : null;
                            })
                            ->getOptionLabelFromRecordUsing(fn (Client $client) => $client->phone_pretty . ' · ' . e($client->full_name))
                            ->getSearchResultsUsing(function (string $search): array {
                                $digits = preg_replace('/\D+/', '', $search);

                                $search = trim($search);
                                if (mb_strlen($search) < 3) {
                                    return [];
                                }

                                return Client::query()
                                    ->select('id', 'name', 'surname', 'phone')
                                    ->where(function ($query) use ($search, $digits): void {
                                        $query->where('name', 'like', "%{$search}%")
                                            ->orWhere('surname', 'like', "%{$search}%")
                                            ->orWhere('email', 'like', "%{$search}%");
                                        if ($digits !== '') {
                                            $query->orWhereRaw("REGEXP_REPLACE(phone, '[^0-9]', '') LIKE ?", ["%{$digits}%"]);
                                        }
                                    })
                                    ->orderBy('name')
                                    ->limit(50)
                                    ->get()
                                    ->mapWithKeys(fn (Client $client): array => [
                                        $client->id => $client->phone_pretty . ' · ' . e($client->full_name),
                                    ])
                                    ->toArray();
                            })
                            ->afterStateUpdated(function ($state, Set $set): void {
                                $phone = $state
                                    ? Client::query()->whereKey($state)->value('phone')
                                    : null;

                                if ($phone) {
                                    $set('incoming_phone', $phone);
                                    $set('incoming_phone_ui', $phone);
                                }

                                $set('history_refresh', (string) microtime(true));
                            }),
                    ]),
                ]),

            Section::make('Доставка та отримувач')
                ->schema([
                    Grid::make(12)->schema([
                        Select::make('shipping_method')
                            ->label('Спосіб доставки')
                            ->options([
                                'nova_post' => 'Нова пошта',
                                'self_pickup' => 'Самовивіз',
                            ])
                            ->default('nova_post')
                            ->afterStateHydrated(function (Select $component, mixed $state, ?Order $record): void {
                                $component->state(static::normalizeNovaPostShippingMethod($state, (bool) ($record?->self_pickup ?? false)));
                            })
                            ->dehydrateStateUsing(fn (mixed $state): string => static::normalizeNovaPostShippingMethod($state))
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                if (static::normalizeNovaPostShippingMethod($state) === 'self_pickup') {
                                    $set('nova_delivery_type', null);
                                    $set('nova_city', '');
                                    $set('nova_city_details', '');
                                    $set('nova_city_ref', '');
                                    $set('nova_warehouse', '');
                                    $set('nova_warehouse_ref', '');
                                    $set('client_address_id', null);
                                    $set('selected_address_id', null);
                                } else {
                                    $set('nova_delivery_type', 'warehouse');
                                }
                            })
                            ->columnSpan(4),

                        Select::make('nova_delivery_type')
                            ->label('Тип доставки')
                            ->options([
                                'warehouse' => 'Відділення',
                                'postomat' => 'Поштомат',
                                'courier' => 'Курʼєр',
                            ])
                            ->default('warehouse')
                            ->native(false)
                            ->live()
                            ->afterStateHydrated(function (Select $component, mixed $state, ?Order $record): void {
                                if ($record?->shipping_method === 'courier') {
                                    $component->state('courier');
                                    return;
                                }

                                $component->state($state ?: 'warehouse');
                            })
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $set('nova_warehouse', '');
                                $set('nova_warehouse_ref', '');

                                if ($state !== 'courier') {
                                    $set('client_address_id', null);
                                    $set('selected_address_id', null);
                                }
                            })
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post')
                            ->columnSpan(8),

                        Select::make('nova_city_ref')
                            ->label('Населений пункт')
                            ->placeholder('м. Київ')
                            ->searchable()
                            ->preload(false)
                            ->live()
                            ->getSearchResultsUsing(fn (string $search): array => static::novaPostCityOptions($search))
                            ->getOptionLabelUsing(fn ($value, Get $get): ?string => trim((string) $get('nova_city')) !== ''
                                ? trim((string) $get('nova_city') . (filled($get('nova_city_details')) ? ' - ' . $get('nova_city_details') : ''))
                                : null)
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $city = static::novaPostChoice('city', $state);
                                $set('nova_city', (string) ($city['display_name'] ?? $city['name'] ?? ''));
                                $set('nova_city_details', (string) ($city['details'] ?? ''));
                                $set('nova_warehouse', '');
                                $set('nova_warehouse_ref', '');
                                $set('address.city', trim((string) (($city['display_name'] ?? $city['name'] ?? '') . (! empty($city['details']) ? ', ' . $city['details'] : ''))));
                                $set('address.street', '');
                                $set('address.street_place_id', '');
                            })
                            ->helperText(fn (Get $get): ?string => filled($get('nova_city_details'))
                                ? (string) $get('nova_city_details')
                                : null)
                            ->required(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post')
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post')
                            ->columnSpan(12),

                        Hidden::make('nova_city')
                            ->dehydrated(true),

                        Hidden::make('nova_city_details')
                            ->dehydrated(true),

                        Select::make('nova_warehouse_ref')
                            ->label(fn (Get $get): string => match ((string) ($get('nova_delivery_type') ?? 'warehouse')) {
                                'postomat' => 'Поштомат',
                                default => 'Відділення',
                            })
                            ->placeholder('№25, вул. Хрещатик, 25')
                            ->searchable()
                            ->options(fn (Get $get): array => static::novaPostWarehouseOptions($get, '', 10))
                            ->preload()
                            ->live()
                            ->getSearchResultsUsing(fn (string $search, Get $get): array => static::novaPostWarehouseOptions($get, $search))
                            ->getOptionLabelUsing(fn ($value, Get $get): ?string => filled($get('nova_warehouse')) ? (string) $get('nova_warehouse') : null)
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $warehouse = static::novaPostChoice('warehouse', $state);
                                $set('nova_warehouse', (string) ($warehouse['label'] ?? $warehouse['name'] ?? ''));
                            })
                            ->required(fn (Get $get): bool => in_array((string) $get('nova_delivery_type'), ['warehouse', 'postomat'], true))
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'
                                && in_array((string) $get('nova_delivery_type'), ['warehouse', 'postomat'], true))
                            ->columnSpan(12),

                        Hidden::make('nova_warehouse')
                            ->dehydrated(true),

                        Hidden::make('selected_address_id')
                            ->default(fn (?Order $record): ?string => $record?->client_address_id ? (string) $record->client_address_id : '-1')
                            ->afterStateHydrated(function (Hidden $component, ?Order $record, Set $set): void {
                                if (! $record?->client_address_id) {
                                    $component->state('-1');
                                    return;
                                }

                                $component->state((string) $record->client_address_id);
                                $address = ClientAddress::query()->find($record->client_address_id);

                                if (! $address) {
                                    return;
                                }

                                $set('address', $address->only([
                                    'street',
                                    'house',
                                    'apartment',
                                    'floor',
                                    'entrance',
                                    'bring_to_floor',
                                    'elevator',
                                    'city',
                                    'street_place_id',
                                    'formatted_address',
                                    'type',
                                    'is_private_house',
                                ]));
                            })
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier'),

                        Select::make('address.street_place_id')
                            ->label('Вулиця')
                            ->placeholder('Почніть вводити вулицю')
                            ->searchable()
                            ->preload(false)
                            ->live()
                            ->getSearchResultsUsing(fn (string $search, Get $get): array => static::novaPostStreetOptions($get, $search))
                            ->getOptionLabelUsing(fn ($value, Get $get): ?string => filled($get('address.street')) ? (string) $get('address.street') : null)
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $street = static::novaPostChoice('street', $state);
                                $set('address.street', (string) ($street['label'] ?? $street['name'] ?? ''));
                                $set('selected_address_id', '-1');
                            })
                            ->required(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'
                                && (string) $get('nova_delivery_type') === 'courier')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->columnSpan(7),

                        Hidden::make('address.street')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier'),

                        TextInput::make('address.house')
                            ->label('Будинок')
                            ->required(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'
                                && (string) $get('nova_delivery_type') === 'courier')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->maxLength(40)
                            ->columnSpan(3),

                        TextInput::make('address.apartment')
                            ->label('Квартира')
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'
                                && (string) $get('nova_delivery_type') === 'courier')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->maxLength(40)
                            ->columnSpan(2),

                        Toggle::make('address.bring_to_floor')
                            ->label('Підняти на поверх')
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'
                                && (string) $get('nova_delivery_type') === 'courier')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->columnSpan(4),

                        TextInput::make('address.floor')
                            ->label('Поверх')
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'
                                && (string) $get('nova_delivery_type') === 'courier')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->maxLength(20)
                            ->columnSpan(2),

                        Select::make('address.elevator')
                            ->label('Ліфт')
                            ->options([
                                'yes' => 'Є вантажний ліфт',
                                'no' => 'Немає вантажного ліфта',
                                'unknown' => 'Невідомо',
                            ])
                            ->native(false)
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'
                                && (string) $get('nova_delivery_type') === 'courier')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->columnSpan(3),

                        TextInput::make('address.entrance')
                            ->label('Підʼїзд')
                            ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'
                                && (string) $get('nova_delivery_type') === 'courier')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier')
                            ->maxLength(40)
                            ->columnSpan(3),

                        Hidden::make('address.city')
                            ->default(fn (?Order $record): string => trim((string) ($record?->nova_city ?? '') . (filled($record?->nova_city_details) ? ', ' . $record?->nova_city_details : '')))
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier'),

                        Hidden::make('address.type')
                            ->default('home')
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier'),

                        Hidden::make('address.is_private_house')
                            ->default(false)
                            ->dehydrated(fn (Get $get): bool => (string) $get('nova_delivery_type') === 'courier'),

                        TextInput::make('recipient_surname')
                            ->label('Прізвище отримувача')
                            ->maxLength(255)
                            ->columnSpan(4),

                        TextInput::make('recipient_name')
                            ->label('Імʼя отримувача')
                            ->maxLength(255)
                            ->columnSpan(4),

                        TextInput::make('recipient_phone')
                            ->label('Телефон отримувача')
                            ->tel()
                            ->maxLength(32)
                            ->columnSpan(4),

                        Select::make('payment')
                            ->label(__('order.fields.payment_method'))
                            ->options(static::paymentOptionsAdmin())
                            ->required()
                            ->native(false)
                            ->searchable()
                            ->default(PaymentMethodEnum::LIQPAY->value)
                            ->live()
                            ->columnSpan(6),

                        TextInput::make('shipping_price')
                            ->label('Вартість доставки')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('грн')
                            ->default(0)
                            ->columnSpan(3),

                        TextInput::make('nova_declared_value')
                            ->label('Оціночна вартість')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('грн')
                            ->columnSpan(3),
                    ]),
                ]),

            Section::make('Нова пошта')
                ->schema([
                    Grid::make(12)->schema([
                        TextInput::make('nova_ttn')
                            ->label('ТТН')
                            ->placeholder('20451234567890')
                            ->maxLength(32)
                            ->suffixAction(
                                FormAction::make('copy_ttn')
                                    ->icon('heroicon-m-clipboard')
                                    ->label('Копіювати')
                                    ->action(fn () => null)
                            )
                            ->columnSpan(4),

                        Select::make('nova_status')
                            ->label('Статус НП')
                            ->options(fn (Get $get): array => static::novaPostTrackingStatusLabels((string) $get('nova_delivery_type')))
                            ->native(false)
                            ->columnSpan(4),

                        TextInput::make('nova_tariff_type')
                            ->label('Тариф')
                            ->placeholder('Склад-Склад')
                            ->maxLength(80)
                            ->columnSpan(4),

                        Select::make('nova_payer')
                            ->label('Платник доставки')
                            ->options([
                                'sender' => 'Відправник',
                                'recipient' => 'Отримувач',
                            ])
                            ->default('recipient')
                            ->native(false)
                            ->columnSpan(4),

                        TextInput::make('nova_cod_amount')
                            ->label('Післяплата')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('грн')
                            ->columnSpan(4),

                        TextInput::make('nova_ttn_created_at')
                            ->label('Дата створення ТТН')
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn ($state) => $state instanceof \DateTimeInterface
                                ? Carbon::instance($state)->format('d.m.Y H:i')
                                : $state)
                            ->columnSpan(4),
                    ]),

                    Actions::make([
                        FormAction::make('create_nova_ttn')
                            ->label('Створити ТТН')
                            ->icon('heroicon-m-truck')
                            ->color('success')
                            ->requiresConfirmation()
                            ->modalHeading('Створити ТТН Нової пошти')
                            ->modalDescription('Поточні дані замовлення будуть збережені, після цього буде створена реальна ТТН через API Нової пошти.')
                            ->modalSubmitActionLabel('Створити ТТН')
                            ->form(static::novaPostTtnActionForm())
                            ->fillForm(fn (?Order $record): array => static::novaPostTtnActionDefaults($record))
                            ->disabled(fn (Get $get): bool => filled($get('nova_ttn')))
                            ->action(function (array $data, LivewireComponent $livewire): void {
                                if (method_exists($livewire, 'createNovaPostTtn')) {
                                    $livewire->createNovaPostTtn($data);
                                }
                            }),
                        FormAction::make('print_nova_ttn')
                            ->label('Друк ТТН')
                            ->icon('heroicon-m-printer')
                            ->url(fn (?Order $record): ?string => $record?->nova_ttn
                                ? route('admin.callcenter.orders.nova-post.print', ['order' => $record])
                                : null)
                            ->openUrlInNewTab()
                            ->disabled(fn (Get $get): bool => blank($get('nova_ttn'))),
                        FormAction::make('print_nova_marking')
                            ->label('Маркування')
                            ->icon('heroicon-m-tag')
                            ->color('primary')
                            ->url(fn (?Order $record): ?string => $record?->nova_ttn
                                ? route('admin.callcenter.orders.nova-post.marking', ['order' => $record])
                                : null)
                            ->openUrlInNewTab()
                            ->disabled(fn (Get $get): bool => blank($get('nova_ttn')) || (string) $get('nova_status') === 'cancelled'),
                        FormAction::make('track_nova_ttn')
                            ->label('Відстежити')
                            ->icon('heroicon-m-arrow-top-right-on-square')
                            ->url(fn (?Order $record): ?string => $record?->nova_ttn
                                ? 'https://novaposhta.ua/tracking/' . rawurlencode((string) $record->nova_ttn)
                                : null)
                            ->openUrlInNewTab()
                            ->disabled(fn (Get $get): bool => blank($get('nova_ttn'))),
                        FormAction::make('refresh_nova_status')
                            ->label('Оновити статус')
                            ->icon('heroicon-m-arrow-path')
                            ->color('gray')
                            ->action(function (LivewireComponent $livewire): void {
                                if (method_exists($livewire, 'refreshNovaPostStatus')) {
                                    $livewire->refreshNovaPostStatus();
                                }
                            })
                            ->disabled(fn (Get $get): bool => blank($get('nova_ttn'))),
                        FormAction::make('cancel_nova_ttn')
                            ->label('Скасувати ТТН')
                            ->icon('heroicon-m-trash')
                            ->color('danger')
                            ->requiresConfirmation()
                            ->modalHeading('Скасувати ТТН Нової пошти')
                            ->modalDescription('ТТН буде скасована через API Нової пошти. Дію не можна виконати повторно для вже скасованої ТТН.')
                            ->modalSubmitActionLabel('Скасувати ТТН')
                            ->action(function (LivewireComponent $livewire): void {
                                if (method_exists($livewire, 'cancelNovaPostTtn')) {
                                    $livewire->cancelNovaPostTtn();
                                }
                            })
                            ->disabled(fn (Get $get): bool => blank($get('nova_ttn')) || (string) $get('nova_status') === 'cancelled'),
                    ])->columnSpanFull(),
                ])
                ->visible(fn (Get $get): bool => static::normalizeNovaPostShippingMethod($get('shipping_method')) === 'nova_post'),

            Section::make('Примітка')
                ->schema([
                    Textarea::make('notes')
                        ->label('')
                        ->hiddenLabel()
                        ->placeholder('Додаткова інформація по замовленню...')
                        ->rows(4)
                        ->columnSpanFull(),
                ]),
        ];
    }

    protected static function normalizePhone(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?? '';
    }

    protected static function isCashalotFiscalPayment(mixed $payment): bool
    {
        $value = $payment instanceof PaymentMethodEnum ? $payment->value : (int) $payment;

        return in_array($value, [
            PaymentMethodEnum::CASH->value,
            PaymentMethodEnum::POS->value,
        ], true);
    }

    protected static function extractPhoneFromSuggestion(?string $value): string
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return '';
        }

        if (str_contains($raw, ' - ')) {
            $raw = trim(explode(' - ', $raw, 2)[0] ?? '');
        }

        return $raw;
    }

    protected static function findClientIdByPhone(string $digits): ?int
    {
        $digits = static::normalizePhone($digits);

        if (strlen($digits) < 10) {
            return null;
        }

        $tail10 = substr($digits, -10);

        $clients = Client::query()
            ->select('id', 'phone')
            ->whereRaw("REGEXP_REPLACE(phone, '[^0-9]', '') LIKE ?", ["%{$tail10}%"])
            ->limit(50)
            ->get();

        if ($clients->isEmpty()) {
            return null;
        }

        $exact = $clients->first(function (Client $client) use ($digits): bool {
            return static::normalizePhone($client->phone) === $digits;
        });

        if ($exact) {
            return $exact->id;
        }

        $tailMatches = $clients->filter(function (Client $client) use ($tail10): bool {
            return str_ends_with(static::normalizePhone($client->phone), $tail10);
        })->values();

        if ($tailMatches->count() === 1) {
            return $tailMatches->first()->id;
        }

        return null;
    }

    public static function getItemsRepeater(): Repeater
    {
        $defaultLocale = config('app.locale', 'uk');
        $itemsView = static::getOrderItemsView();

        return TableRepeater::make('items')
            ->relationship()
            ->label('')
            ->extraAttributes([
                'class' => 'callcenter-items-table callcenter-items-table--' . $itemsView
                    . (static::isNovaPostOrderForm() ? ' callcenter-items-table--nova-post' : ''),
            ])
            ->visible(fn (?Order $record): bool => $record === null || (! static::isNovaPostOrderForm() && ! static::hasDiscoverySets($record)))
            ->afterStateUpdated(function (Set $set, Get $get): void {
                static::recalculateShippingFromCurrentForm($get, $set, null);
            })
            ->addActionLabel(__('order.actions.add_item'))
            ->headers([
                Header::make('kitchen_note_action')
                    ->label('')
                    ->align('center')
                    ->width('4%'),
                Header::make('product_card')
                    ->label('Товар')
                    ->width($itemsView === 'photo' ? '62%' : '0%'),
                Header::make('product_id')
                    ->label(__('order.fields.product'))
                    ->width($itemsView === 'photo' ? '0%' : '44%')
                    ->markAsRequired(),
                Header::make('unit')
                    ->label(__('callcenter.order.unit_short'))
                    ->align('center')
                    ->width($itemsView === 'photo' ? '0%' : '8%'),
                Header::make('qty')
                    ->label(__('callcenter.order.qty_short'))
                    ->align('center')
                    ->width('8%')
                    ->markAsRequired(),
                Header::make('unit_price')
                    ->label(__('order.fields.price'))
                    ->align('center')
                    ->width($itemsView === 'photo' ? '9%' : '10%')
                    ->markAsRequired(),
                Header::make('item_total')
                    ->label(__('order.fields.sum'))
                    ->align('center')
                    ->width($itemsView === 'photo' ? '9%' : '10%'),
                Header::make('time_discount_marker')
                    ->label(__('order.columns.discount'))
                    ->align('center')
                    ->width($itemsView === 'photo' ? '12%' : '16%'),
            ])
            ->streamlined()
            ->showLabels(false)
            ->reorderable(false)
            ->deleteAction(fn ($action) => $action
                ->requiresConfirmation()
                ->modalHeading(__('order.modals.delete_item_heading'))
                ->modalDescription(__('order.modals.delete_item_description'))
                ->modalSubmitActionLabel(__('order.actions.delete'))
                ->modalCancelActionLabel(__('order.actions.cancel'))
                ->color('danger')
                ->action(function (array $arguments, Repeater $component, $livewire): void {
                $items = $component->getState();
                $itemKey = $arguments['item'] ?? null;

                if ($itemKey === null || ! isset($items[$itemKey])) {
                    return;
                }

                $row = is_array($items[$itemKey]) ? $items[$itemKey] : (array) $items[$itemKey];
                $orderItemId = (int) ($row['id'] ?? 0);

                if ($orderItemId > 0 && isset($livewire->record) && $livewire->record?->exists) {
                    OrderItem::query()->whereKey($orderItemId)->delete();

                    app(\App\Services\OrderPricing::class)->recalc($livewire->record);
                    $livewire->record->recalculateTotalPrice();
                }

                unset($items[$itemKey]);
                $component->state($items);
                $component->callAfterStateUpdated();

                if (isset($livewire->data) && is_array($livewire->data)) {
                    $livewire->data['delivery_price_auto'] = 'items_delete_' . microtime(true);
                }
            }))
            ->defaultItems(0)
            ->schema([
                Placeholder::make('kitchen_note_action')
                    ->label('')
                    ->hiddenLabel()
                    ->extraAttributes([
                        'class' => 'text-center',
                    ])
                    ->content(function (Get $get) {
                        $note = trim((string) ($get('kitchen_note') ?? ''));
                        $noteEscaped = e($note);
                        $orderItemId = (int) ($get('id') ?? 0);
                        $marker = static::isDiscoverySetFormState($get)
                            ? '<span class="callcenter-discovery-child-marker" aria-hidden="true"></span>'
                            : '';
                        $buttonClass = $note !== ''
                            ? 'callcenter-kitchen-note-btn is-active'
                            : 'callcenter-kitchen-note-btn';

                        return new \Illuminate\Support\HtmlString(
                            $marker
                            . '<div x-data="{ open: false }" class="relative flex justify-center">'
                            . '<button type="button" class="' . $buttonClass . '" title="' . e(__('callcenter.order.kitchen_info')) . '" @click.prevent="open = !open">+</button>'
                            . '<div x-show="open" x-cloak @click.outside="open = false" class="callcenter-kitchen-note-popover">'
                            . '<textarea class="callcenter-kitchen-note-textarea" rows="4" placeholder="Например: без лука, хорошо пропечь, двойная начинка">' . $noteEscaped . '</textarea>'
                            . '<div class="callcenter-kitchen-note-actions">'
                            . '<button type="button" class="callcenter-kitchen-note-save" data-order-item-id="' . $orderItemId . '" @click.prevent.stop="window.callcenterHandleKitchenNoteSave($el, $wire); open = false;">' . e(__('order.actions.save')) . '</button>'
                            . '<button type="button" class="callcenter-kitchen-note-cancel" @click.prevent.stop="open = false">' . e(__('order.actions.cancel')) . '</button>'
                            . '</div>'
                            . '</div>'
                            . '</div>'
                        );
                    }),

                Placeholder::make('product_card')
                    ->label('')
                    ->hiddenLabel()
                    ->extraAttributes([
                        'class' => 'callcenter-product-card-cell',
                    ])
                    ->content(function (Get $get) use ($defaultLocale): HtmlString {
                        $meta = $get('meta');

                        return static::renderOrderItemProductCard(
                            (int) ($get('product_id') ?? 0),
                            $defaultLocale,
                            (float) ($get('qty') ?? 0),
                            (int) ($get('id') ?? 0),
                        );
                    }),

                Select::make('product_id')
                    ->extraAttributes([
                        'class' => 'callcenter-inline-select',
                    ])
                    ->searchable()
                    ->preload(false)
                    ->optionsLimit(50)
                    ->getSearchResultsUsing(function (string $search) use ($defaultLocale) {
                        $search = trim($search);

                        $query = \App\Models\Shop\Product::query()
                            ->select(['id', 'title', 'short_name', 'parent_id', 'sort', 'sku'])
                            ->where('in_stock', 1);

                        if ($search !== '') {
                            $like = "%{$search}%";

                            $query->where(function ($searchQuery) use ($like, $defaultLocale) {
                                $searchQuery
                                    ->where(function ($w) use ($like, $defaultLocale) {
                                        $w->whereRaw("JSON_VALID(title) AND JSON_UNQUOTE(JSON_EXTRACT(title, ?)) LIKE ?", ["$.{$defaultLocale}", $like])
                                            ->orWhereRaw("NOT JSON_VALID(title) AND title LIKE ?", [$like]);
                                    })
                                    ->orWhere(function ($w) use ($like, $defaultLocale) {
                                        $w->whereRaw("JSON_VALID(short_name) AND JSON_UNQUOTE(JSON_EXTRACT(short_name, ?)) LIKE ?", ["$.{$defaultLocale}", $like])
                                            ->orWhereRaw("NOT JSON_VALID(short_name) AND short_name LIKE ?", [$like]);
                                    })
                                    ->orWhere('sku', 'like', $like);
                            });
                        }

                        $query->orderByRaw("COALESCE(parent_id, id) ASC")
                            ->orderByRaw("CASE WHEN parent_id IS NULL THEN 0 ELSE 1 END ASC")
                            ->orderBy('sort')
                            ->orderBy('id')
                            ->limit(50);

                        $items = $query->get();

                        return $items->mapWithKeys(fn ($product) => [
                            $product->id => static::productLabel($product, $defaultLocale),
                        ])->toArray();
                    })
                    ->getOptionLabelUsing(function ($value) use ($defaultLocale) {
                        if (! $value) {
                            return null;
                        }

                        $product = \App\Models\Shop\Product::query()
                            ->select(['id', 'title', 'short_name', 'parent_id', 'sku'])
                            ->find($value);

                        return $product ? static::productLabel($product, $defaultLocale) : null;
                    })
                    ->required()
                    ->disabled(fn (Get $get): bool => static::isDiscoverySetFormState($get))
                    ->reactive()
                    ->afterStateUpdated(function ($state, Set $set) {
                        $product = \App\Models\Shop\Product::find($state);

                        if (! $product) {
                            $set('product_id', null);
                            $set('unit_price', 0);
                            $set('product_snapshot', null);

                            return;
                        }

                        $set('unit_price', number_format((float) ($product->price ?? 0), 1, '.', ''));
                        $set('product_snapshot', null);
                    }),

                Placeholder::make('unit')
                    ->label('')
                    ->hiddenLabel()
                    ->extraAttributes([
                        'class' => 'text-center callcenter-unit-text',
                    ])
                    ->content(function (Get $get): HtmlString {
                        $productId = (int) ($get('product_id') ?? 0);

                        if (! $productId) {
                            return new HtmlString('<span class="callcenter-unit-with-tooltip"><span class="callcenter-unit-value">-</span><span class="callcenter-unit-tooltip" role="tooltip">Описание отсутствует</span></span>');
                        }

                        $unit = static::getOrderItemUnitLabel(
                            $productId,
                            (float) ($get('qty') ?? 0),
                            (array) ($get('product_snapshot') ?? []),
                            (int) ($get('id') ?? 0),
                        );
                        $description = static::getProductDescriptionForTooltip($productId);

                        return new HtmlString(
                            '<span class="callcenter-unit-with-tooltip">'
                            . '<span class="callcenter-unit-value">' . e($unit) . '</span>'
                            . '<span class="callcenter-unit-tooltip" role="tooltip">' . e($description) . '</span>'
                            . '</span>'
                        );
                    }),

                TextInput::make('qty')
                    ->extraFieldWrapperAttributes([
                        'class' => 'callcenter-inline-editable-wrapper callcenter-inline-qty-wrapper',
                    ])
                    ->extraInputAttributes([
                        'class' => 'callcenter-inline-input-qty',
                    ])
                    ->numeric()
                    ->default(1)
                    ->minValue(1)
                    ->required()
                    ->disabled(fn (Get $get): bool => static::isDiscoverySetFormState($get))
                    ->live(debounce: 250)
                    ->afterStateUpdated(function ($state, Set $set, Get $get, $livewire): void {
                        static::persistOrderItemInlineChanges($get, ['qty' => max(1, (int) $state)], $livewire);
                        static::recalculateShippingFromCurrentForm($get, $set, null);
                    }),

                TextInput::make('unit_price')
                    ->extraFieldWrapperAttributes([
                        'class' => 'callcenter-inline-editable-wrapper callcenter-inline-price-wrapper',
                    ])
                    ->extraInputAttributes([
                        'class' => 'callcenter-inline-input-price',
                    ])
                    ->rule('numeric')
                    ->inputMode('decimal')
                    ->required()
                    ->disabled(fn (Get $get): bool => static::isDiscoverySetFormState($get))
                    ->live(debounce: 300)
                    ->afterStateUpdated(function ($state, Set $set, Get $get, $livewire): void {
                        $normalized = (float) str_replace(',', '.', (string) $state);
                        static::persistOrderItemInlineChanges($get, ['unit_price' => $normalized], $livewire);
                        static::recalculateShippingFromCurrentForm($get, $set, null);
                    }),

                Placeholder::make('item_total')
                    ->label('')
                    ->hiddenLabel()
                    ->extraAttributes([
                        'class' => 'text-right callcenter-inline-item-total',
                    ])
                    ->content(function (Get $get) {
                        $qty = (float) ($get('qty') ?? 0);
                        $price = (float) ($get('unit_price') ?? 0);

                        return number_format($qty * $price, 1, ',', ' ');
                    }),

                TextInput::make('manual_discount_amount')
                    ->dehydrated(false)
                    ->extraFieldWrapperAttributes([
                        'class' => 'callcenter-inline-editable-wrapper callcenter-inline-discount-wrapper',
                    ])
                    ->extraInputAttributes([
                        'class' => 'callcenter-inline-input-discount',
                        'data-inline-open' => 'dblclick',
                        'title' => 'Подвійний клік для зміни знижки',
                    ])
                    ->rule('numeric')
                    ->inputMode('decimal')
                    ->disabled(fn (Get $get): bool => static::isDiscoverySetFormState($get))
                    ->helperText(function (Get $get): ?HtmlString {
                        $virtual = static::resolveVirtualItemDiscountMeta($get);

                        if (! $virtual) {
                            return null;
                        }

                        $amount = number_format((float) $virtual['amount'], 2, ',', ' ');

                        return new HtmlString(
                            '<span style="display:block;width:100%;text-align:right;color:#16a34a;font-size:11px;font-weight:700;line-height:1.2;">'
                            . e($amount)
                            . '</span>'
                        );
                    })
                    ->afterStateHydrated(function ($component, Get $get): void {
                        $orderItemId = (int) ($get('id') ?? 0);

                        if ($orderItemId <= 0) {
                            $component->state(null);

                            return;
                        }

                        $component->state(static::resolveCurrentItemDiscountValue($orderItemId));
                    })
                    ->live(debounce: 300)
                    ->afterStateUpdated(function ($state, Set $set, Get $get, $livewire): void {
                        static::persistOrderItemManualDiscount($get, $state, $livewire);

                        $orderItemId = (int) ($get('id') ?? 0);
                        if ($orderItemId > 0) {
                            $set('manual_discount_amount', static::resolveCurrentItemDiscountValue($orderItemId));
                        }
                    }),

                Hidden::make('id')->dehydrated(false),

                Hidden::make('kitchen_note')
                    ->live(debounce: 400)
                    ->afterStateUpdated(function ($state, Get $get, $livewire): void {
                        $note = trim((string) $state);

                        static::persistOrderItemInlineChanges(
                            $get,
                            ['kitchen_note' => $note !== '' ? $note : null],
                            $livewire
                        );
                    }),
            ])
            ->required();
    }

    protected static function getDiscoveryOrderActions(): Actions
    {
        $defaultLocale = config('app.locale', 'uk');

        return Actions::make([
            FormAction::make('add_regular_order_item')
                ->label(__('order.actions.add_item'))
                ->icon('heroicon-o-plus')
                ->modalHeading(__('order.actions.add_item'))
                ->form([
                    Select::make('product_id')
                        ->label(__('order.fields.product'))
                        ->searchable()
                        ->preload(false)
                        ->optionsLimit(50)
                        ->getSearchResultsUsing(fn (string $search): array => static::searchOrderProductOptions($search, $defaultLocale))
                        ->getOptionLabelUsing(fn ($value): ?string => static::getOrderProductOptionLabel($value, $defaultLocale))
                        ->required(),
                    TextInput::make('qty')
                        ->label(__('callcenter.order.qty_short'))
                        ->numeric()
                        ->default(1)
                        ->minValue(1)
                        ->required(),
                    TextInput::make('unit_price')
                        ->label(__('order.fields.price'))
                        ->rule('numeric')
                        ->inputMode('decimal')
                        ->helperText('Если оставить пустым, цена возьмется из товара.'),
                ])
                ->action(function (array $data, $livewire): void {
                    if (! isset($livewire->record) || ! $livewire->record?->exists) {
                        return;
                    }

                    $product = Product::query()->find((int) ($data['product_id'] ?? 0));

                    if (! $product) {
                        return;
                    }

                    $price = trim((string) ($data['unit_price'] ?? ''));
                    $unitPrice = $price !== ''
                        ? (float) str_replace(',', '.', $price)
                        : (float) ($product->price ?? 0);

                    $livewire->record->items()->create([
                        'product_id' => (int) $product->id,
                        'qty' => max(1, (int) ($data['qty'] ?? 1)),
                        'unit_price' => max(0, $unitPrice),
                        'currency' => 'UAH',
                    ]);

                    static::refreshOrderAfterItemsChange($livewire);
                }),
        ])
            ->alignment('left')
            ->extraAttributes([
                'class' => static::isNovaPostOrderForm() ? '' : 'callcenter-order-add-actions--mobile-only',
            ])
            ->visible(fn (?Order $record): bool => $record !== null);
    }

    protected static function hasDiscoverySets(?Order $order): bool
    {
        if (! $order?->exists) {
            return false;
        }

        $order->loadMissing('items');

        return $order->items->contains(fn (OrderItem $item): bool => static::isDiscoverySetOrderItem($item));
    }

    protected static function renderOrderCompositionPreview(?Order $order): HtmlString
    {
        if (! $order?->exists) {
            return new HtmlString('');
        }

        $rows = static::orderCompositionRows($order);

        if ($rows->isEmpty()) {
            return new HtmlString('');
        }

        $classes = 'callcenter-order-hierarchy';
        if (! static::isNovaPostOrderForm()) {
            $classes .= ' callcenter-order-hierarchy--mobile-only';
        } elseif (config('project.name') === 'duxi' && static::getOrderItemsView() === 'photo') {
            $classes .= ' callcenter-order-hierarchy--photo';
        }

        $html = '<div class="' . $classes . '" x-data="{ deleteTarget: null, requestDelete(type, id) { this.deleteTarget = { type, id }; }, cancelDelete() { this.deleteTarget = null; }, confirmDelete() { const target = this.deleteTarget; this.deleteTarget = null; if (target?.type === \'regular\') { $wire.removeRegularOrderItem(target.id); } else if (target?.type === \'discovery\') { $wire.removeDiscoverySet(target.id); } } }" @callcenter-delete-request.window="requestDelete($event.detail.type, $event.detail.id)">';
        $html .= '<div class="callcenter-order-hierarchy-head">';
        $html .= '<div>Товар</div>';
        $html .= '<div>Розмір</div>';
        $html .= '<div>К-сть</div>';
        $html .= '<div>Ціна</div>';
        $html .= '<div>Сума</div>';
        $html .= '<div>Знижка</div>';
        $html .= '<div></div>';
        $html .= '</div>';

        foreach ($rows as $row) {
            $html .= $row['type'] === 'discovery_set'
                ? static::renderDiscoverySetCompositionRow($row)
                : static::renderRegularCompositionRow($row);
        }

        $html .= '<div class="callcenter-mobile-delete-modal" x-show="deleteTarget" x-cloak @click.self="cancelDelete()">';
        $html .= '<div class="callcenter-mobile-delete-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="callcenter-mobile-delete-title">';
        $html .= '<button type="button" class="callcenter-mobile-delete-modal-close" aria-label="' . e(__('order.actions.cancel')) . '" @click="cancelDelete()">×</button>';
        $html .= '<div class="callcenter-mobile-delete-modal-icon" aria-hidden="true">!</div>';
        $html .= '<h2 id="callcenter-mobile-delete-title">' . e(__('order.modals.delete_item_heading')) . '</h2>';
        $html .= '<p>' . e(__('order.modals.delete_item_description')) . '</p>';
        $html .= '<div class="callcenter-mobile-delete-modal-actions">';
        $html .= '<button type="button" class="callcenter-mobile-delete-modal-cancel" @click="cancelDelete()">' . e(__('order.actions.cancel')) . '</button>';
        $html .= '<button type="button" class="callcenter-mobile-delete-modal-confirm" @click="confirmDelete()">' . e(__('order.actions.delete')) . '</button>';
        $html .= '</div></div></div>';
        $html .= '</div>';

        return new HtmlString($html);
    }

    protected static function orderCompositionRows(Order $order): \Illuminate\Support\Collection
    {
        $order->loadMissing(['items.product.parent']);

        $items = $order->items->sortBy('id')->values();
        $sets = $items
            ->filter(fn (OrderItem $item): bool => static::isDiscoverySetOrderItem($item))
            ->groupBy(fn (OrderItem $item): string => (string) data_get($item->meta, 'discovery_set_id'))
            ->map(function ($setItems, string $setId): array {
                $setItems = $setItems->sortBy('id')->values();
                $box = $setItems->pluck('meta.discovery_box')->filter()->first();
                $originalTotal = ($box['price'] ?? 0) * $setItems->first()->qty + (float) $setItems->sum(fn (OrderItem $item): float => (float) data_get($item->meta, 'discovery_original_price', $item->unit_price) * (float) $item->qty);
                $discountedTotal = (float) $setItems->sum(fn (OrderItem $item): float => (float) $item->unit_price * (float) $item->qty);

                return [
                    'type' => 'discovery_set',
                    'id' => $setId,
                    'items' => $setItems,
                    'qty' => (int) max(1, $setItems->min('qty') ?? 1),
                    'original_total' => $originalTotal,
                    'discounted_total' => $discountedTotal,
                    'discount' => max(0, $originalTotal - $discountedTotal),
                ];
            });

        $seenSetIds = [];

        return $items
            ->map(function (OrderItem $item) use ($sets, &$seenSetIds): ?array {
                $setId = trim((string) data_get($item->meta, 'discovery_set_id', ''));

                if ($setId !== '' && $sets->has($setId)) {
                    if (isset($seenSetIds[$setId])) {
                        return null;
                    }

                    $seenSetIds[$setId] = true;

                    return $sets->get($setId);
                }

                return [
                    'type' => 'regular',
                    'item' => $item,
                    ...static::orderItemDisplayData($item),
                ];
            })
            ->filter()
            ->values();
    }

    protected static function isDiscoverySetOrderItem(OrderItem $item): bool
    {
        return (bool) data_get($item->meta, 'discovery_53')
            && filled(data_get($item->meta, 'discovery_set_id'));
    }

    protected static function isDiscoverySetFormState(Get $get): bool
    {
        return (bool) data_get($get('meta'), 'discovery_53')
            && filled(data_get($get('meta'), 'discovery_set_id'));
    }

    protected static function orderItemDisplayData(OrderItem $item): array
    {
        $meta = is_array($item->meta) ? $item->meta : [];
        $product = $item->product;
        $labelParts = collect(preg_split('/\s*·\s*/u', (string) data_get($meta, 'cart_label', '')))
            ->filter()
            ->values();

        $brand = trim((string) data_get($meta, 'brand', $labelParts->count() >= 3 ? $labelParts->get(0) : ''));
        $rawName = data_get($meta, 'name', $labelParts->count() >= 3 ? $labelParts->get(1) : '');
        $name = trim((string) (is_string($rawName) ? (static::safeTranslate($rawName, config('app.locale', 'uk')) ?? '') : ''));
        $volume = trim((string) data_get($meta, 'volume', $labelParts->count() >= 3 ? $labelParts->get(2) : ''));

        if ($name === '') {
            $name = $product ? static::productLabel($product, config('app.locale', 'uk')) : 'Товар #' . $item->product_id;
        }

        if ($volume === '') {
            $volume = static::getOrderItemUnitLabel(
                (int) $item->product_id,
                (int) $item->qty,
                is_array($item->product_snapshot) ? $item->product_snapshot : [],
                (int) $item->id
            ) ?? '';
        }

        return [
            'brand' => $brand,
            'name' => $name,
            'volume' => $volume,
            'notes' => trim((string) data_get($meta, 'notes', '')),
            'image' => $product ? static::resolveProductImageUrl($product) : asset('images/no-image.svg'),
            'unit_price' => (float) $item->unit_price,
            'qty' => (int) $item->qty,
            'line_total' => (float) $item->unit_price * (float) $item->qty,
        ];
    }

    protected static function renderDiscoverySetCompositionRow(array $set): string
    {
        $items = $set['items'];
        $setSize = (int) $items->count();
        $meta = $items->first()->meta;
        $volume = (int) ($meta['volume'] ?? 3).' мл';
        $percent = (float) ($meta['discovery_discount'] ?? 15);
        $box = $items->pluck('meta.discovery_box')->filter()->first();
        $qty = (int) $set['qty'];
        $setId = (string) $set['id'];
        $setArg = static::wireArgument($setId);
        $slots = $items
            ->map(fn (OrderItem $item): array => static::discoverySlotPayload($item))
            ->values()
            ->all();
        $slotsJson = e(json_encode($slots, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $originalTotal = (float) $set['original_total'];
        $discountedTotal = (float) $set['discounted_total'];
        $perSetOriginal = $qty > 0 ? $originalTotal / $qty : $originalTotal;
        $perSetDiscounted = $qty > 0 ? $discountedTotal / $qty : $discountedTotal;
        $html = '<div class="callcenter-order-hierarchy-group is-discovery" x-data=\'' .
            '{ setId: ' . $setArg . ', open: window.matchMedia("(max-width: 768px)").matches ? false : true, editing: false, activeSlot: null, slots: ' . $slotsJson .
            ', originalSlots: ' . $slotsJson . ', beginEdit() { this.editing = true; this.open = true; }, cancelEdit() { this.slots = JSON.parse(JSON.stringify(this.originalSlots)); this.editing = false; }, openReplace(index) { this.activeSlot = Number(index); $wire.mountAction("menuCatalog", { mode: "set-replace", setId: this.setId, slotIndex: this.activeSlot, orderItemId: this.slots[this.activeSlot]?.itemId || 0, requiredVolume: "' . $volume . '" }); }, applyReplacement(detail) { if (String(detail?.setId || "") !== String(this.setId)) return; const index = Number(detail?.slotIndex ?? -1); if (!this.slots[index]) return; if (Number(detail?.orderItemId || 0) !== Number(this.slots[index]?.itemId || 0)) return; const product = detail.product || {}; this.slots[index] = { ...this.slots[index], productId: Number(product.id || 0), name: product.name || product.title || "", brand: product.brand || "", article: product.article || "", priceLabel: product.priceLabel || "", image: product.image || "" }; this.editing = true; this.open = true; }, async saveComposition() { await $wire.saveDiscoverySetComposition(' . $setArg . ', this.slots); this.originalSlots = JSON.parse(JSON.stringify(this.slots)); this.editing = false; } }\' @discovery-menu-catalog-product-selected.window="applyReplacement($event.detail)">';

        $html .= '<div class="callcenter-order-hierarchy-row is-parent">';
        $html .= '<div class="callcenter-order-title">';
        $html .= '<strong>DISCOVERY ' . $setSize . '×' . $volume . '</strong>';
        $html .= '<span>Сет із ' . e((string) $setSize) . ' ароматів</span>';
        $html .= '<span class="callcenter-discovery-discount">' . $percent . '% · ' . e(static::formatOrderCompositionAmount((float) $set['discount'])) . '</span>';
        $html .= '</div>';
        $html .= '<div>' . $volume . '</div>';
        $html .= '<div class="callcenter-order-qty">';
        $html .= '<button type="button" wire:click="changeDiscoverySetQuantity(' . $setArg . ', -1)">-</button>';
        $html .= '<input type="number" min="1" value="' . e((string) $qty) . '" wire:change="setDiscoverySetQuantity(' . $setArg . ', $event.target.value)">';
        $html .= '<button type="button" wire:click="changeDiscoverySetQuantity(' . $setArg . ', 1)">+</button>';
        $html .= '</div>';
        $html .= '<div class="callcenter-order-price">';
        $html .= '<span class="is-old">' . e(static::formatOrderCompositionAmount($perSetOriginal)) . '</span>';
        $html .= '<strong>' . e(static::formatOrderCompositionAmount($perSetDiscounted)) . '/сет</strong>';
        $html .= '</div>';
        $html .= '<div class="callcenter-order-total">' . e(static::formatOrderCompositionAmount($discountedTotal)) . '</div>';
        $html .= '<div class="callcenter-order-discount is-set-discount">' . $percent . '%</div>';
        $html .= '<div class="callcenter-order-actions">';
        $html .= '<button type="button" title="Видалити сет" wire:confirm="Підтвердити видалення?" wire:click="removeDiscoverySet(' . $setArg . ')">×</button>';
        $html .= '</div>';
        $html .= '</div>';

        $html .= '<div class="callcenter-mobile-order-card is-discovery">';
        $html .= '<div class="callcenter-mobile-order-card-top">';
        $html .= '<div class="callcenter-mobile-order-card-info">';
        $html .= '<strong>DISCOVERY ' . $setSize . '×' . $volume . '</strong>';
        $html .= '<span>' . $volume . ' · ' . $setSize . ' ароматів · ' . $percent . '%</span>';
        $html .= '</div>';
        $html .= '<button type="button" class="callcenter-mobile-order-delete" title="Видалити сет" @click.prevent.stop="$dispatch(\'callcenter-delete-request\', { type: \'discovery\', id: ' . $setArg . ' })">×</button>';
        $html .= '</div>';
        $html .= '<div class="callcenter-mobile-order-card-bottom is-discovery">';
        $html .= '<span class="callcenter-mobile-order-price">';
        if ($perSetOriginal > $perSetDiscounted) {
            $html .= '<s>' . e(static::formatOrderCompositionAmount($perSetOriginal)) . '</s> ';
        }
        $html .= e(static::formatOrderCompositionAmount($perSetDiscounted)) . '/сет</span>';
        $html .= '<div class="callcenter-mobile-order-qty">';
        $html .= '<button type="button" wire:click="changeDiscoverySetQuantity(' . $setArg . ', -1)">-</button>';
        $html .= '<input type="number" min="1" value="' . e((string) $qty) . '" wire:change="setDiscoverySetQuantity(' . $setArg . ', $event.target.value)">';
        $html .= '<button type="button" wire:click="changeDiscoverySetQuantity(' . $setArg . ', 1)">+</button>';
        $html .= '</div>';
        $html .= '<span class="callcenter-mobile-order-total">' . e(static::formatOrderCompositionAmount($discountedTotal)) . '</span>';
        $html .= '</div>';
        $html .= '</div>';

        $html .= '<div class="callcenter-discovery-details">';
        if ($box) {
            $html .= '<div>Пакування · '.e($box['label']).' · '.e(static::formatOrderCompositionAmount($box['paid'])).' × '.$qty.'</div>';
        }
        if (\App\Services\Discovery::enabled()) {
            $html .= '<label x-show="editing" x-cloak>Змінити пакування <select wire:change="changeDiscoveryBox('.$setArg.', $event.target.value)">';
            $html .= '<option value="" disabled selected>Обрати коробку</option>';
            if (! \App\Services\Discovery::settings()['required']) {
                $html .= '<option value="none">Без коробки</option>';
            }
            foreach (\App\Services\Discovery::boxes() as $key => $option) {
                $cost = \App\Services\Discovery::price($option['price'], ! empty($meta['discount_box']) ? $percent : 0);
                $html .= '<option value="'.e($key).'">'.e($option['label'].' · '.$cost.' ₴').'</option>';
            }
            $html .= '</select></label>';
        }
        $html .= '<div class="callcenter-discovery-summary">';
        $html .= '<span class="callcenter-discovery-toggle-icon" :class="open ? \'is-open\' : \'\'" @click.prevent="open = ! open" aria-hidden="true"></span>';
        $html .= '<button type="button" @click.prevent="open = ! open">Склад сету</button>';
        $html .= '<button type="button" @click.prevent="editing ? cancelEdit() : beginEdit()" x-text="editing ? \'Відмінити\' : \'Змінити\'">Змінити</button>';
        $html .= '</div>';
        $html .= '<div class="callcenter-discovery-children" x-show="open && ! editing">';

        foreach ($items as $index => $item) {
            $data = static::orderItemDisplayData($item);

            $html .= '<div class="callcenter-discovery-child">';
            $html .= '<div class="callcenter-discovery-child-index">' . e((string) ($index + 1)) . '</div>';
            $html .= '<div class="callcenter-discovery-child-name">';
            $html .= '<div class="callcenter-order-product-line">' . static::renderOrderHoverImage($data['image']) . '<strong>' . e($data['name']) . '</strong></div>';
            $html .= '<span>' . e($data['brand']) . '</span>';
            $html .= '</div>';
            $html .= '<div class="callcenter-discovery-child-volume">' . $volume . '</div>';
            $html .= '<div class="callcenter-discovery-child-need">' . e((string) $qty) . ' шт.</div>';
            $html .= '</div>';
        }

        $html .= '</div>';
        $html .= '<div class="callcenter-discovery-edit" x-show="open && editing" x-cloak>';

        foreach ($items as $index => $item) {
            $html .= '<div class="callcenter-discovery-edit-row">';
            $html .= '<div class="callcenter-discovery-child-index">' . e((string) ($index + 1)) . '</div>';
            $html .= '<div class="callcenter-discovery-edit-current">';
            $html .= '<div class="callcenter-order-product-line"><span class="callcenter-order-hover-image" x-show="slots[' . e((string) $index) . '].image"><img :src="slots[' . e((string) $index) . '].image" alt=""></span><strong x-text="slots[' . e((string) $index) . '].name"></strong></div>';
            $html .= '<span><span x-text="slots[' . e((string) $index) . '].brand"></span> · ' . $volume . ' · <span x-text="slots[' . e((string) $index) . '].priceLabel"></span> · арт. <span x-text="slots[' . e((string) $index) . '].article"></span></span>';
            $html .= '</div>';
            $html .= '<button type="button" class="callcenter-discovery-replace-btn" @click.prevent="openReplace(' . e((string) $index) . ')">Замінити</button>';
            $html .= '</div>';
        }


        $html .= '<div class="callcenter-discovery-edit-actions">';
        $html .= '<button type="button" @click.prevent="cancelEdit()">Скасувати</button>';
        $html .= '<button type="button" class="is-primary" @click.prevent="saveComposition()">Зберегти склад</button>';
        $html .= '</div>';
        $html .= '</div>';
        $html .= '</div>';
        $html .= '</div>';

        return $html;
    }

    protected static function renderRegularCompositionRow(array $row): string
    {
        $item = $row['item'];
        $itemId = (int) $item->id;
        $discount = static::resolveCurrentItemDiscountValue($itemId) ?? '0';
        $article = trim((string) ($item->product?->sku ?: $item->product?->code2 ?: $item->product_id));
        $displayName = trim((string) $row['name']);

        if ($article !== '') {
            if (config('project.name') === 'duxi') {
                $displayName = preg_replace('/\s*\[\s*' . preg_quote($article, '/') . '\s*\](?=\s|$)/u', '', $displayName);
            }
            $displayName = trim((string) preg_replace('/(?:\s*' . preg_quote($article, '/') . ')+/u', '', $displayName));
            $displayName .= ' ' . $article;
        }
        if (config('project.name') === 'duxi') {
            $displayName = trim((string) preg_replace('/\s*\[\s*\]/u', '', $displayName));
        }
        $discountAmount = (float) $discount;
        $discountPercent = (float) $row['line_total'] > 0
            ? (int) round(($discountAmount / (float) $row['line_total']) * 100)
            : 0;
        $discountLabel = $discountAmount > 0
            ? $discountPercent . '% · ' . static::formatOrderCompositionAmount($discountAmount)
            : '0';

        $html = '<div class="callcenter-order-hierarchy-row is-regular">';
        $html .= '<div class="callcenter-order-title">';
        $html .= '<div class="callcenter-order-product-line">' . static::renderOrderHoverImage($row['image']) . '<strong>' . e($displayName) . '</strong></div>';
        $html .= '<span>' . e($row['brand']) . '</span>';

        if ($row['notes'] !== '') {
            $html .= '<span>' . e($row['notes']) . '</span>';
        }

        $html .= '</div>';
        $html .= '<div>' . e($row['volume']) . '</div>';
        $html .= '<div class="callcenter-order-qty">';
        $html .= '<input type="number" min="1" value="' . e((string) $row['qty']) . '" wire:change="setRegularOrderItemQuantity(' . $itemId . ', $event.target.value)">';
        $html .= '</div>';
        $html .= '<div class="callcenter-order-price" x-data="{ editing: false }">';
        $html .= '<span x-show="!editing" @dblclick="editing = true; $nextTick(() => $refs.price.focus())">' . e(static::formatOrderCompositionAmount((float) $row['unit_price'])) . '</span>';
        $html .= '<input x-show="editing" x-cloak x-ref="price" type="number" min="0" step="0.01" value="' . e((string) $row['unit_price']) . '" @keydown.enter.prevent="$event.target.blur()" @blur="editing = false; $wire.setRegularOrderItemPrice(' . $itemId . ', $event.target.value)">';
        $html .= '</div>';
        $html .= '<div class="callcenter-order-total" x-data="{ editing: false }">';
        $html .= '<span x-show="!editing" @dblclick="editing = true; $nextTick(() => $refs.total.focus())">' . e(static::formatOrderCompositionAmount((float) $row['line_total'])) . '</span>';
        $html .= '<input x-show="editing" x-cloak x-ref="total" type="number" min="0" step="0.01" value="' . e((string) $row['line_total']) . '" @keydown.enter.prevent="$event.target.blur()" @blur="editing = false; $wire.setRegularOrderItemTotal(' . $itemId . ', $event.target.value)">';
        $html .= '</div>';
        $html .= '<div class="callcenter-order-discount' . ((float) $discount > 0 ? '' : ' is-empty') . '" x-data="{ editing: false }">';
        $html .= '<span x-show="!editing" @dblclick="editing = true; $nextTick(() => $refs.discount.focus())">' . e($discountLabel) . '</span>';
        $html .= '<input x-show="editing" x-cloak x-ref="discount" type="number" min="0" step="0.01" value="' . e((string) $discount) . '" @keydown.enter.prevent="$event.target.blur()" @blur="editing = false; $wire.setRegularOrderItemDiscount(' . $itemId . ', $event.target.value)">';
        $html .= '</div>';
        $html .= '<div class="callcenter-order-actions">';
        $html .= '<button type="button" title="Видалити товар" wire:confirm="Підтвердити видалення?" wire:click="removeRegularOrderItem(' . $itemId . ')">×</button>';
        $html .= '</div>';
        $html .= '</div>';

        return $html . static::renderMobileRegularCompositionCard($row, $displayName, $discount, $article);
    }

    protected static function renderMobileRegularCompositionCard(array $row, string $displayName, string $discount, string $article): string
    {
        $item = $row['item'];
        $itemId = (int) $item->id;
        $discountAmount = (float) $discount;
        $discountPercent = (float) $row['line_total'] > 0
            ? (int) round(($discountAmount / (float) $row['line_total']) * 100)
            : 0;
        $discountLabel = $discountAmount > 0
            ? 'Знижка ' . $discountPercent . '% · ' . static::formatOrderCompositionAmount($discountAmount)
            : '';

        $html = '<div class="callcenter-mobile-order-card is-regular">';
        $html .= '<div class="callcenter-mobile-order-card-top">';
        $html .= '<div class="callcenter-mobile-order-card-image">' . static::renderOrderHoverImage($row['image']) . '</div>';
        $html .= '<div class="callcenter-mobile-order-card-info">';
        $html .= '<strong>' . e($displayName) . '</strong>';
        $mobileMeta = collect([
            trim((string) $row['brand']),
            trim((string) $row['volume']),
        ])->filter()->implode(' · ');
        $html .= '<span>' . e($mobileMeta);
        if ($article !== '') {
            $html .= ($mobileMeta !== '' ? ' · ' : '')
                . '<span class="callcenter-product-card-article">Артикул: ' . e($article) . '</span>';
        }
        $html .= '</span>';
        $html .= '</div>';
        $html .= '<button type="button" class="callcenter-mobile-order-delete" title="Видалити товар" @click.prevent.stop="$dispatch(\'callcenter-delete-request\', { type: \'regular\', id: ' . $itemId . ' })">×</button>';
        $html .= '</div>';
        $html .= '<div class="callcenter-mobile-order-card-bottom">';
        $html .= '<span class="callcenter-mobile-order-price" x-data="{ editing: false }">';
        $html .= '<span x-show="!editing" class="callcenter-mobile-order-editable" @click.stop="editing = true; $nextTick(() => $refs.price.focus())">' . e(static::formatOrderCompositionAmount((float) $row['unit_price'])) . '</span>';
        $html .= '<input x-show="editing" x-cloak x-ref="price" type="number" min="0" step="0.01" value="' . e((string) $row['unit_price']) . '" @keydown.enter.prevent="$event.target.blur()" @blur="editing = false; $wire.setRegularOrderItemPrice(' . $itemId . ', $event.target.value)">';
        $html .= '</span>';
        $html .= '<div class="callcenter-mobile-order-qty">';
        $html .= '<button type="button" wire:click="changeRegularOrderItemQuantity(' . $itemId . ', -1)">−</button>';
        $html .= '<input type="number" min="1" value="' . e((string) $row['qty']) . '" wire:change="setRegularOrderItemQuantity(' . $itemId . ', $event.target.value)">';
        $html .= '<button type="button" wire:click="changeRegularOrderItemQuantity(' . $itemId . ', 1)">+</button>';
        $html .= '</div>';
        $html .= '<span class="callcenter-mobile-order-total">' . e(static::formatOrderCompositionAmount((float) $row['line_total'])) . '</span>';
        $html .= '</div>';
        $html .= '<div class="callcenter-mobile-order-discount" x-data="{ editing: false }">';
        $html .= '<span x-show="!editing" class="callcenter-mobile-order-editable" @click.stop="editing = true; $nextTick(() => $refs.discount.focus())">' . e($discountLabel !== '' ? $discountLabel : 'Знижка') . '</span>';
        $html .= '<input x-show="editing" x-cloak x-ref="discount" type="number" min="0" step="0.01" value="' . e((string) $discount) . '" @keydown.enter.prevent="$event.target.blur()" @blur="editing = false; $wire.setRegularOrderItemDiscount(' . $itemId . ', $event.target.value)">';
        $html .= '</div>';
        $html .= '</div>';

        return $html;
    }

    protected static function renderOrderHoverImage(?string $image): string
    {
        $image = trim((string) $image);

        if ($image === '') {
            return '';
        }

        return '<span class="callcenter-order-hover-image"><img src="' . e($image) . '" alt=""></span>';
    }

    protected static function discoverySlotPayload(OrderItem $item): array
    {
        $data = static::orderItemDisplayData($item);
        $product = $item->product;
        $article = trim((string) ($product?->sku ?: $product?->code2 ?: $product?->parent?->sku ?: $product?->parent?->code2 ?: $item->product_id));
        $originalPrice = (float) data_get($item->meta, 'discovery_original_price', $data['unit_price']);

        return [
            'itemId' => (int) $item->id,
            'productId' => (int) $item->product_id,
            'name' => $data['name'],
            'brand' => $data['brand'],
            'article' => $article,
            'priceLabel' => static::formatOrderCompositionAmount($originalPrice),
            'image' => $data['image'],
        ];
    }

    public static function searchDiscoverySlotProductCards(string $search = ''): array
    {
        $locale = config('app.locale', 'uk');
        $tokens = collect(preg_split('/\s+/u', trim($search)))
            ->filter()
            ->take(5)
            ->values();

        $query = Product::query()
            ->active()
            ->mainProduct()
            ->where('price', '>', 0)
            ->select(['id', 'title', 'short_name', 'parent_id', 'sku', 'code2', 'price', 'sort', 'main_image', 'main_image_small']);

        foreach ($tokens as $token) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_strtolower((string) $token)) . '%';

            $query->where(function ($searchQuery) use ($like, $locale): void {
                foreach (array_values(array_unique([$locale, 'uk', 'ru', 'en'])) as $jsonLocale) {
                    $searchQuery
                        ->orWhereRaw("JSON_VALID(title) AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(title, ?))) LIKE ?", ["$.{$jsonLocale}", $like])
                        ->orWhereRaw("JSON_VALID(short_name) AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(short_name, ?))) LIKE ?", ["$.{$jsonLocale}", $like]);
                }

                $searchQuery
                    ->orWhereRaw('NOT JSON_VALID(title) AND LOWER(title) LIKE ?', [$like])
                    ->orWhereRaw('NOT JSON_VALID(short_name) AND LOWER(short_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(sku) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(code2) LIKE ?', [$like])
                    ->orWhereExists(function ($metaQuery) use ($like): void {
                        $metaQuery
                            ->selectRaw('1')
                            ->from('bs_shop_order_items as discovery_meta_items')
                            ->whereColumn('discovery_meta_items.product_id', 'bs_products.id')
                            ->whereRaw('JSON_VALID(discovery_meta_items.meta)')
                            ->where(function ($metaFields) use ($like): void {
                                $metaFields
                                    ->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(discovery_meta_items.meta, '$.brand'))) LIKE ?", [$like])
                                    ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(discovery_meta_items.meta, '$.name'))) LIKE ?", [$like])
                                    ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(discovery_meta_items.meta, '$.cart_label'))) LIKE ?", [$like]);
                            });
                    });
            });
        }

        return $query
            ->orderBy('sort')
            ->orderBy('id')
            ->limit(20)
            ->get()
            ->map(fn (Product $product): array => static::discoveryProductCardPayload($product, $locale))
            ->values()
            ->all();
    }

    public static function discoveryProductCardPayload(Product $product, string $locale): array
    {
        $name = static::productLabel($product, $locale);
        $article = trim((string) ($product->sku ?: $product->code2 ?: $product->id));
        $originalPrice = (float) $product->price * 3;

        return [
            'id' => (int) $product->id,
            'name' => $name,
            'brand' => static::discoveryProductBrand($product) ?: '',
            'article' => $article,
            'volume' => '3 мл',
            'price' => $originalPrice,
            'priceLabel' => static::formatOrderCompositionAmount($originalPrice),
            'image' => static::resolveProductImageUrl($product),
        ];
    }

    public static function discoveryProductBrand(Product $product): string
    {
        $meta = OrderItem::query()
            ->where('product_id', (int) $product->id)
            ->whereRaw("JSON_VALID(meta) AND JSON_UNQUOTE(JSON_EXTRACT(meta, '$.brand')) IS NOT NULL")
            ->latest('id')
            ->value('meta');

        $meta = is_array($meta) ? $meta : json_decode((string) $meta, true);

        return trim((string) data_get(is_array($meta) ? $meta : [], 'brand', ''));
    }

    protected static function searchOrderProductOptions(string $search, string $locale): array
    {
        $search = trim($search);

        $query = Product::query()
            ->select(['id', 'title', 'short_name', 'parent_id', 'sort', 'sku', 'code2'])
            ->where('in_stock', 1);

        if ($search !== '') {
            $like = "%{$search}%";

            $query->where(function ($searchQuery) use ($like, $locale) {
                $searchQuery
                    ->where(function ($w) use ($like, $locale) {
                        $w->whereRaw("JSON_VALID(title) AND JSON_UNQUOTE(JSON_EXTRACT(title, ?)) LIKE ?", ["$.{$locale}", $like])
                            ->orWhereRaw("NOT JSON_VALID(title) AND title LIKE ?", [$like]);
                    })
                    ->orWhere(function ($w) use ($like, $locale) {
                        $w->whereRaw("JSON_VALID(short_name) AND JSON_UNQUOTE(JSON_EXTRACT(short_name, ?)) LIKE ?", ["$.{$locale}", $like])
                            ->orWhereRaw("NOT JSON_VALID(short_name) AND short_name LIKE ?", [$like]);
                    })
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('code2', 'like', $like);
            });
        }

        return $query
            ->orderByRaw('COALESCE(parent_id, id) ASC')
            ->orderByRaw('CASE WHEN parent_id IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('sort')
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Product $product) => [
                $product->id => static::productLabel($product, $locale),
            ])
            ->toArray();
    }

    protected static function getOrderProductOptionLabel($value, string $locale): ?string
    {
        if (! $value) {
            return null;
        }

        $product = Product::query()
            ->select(['id', 'title', 'short_name', 'parent_id', 'sku', 'code2'])
            ->find($value);

        return $product ? static::productLabel($product, $locale) : null;
    }

    public static function discoveryProductOptionData(int $productId, string $setId, array $snapshot = []): ?array
    {
        if (isset($snapshot['discovery_slot']) && app()->bound('discovery.catalog')) {
            $card = app('discovery.catalog')->discoveryCards([$productId], (int) $snapshot['volume'])->first();
            if (! $card) {
                return null;
            }
            $price = round($card['price'], 2);
            return [
                'product_id' => $card['cart_product_id'],
                'unit_price' => \App\Services\Discovery::price($price, $snapshot['discovery_discount'])
                    + data_get($snapshot, 'discovery_box.paid', 0),
                'meta' => array_replace($snapshot, [
                    'name' => $card['name'], 'brand' => $card['brand'], 'notes' => $card['notes'],
                    'cart_label' => $card['cart_label'], 'discovery_original_price' => $price,
                    'discovery_root' => $card['id'],
                ]),
            ];
        }

        $product = Product::query()
            ->select(['id', 'title', 'short_name', 'parent_id', 'sku', 'code2', 'price'])
            ->with('parent:id,title,short_name,sku,code2')
            ->find($productId);

        if (! $product || (float) $product->price <= 0) {
            return null;
        }

        $locale = config('app.locale', 'uk');
        $name = static::productLabel($product, $locale);
        $originalPrice = (float) $product->price * 3;
        $discountedPrice = round($originalPrice * 0.85, 2);

        return [
            'product_id' => (int) $product->id,
            'unit_price' => $discountedPrice,
            'meta' => [
                'name' => $name,
                'brand' => static::discoveryProductBrand($product) ?: '',
                'notes' => null,
                'volume' => '3 мл',
                'cart_label' => $name . ' · 3 мл · ' . static::formatOrderCompositionMoney($originalPrice),
                'discovery_53' => true,
                'discovery_set_id' => $setId,
                'discovery_original_price' => $originalPrice,
            ],
        ];
    }

    protected static function wireArgument(string $value): string
    {
        return e(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function refreshOrderAfterItemsChange($livewire): void
    {
        if (! isset($livewire->record) || ! $livewire->record?->exists) {
            return;
        }

        $record = $livewire->record->fresh(['items.product.parent', 'adjustments']);

        if (! $record) {
            return;
        }

        app(\App\Services\OrderPricing::class)->recalc($record);
        $record->recalculateTotalPrice();

        $livewire->record = $record->fresh(['items.product.parent', 'adjustments']);

        if (isset($livewire->data) && is_array($livewire->data)) {
            $livewire->data['delivery_price_auto'] = 'items_hierarchy_' . microtime(true);
        }
    }

    protected static function formatOrderCompositionMoney(float $amount): string
    {
        return number_format($amount, 2, ',', ' ') . ' грн';
    }

    protected static function formatOrderCompositionAmount(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }

    public static function resolveCurrentItemDiscountValue(int $orderItemId): ?string
    {
        $item = OrderItem::query()
            ->with(['order.adjustments'])
            ->whereKey($orderItemId)
            ->first();

        if (! $item) {
            return null;
        }

        $manualOverride = $item->order?->adjustments
            ?->first(fn ($adj) => (string) $adj->type === 'manual_item_override' && (int) $adj->shop_order_item_id === $item->id);

        if ($manualOverride) {
            $manualAmount = abs((float) ($manualOverride->meta['amount'] ?? $manualOverride->amount ?? 0));

            return $manualAmount > 0.004
                ? number_format($manualAmount, 2, '.', '')
                : null;
        }

        $discount = (float) ($item->discount_total ?? 0);

        if (abs($discount) < 0.005) {
            $orderId = (int) ($item->shop_order_id ?? 0);

            if ($orderId > 0) {
                $timeDiscountId = static::resolveSelectedTimeDiscountIdFromDatabase($orderId);
                if ($timeDiscountId) {
                    $map = static::buildTimeDiscountRecipientsMap($orderId, $timeDiscountId);
                    $amount = (float) data_get($map, $item->id . '.amount', 0);

                    if ($amount > 0.004) {
                        return number_format($amount, 2, '.', '');
                    }
                }

                $fixedDiscountId = static::resolveSelectedFixedDiscountIdFromDatabase($orderId);
                if ($fixedDiscountId) {
                    $map = static::buildFixedDiscountRecipientsMap($orderId, $fixedDiscountId);
                    $amount = (float) data_get($map, $item->id, 0);

                    if ($amount > 0.004) {
                        return number_format($amount, 2, '.', '');
                    }
                }
            }

            return null;
        }

        return number_format(abs($discount), 2, '.', '');
    }

    /**
     * @return array{percent:float,amount:float}|null
     */
    protected static function resolveVirtualItemDiscountMeta(Get $get): ?array
    {
        $productId = (int) ($get('product_id') ?? 0);
        $qty = max(0, (float) ($get('qty') ?? 0));
        $unitPrice = max(0, (float) str_replace(',', '.', (string) ($get('unit_price') ?? 0)));

        if ($productId <= 0 || $qty <= 0 || $unitPrice <= 0) {
            return null;
        }

        $oldPrice = static::resolveProductOldPrice($productId);

        if ($oldPrice <= $unitPrice) {
            return null;
        }

        $delta = $oldPrice - $unitPrice;
        $percent = round(($delta / $oldPrice) * 100, 2);
        $amount = round($delta * $qty, 2);

        if ($percent <= 0 || $amount <= 0) {
            return null;
        }

        return [
            'percent' => $percent,
            'amount' => $amount,
        ];
    }

    protected static function resolveProductOldPrice(int $productId): float
    {
        static $cache = [];

        if (array_key_exists($productId, $cache)) {
            return $cache[$productId];
        }

        $oldPrice = (float) (Product::query()->whereKey($productId)->value('old_price') ?? 0);

        return $cache[$productId] = max(0, $oldPrice);
    }

    protected static function resolveSelectedTimeDiscountIdFromDatabase(int $orderId): ?int
    {
        $meta = DB::table('bs_shop_order_adjustments')
            ->where('shop_order_id', $orderId)
            ->whereNull('shop_order_item_id')
            ->where('type', 'time')
            ->orderByDesc('id')
            ->value('meta');

        $metaArr = is_string($meta) ? json_decode($meta, true) : (is_array($meta) ? $meta : []);
        $id = (int) (data_get($metaArr, 'id') ?? data_get($metaArr, 'time_discount_id') ?? 0);

        return $id > 0 ? $id : null;
    }

    protected static function resolveSelectedFixedDiscountIdFromDatabase(int $orderId): ?int
    {
        $meta = DB::table('bs_shop_order_adjustments')
            ->where('shop_order_id', $orderId)
            ->whereNull('shop_order_item_id')
            ->where('type', 'fixed')
            ->orderByDesc('id')
            ->value('meta');

        $metaArr = is_string($meta) ? json_decode($meta, true) : (is_array($meta) ? $meta : []);
        $id = (int) (data_get($metaArr, 'id') ?? data_get($metaArr, 'fixed_discount_id') ?? 0);

        return $id > 0 ? $id : null;
    }

    protected static function buildFixedDiscountRecipientsMap(int $orderId, int $discountId): array
    {
        static $cache = [];
        $cacheKey = $orderId . ':' . $discountId;

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $discount = \App\Models\Shop\FixedDiscount::query()->find($discountId);
        if (! $discount) {
            return $cache[$cacheKey] = [];
        }

        $items = OrderItem::query()
            ->where('shop_order_id', $orderId)
            ->with(['product.parent'])
            ->orderBy('id')
            ->get()
            ->filter(function (OrderItem $item) {
                return ! $item->isPromoGift() && $item->product && ! $item->product->excludedFromPromotions()
                    && (float) $item->unit_price > 0 && (int) $item->qty > 0;
            })
            ->values();

        if ($items->isEmpty()) {
            return $cache[$cacheKey] = [];
        }

        $map = [];
        $sum = (float) $items->sum(fn (OrderItem $item) => (float) $item->unit_price * (int) $item->qty);
        if ($sum <= 0) {
            return $cache[$cacheKey] = [];
        }

        $percent = (float) ($discount->percent ?? 0);
        if ($percent > 0) {
            foreach ($items as $item) {
                $amount = round(((float) $item->unit_price * (int) $item->qty) * ($percent / 100), 2);
                if ($amount > 0) {
                    $map[$item->id] = $amount;
                }
            }

            return $cache[$cacheKey] = $map;
        }

        $fixedAmount = min((float) ($discount->amount ?? 0), $sum);
        if ($fixedAmount <= 0) {
            return $cache[$cacheKey] = [];
        }

        $remaining = round($fixedAmount, 2);
        $lastId = (int) $items->last()->id;

        foreach ($items as $item) {
            $itemSubtotal = (float) $item->unit_price * (int) $item->qty;
            $amount = $item->id === $lastId
                ? $remaining
                : round($fixedAmount * ($itemSubtotal / $sum), 2);

            $amount = min($amount, $remaining, $itemSubtotal);
            $remaining = round($remaining - $amount, 2);

            if ($amount > 0) {
                $map[$item->id] = $amount;
            }
        }

        return $cache[$cacheKey] = $map;
    }

    public static function buildItemsStateFromOrder(Order $order): array
    {
        $order->loadMissing(['items.product.parent']);

        return $order->items
            ->sortBy('id')
            ->values()
            ->map(function (OrderItem $item): array {
                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'qty' => (int) $item->qty,
                    'unit_price' => (float) $item->unit_price,
                    'kitchen_note' => $item->kitchen_note,
                    'manual_discount_amount' => static::resolveCurrentItemDiscountValue($item->id),
                ];
            })
            ->all();
    }

    protected static function resolveOrderIdByItemId(int $orderItemId): ?int
    {
        static $cache = [];

        if (array_key_exists($orderItemId, $cache)) {
            return $cache[$orderItemId];
        }

        $orderId = (int) (OrderItem::query()->whereKey($orderItemId)->value('shop_order_id') ?? 0);

        return $cache[$orderItemId] = ($orderId > 0 ? $orderId : null);
    }

    protected static function resolveSelectedTimeDiscountId(Get $get, int $orderId): ?int
    {
        $paths = [
            '../../ui_time_discount_id',
            '../ui_time_discount_id',
            'ui_time_discount_id',
            '../../../ui_time_discount_id',
        ];

        foreach ($paths as $path) {
            $raw = $get($path);
            $id = is_numeric($raw) ? (int) $raw : 0;
            if ($id > 0) {
                return $id;
            }
        }

        static $fallbackCache = [];
        if (array_key_exists($orderId, $fallbackCache)) {
            return $fallbackCache[$orderId];
        }

        $meta = DB::table('bs_shop_order_adjustments')
            ->where('shop_order_id', $orderId)
            ->whereNull('shop_order_item_id')
            ->where('type', 'time')
            ->orderByDesc('id')
            ->value('meta');

        $metaArr = is_string($meta) ? json_decode($meta, true) : (is_array($meta) ? $meta : []);
        $id = (int) (data_get($metaArr, 'id') ?? data_get($metaArr, 'time_discount_id') ?? 0);

        return $fallbackCache[$orderId] = ($id > 0 ? $id : null);
    }

    /**
     * @return array<int,array{units:int,amount:float}> [order_item_id => ['units' => int, 'amount' => float]]
     */
    protected static function buildTimeDiscountRecipientsMap(int $orderId, int $discountId): array
    {
        static $cache = [];
        $cacheKey = $orderId . ':' . $discountId;

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $discount = TimeDiscount::query()->find($discountId);
        if (! $discount || ! $discount->is_active) {
            return $cache[$cacheKey] = [];
        }

        $percent = (float) ($discount->percent ?? 0);
        $eachN = (int) ($discount->nth_item ?? 0);
        if ($percent <= 0 || $eachN < 1) {
            return $cache[$cacheKey] = [];
        }

        $units = [];

        $items = OrderItem::query()
            ->where('shop_order_id', $orderId)
            ->with(['product.parent', 'product.categories', 'product.characteristicValues'])
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            $product = $item->product;
            if (! $product || $item->isPromoGift()) {
                continue;
            }

            if ($product->excludedFromPromotions()) {
                continue;
            }

            if (! static::matchesTimeDiscountScope($discount, $item)) {
                continue;
            }

            $qty = (int) ($item->qty ?? 0);
            $price = (float) ($item->unit_price ?? 0);
            if ($qty <= 0 || $price <= 0) {
                continue;
            }

            for ($i = 0; $i < $qty; $i++) {
                $units[] = [
                    'item_id' => (int) $item->id,
                    'price' => $price,
                ];
            }
        }

        if (count($units) === 0) {
            return $cache[$cacheKey] = [];
        }

        $result = [];

        if ($eachN === 1) {
            foreach ($units as $unit) {
                $itemId = (int) $unit['item_id'];
                if (! isset($result[$itemId])) {
                    $result[$itemId] = ['units' => 0, 'amount' => 0.0];
                }

                $result[$itemId]['units'] += 1;
                $result[$itemId]['amount'] += ((float) $unit['price']) * ($percent / 100);
            }

            foreach ($result as &$row) {
                $row['amount'] = round((float) $row['amount'], 2);
            }
            unset($row);

            return $cache[$cacheKey] = $result;
        }

        if (count($units) < $eachN) {
            return $cache[$cacheKey] = [];
        }

        if (intdiv(count($units), $eachN) <= 0) {
            return $cache[$cacheKey] = [];
        }

        $grouping = (string) ($discount->grouping_mode ?: TimeDiscount::GROUP_PRICE_SORTED);
        $target = (string) ($discount->apply_target ?: TimeDiscount::TARGET_CHEAPEST);
        $index = (int) ($discount->apply_index ?? 0);

        if ($grouping === TimeDiscount::GROUP_PRICE_SORTED) {
            usort($units, fn (array $a, array $b) => $b['price'] <=> $a['price']);
        }

        $chunks = array_chunk($units, $eachN);
        $chunks = array_values(array_filter($chunks, fn (array $chunk) => count($chunk) === $eachN));

        foreach ($chunks as $chunk) {
            $recipient = null;

            if ($target === TimeDiscount::TARGET_MOST_EXPENSIVE) {
                $recipient = collect($chunk)->sortByDesc('price')->first();
            } elseif ($target === TimeDiscount::TARGET_INDEX) {
                $sorted = collect($chunk)->sortBy('price')->values();
                $pos = max(1, min($eachN, $index > 0 ? $index : 1));
                $recipient = $sorted->get($pos - 1);
            } else {
                $recipient = collect($chunk)->sortBy('price')->first();
            }

            if (! is_array($recipient)) {
                continue;
            }

            $itemId = (int) ($recipient['item_id'] ?? 0);
            if ($itemId > 0) {
                if (! isset($result[$itemId])) {
                    $result[$itemId] = ['units' => 0, 'amount' => 0.0];
                }

                $result[$itemId]['units'] += 1;
                $result[$itemId]['amount'] += ((float) ($recipient['price'] ?? 0)) * ($percent / 100);
            }
        }

        foreach ($result as &$row) {
            $row['amount'] = round((float) $row['amount'], 2);
        }
        unset($row);

        return $cache[$cacheKey] = $result;
    }

    protected static function matchesTimeDiscountScope(TimeDiscount $discount, OrderItem $item): bool
    {
        $product = $item->product;
        if (! $product) {
            return false;
        }

        try {
            static $matchProductMethod;
            static $matchCategoryMethod;
            static $matchCharacteristicsMethod;

            if (! $matchProductMethod) {
                $matchProductMethod = new \ReflectionMethod(TimeDiscount::class, 'matchesProduct');
                $matchProductMethod->setAccessible(true);
            }

            if (! $matchCategoryMethod) {
                $matchCategoryMethod = new \ReflectionMethod(TimeDiscount::class, 'matchesCategory');
                $matchCategoryMethod->setAccessible(true);
            }

            if (! $matchCharacteristicsMethod) {
                $matchCharacteristicsMethod = new \ReflectionMethod(TimeDiscount::class, 'matchesCharacteristics');
                $matchCharacteristicsMethod->setAccessible(true);
            }

            if (! (bool) $matchProductMethod->invoke($discount, $product)) {
                return false;
            }

            if (! (bool) $matchCategoryMethod->invoke($discount, $product)) {
                return false;
            }

            if (! (bool) $matchCharacteristicsMethod->invoke($discount, $item)) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    protected static function getCallcenterTotalsSchema(): array
    {
        $sidebar = parent::getSidebarSchema();
        $amountSection = $sidebar[0] ?? null;

        if (! $amountSection instanceof Section) {
            return [];
        }

        $moved = [
            'order_total_right',
            'ui_adjustments_list',
            'ui_loyalty_spent',
            'shipping_price',
            'total_after_discount',
        ];

        $components = array_values(array_filter(
            $amountSection->getChildComponents(),
            fn ($component) => method_exists($component, 'getName')
                && in_array($component->getName(), $moved, true)
        ));

        foreach ($components as $component) {
            if (! method_exists($component, 'getName') || $component->getName() !== 'ui_loyalty_spent') {
                continue;
            }

            if ($component instanceof Placeholder) {
                $component->content(function (?Order $record) {
                    if (! $record) {
                        return new HtmlString('—');
                    }

                    $spent = static::resolveSpentBonuses($record);

                    if ($spent <= 0) {
                        return new HtmlString('<div class="text-sm text-gray-500">' . e(__('callcenter.order.bonuses_not_used')) . '</div>');
                    }

                    return new HtmlString('<div class="text-lg font-semibold">' . number_format($spent, 2, ',', ' ') . ' грн</div>');
                });
            }
        }

        // Promo preview state (used in create mode and slide-over selection)
        if (config('project.name') === '3piroga') {
            $components[] = Hidden::make('ui_coupon_code')->dehydrated(false);
            $components[] = Hidden::make('ui_coupon_gift')->dehydrated(false);
        }
        $components[] = Hidden::make('ui_selected_promo')->dehydrated(false)->reactive();
        $components[] = Hidden::make('ui_promo_preview_discount')->dehydrated(false)->reactive();
        $components[] = Hidden::make('ui_promo_preview_final')->dehydrated(false)->reactive();
        $components[] = Hidden::make('ui_promo_preview_label')->dehydrated(false)->reactive();

        // In create mode, show promo preview in the "total_after_discount" placeholder.
        foreach ($components as $component) {
            if (! method_exists($component, 'getName') || $component->getName() !== 'total_after_discount') {
                continue;
            }

            if (! $component instanceof Placeholder) {
                continue;
            }

            $component->content(function (?Order $record, Get $get) {
                $baseTotal = static::calcBaseTotalFromGet($get);
                $deliveryPrice = (float) ($get('shipping_price') ?? 0);

                if (! $record) {
                    $previewFinal = (float) ($get('ui_promo_preview_final') ?? 0);
                    $previewDiscount = (float) ($get('ui_promo_preview_discount') ?? 0);
                    $label = trim((string) ($get('ui_promo_preview_label') ?? ''));

                    if ($previewFinal > 0 && $previewDiscount >= 0) {
                        $html = '<div class="space-y-1">';
                        $html .= '<div class="text-lg font-semibold">' . number_format($previewFinal, 2, ',', ' ') . ' грн</div>';
                        if ($label !== '' && $label !== 'Без акции') {
                            $html .= '<div class="text-xs text-gray-500">Акція: ' . e($label) . '</div>';
                        }
                        if ($previewDiscount > 0) {
                            $html .= '<div class="text-xs text-gray-500">Знижка: -' . number_format($previewDiscount, 2, ',', ' ') . ' грн</div>';
                        }
                        $html .= '</div>';
                        return new HtmlString($html);
                    }

                    $val = number_format($baseTotal + $deliveryPrice, 2, ',', ' ') . ' грн';
                    return new HtmlString('<div class="text-lg font-semibold">'.$val.'</div>');
                }

                $resolved = static::resolveFinalAmount($record, $baseTotal, $deliveryPrice);
                $finalAmount = (float) ($resolved['final'] ?? 0);
                $val = number_format($finalAmount, 2, ',', ' ') . ' грн';

                return new HtmlString('<div class="text-lg font-semibold">'.$val.'</div>');
            });
        }

        $components[] = Toggle::make('fiscalize_in_cashalot')
            ->label(__('callcenter.order.fiscalize_in_cashalot'))
            ->helperText(__('callcenter.order.fiscalize_in_cashalot_help'))
            ->live()
            ->visible(fn (Get $get): bool => static::isCashalotFiscalPayment($get('payment')))
            ->dehydrated(true)
            ->dehydrateStateUsing(fn ($state, Get $get): bool => static::isCashalotFiscalPayment($get('payment')) && (bool) $state)
            ->afterStateHydrated(function (Toggle $component, $state, Get $get): void {
                if (! static::isCashalotFiscalPayment($get('payment')) && (bool) $state) {
                    $component->state(false);
                }
            })
            ->columnSpanFull();

        $components[] = TextInput::make('cash_from')
            ->label(__('callcenter.order.change_from'))
            ->numeric()
            ->step(0.01)
            ->suffix('грн')
            ->placeholder('0')
            ->dehydrated(true)
            ->live(debounce: 300)
            ->dehydrateStateUsing(function ($state, Get $get) {
                $payment = $get('payment');
                $value = $payment instanceof PaymentMethodEnum ? $payment->value : (int) $payment;

                if ($value !== PaymentMethodEnum::CASH->value) {
                    return null;
                }

                $normalized = (float) str_replace(',', '.', (string) $state);

                return $normalized > 0 ? $normalized : null;
            })
            ->visible(function (Get $get): bool {
                $payment = $get('payment');
                $value = $payment instanceof PaymentMethodEnum ? $payment->value : (int) $payment;

                return $value === PaymentMethodEnum::CASH->value;
            });

        $components[] = Placeholder::make('imported_discount_info')
            ->label('Импортированная скидка')
            ->dehydrated(false)
            ->content(function (?Order $record, Get $get) {
                $sourceId = (int) ($get('source_id') ?? $record?->source_id ?? 0);
                if ($sourceId <= 0) {
                    return new \Illuminate\Support\HtmlString('—');
                }

                $importDiscount = (float) ($record?->adjustments()
                    ->where('type', 'import_discount')
                    ->whereNull('shop_order_item_id')
                    ->value('amount') ?? 0);

                $discountAmount = abs($importDiscount);
                if ($discountAmount <= 0) {
                    return new \Illuminate\Support\HtmlString('<span class="text-sm text-gray-500">Нет</span>');
                }

                $subtotal = (float) ($record?->subtotal ?? 0);
                $percentText = '';
                if ($subtotal > 0) {
                    $percent = round(($discountAmount / $subtotal) * 100, 2);
                    $percentText = ' (' . number_format($percent, 2, ',', ' ') . '%)';
                }

                return new \Illuminate\Support\HtmlString(
                    '<span style="color:#dc2626;font-weight:600;">-'
                    . number_format($discountAmount, 2, ',', ' ')
                    . ' грн'
                    . e($percentText)
                    . '</span>'
                );
            });

        $components[] = Placeholder::make('cash_change')
            ->label('')
            ->hiddenLabel()
            ->dehydrated(false)
            ->visible(function (Get $get): bool {
                $payment = $get('payment');
                $value = $payment instanceof PaymentMethodEnum ? $payment->value : (int) $payment;

                return $value === PaymentMethodEnum::CASH->value;
            })
            ->content(function (?Order $record, Get $get) {
                $baseTotal = static::calcBaseTotalFromGet($get);
                $deliveryPrice = (float) ($get('shipping_price') ?? 0);
                $resolved = static::resolveFinalAmount($record, $baseTotal, $deliveryPrice);
                $finalAmount = (float) ($resolved['final'] ?? 0);

                $cashRaw = (string) ($get('cash_from') ?? '0');
                $cashFrom = (float) str_replace(',', '.', $cashRaw);

                if ($cashFrom <= 0) {
                    return __('callcenter.order.change_exact');
                }

                $change = $cashFrom - $finalAmount;

                if ($change < 0) {
                    return __('callcenter.order.change_not_enough') . ' ' . number_format(abs($change), 2, ',', ' ') . ' ' . __('callcenter.order.currency_uah');
                }

                return __('callcenter.order.change_due') . ' ' . number_format($change, 2, ',', ' ') . ' ' . __('callcenter.order.currency_uah');
            });

        $components[] = Placeholder::make('sidebar_receipt_buttons')
            ->label('')
            ->hiddenLabel()
            ->dehydrated(false)
            ->content(function (?Order $record, Get $get): HtmlString {
                $html = '<div style="display:flex;gap:8px;flex-wrap:wrap;">';

                if ($record?->exists) {
                    $html .= '<button type="button" wire:click="mountAction(\'open_order_journal_sidebar\')" style="display:block;flex:1;min-width:160px;padding:10px 12px;border:1px solid #4b5563;border-radius:8px;background:#f9fafb;color:#374151;font-weight:700;cursor:pointer;text-align:center;">' . e(__('order.tabs.journal')) . '</button>';
                }

                $html .= '<button type="button" wire:click="mountAction(\'print_client_receipt_sidebar\')" style="display:block;flex:1;padding:10px 12px;border:1px solid #2563eb;border-radius:8px;background:#eff6ff;color:#1d4ed8;font-weight:700;cursor:pointer;text-align:center;">' . e(__('callcenter.order.print_client_receipt')) . '</button>'
                    .'<button type="button" wire:click="mountAction(\'print_logistic_receipt_sidebar\')" style="display:block;flex:1;padding:10px 12px;border:1px solid #b45309;border-radius:8px;background:#fffbeb;color:#b45309;font-weight:700;cursor:pointer;text-align:center;">' . e(__('callcenter.order.print_logistic_receipt')) . '</button>'
                    .'<button type="button" wire:click="mountAction(\'print_client_and_logistic_receipts_sidebar\')" data-hotkey="cc-print-client-logistic" data-hotkey-label="Alt+P" style="display:block;flex:1;min-width:220px;padding:10px 12px;border:1px solid #166534;border-radius:8px;background:#ecfdf5;color:#166534;font-weight:700;cursor:pointer;text-align:center;">' . e(__('callcenter.order.print_client_and_logistic_receipt')) . '</button>';

                if ($record?->exists && \App\Filament\Resources\Shop\CashalotLogResource::canViewAny()
                    && ($receipt = $record->lastCashalotLog)) {
                    $url = \App\Filament\Resources\Shop\CashalotLogResource::getUrl('view', ['record' => $receipt]);
                    $html .= '<a style="flex-basis:100%;color:#0369a1" href="'.e($url).'">'.e(implode(' • ', array_filter([
                        'ПРРО', $receipt->provider, $receipt->prro?->organization_name, $receipt->register_number,
                        $receipt->status, $receipt->num_fiscal, $receipt->check_sum.' грн', $receipt->fiscalized_at,
                    ]))).'</a>';
                }

                if ($record?->exists && \App\Models\Shop\CashalotLog::allowed('fiscal_manual') && static::isCashalotFiscalPayment($get('payment')) && (bool) ($get('fiscalize_in_cashalot') ?? false)) {
                    $html .= '<button type="button" wire:click="mountAction(\'send_cashalot_receipt_sidebar\')" style="display:block;flex:1;min-width:220px;padding:10px 12px;border:1px solid #7c3aed;border-radius:8px;background:#f5f3ff;color:#6d28d9;font-weight:700;cursor:pointer;text-align:center;">' . e(__('callcenter.order.send_cashalot_receipt')) . '</button>';
                }

                return new HtmlString($html . '</div>');
            })
            ->columnSpanFull()
            ->visible(fn (LivewireComponent $livewire): bool => method_exists($livewire, 'mountAction'));

        return $components;
    }

    protected static function getCallcenterRightTabs(): array
    {
        return [
            Tab::make(__('order.sections.discounts_only'))
                ->schema([
                    Section::make(__('order.sections.discounts_only'))
                        ->schema(static::getCallcenterDiscountsSchema()),
                ]),

            Tab::make(__('order.sections.history_orders'))
                ->schema([
                    Section::make(__('order.sections.history_orders'))
                        ->schema(static::getCallcenterHistorySchema()),
                ]),
        ];
    }

    protected static function getCallcenterDiscountsSchema(): array
    {
        $sidebar = parent::getSidebarSchema();
        $amountSection = $sidebar[0] ?? null;

        if (! $amountSection instanceof Section) {
            return [];
        }

        $moved = [
            'order_total_right',
            'ui_adjustments_list',
            'ui_loyalty_spent',
            'shipping_price',
            'total_after_discount',
        ];

        return array_values(array_filter(
            $amountSection->getChildComponents(),
            fn ($component) => ! (method_exists($component, 'getName')
                && in_array($component->getName(), $moved, true))
        ));
    }

    protected static function getCallcenterStatusesSchema(): array
    {
        $sidebar = parent::getSidebarSchema();

        foreach ($sidebar as $section) {
            if (! $section instanceof Section) {
                continue;
            }

            $components = $section->getChildComponents();
            $hasStatus = collect($components)
                ->contains(fn ($component) => method_exists($component, 'getName') && $component->getName() === 'status_ui');

            if ($hasStatus) {
                return $components;
            }
        }

        return [];
    }

    public static function novaPostOrderStatusLabels(): array
    {
        return [
            OrderStatus::Cart->value => 'Чернетка (корзина)',
            OrderStatus::New->value => 'Нове',
            OrderStatus::Processing->value => 'Підтверджено',
            OrderStatus::Filling->value => 'Комплектується',
            OrderStatus::Assembled->value => 'Готове до відправки',
            OrderStatus::Shipped->value => 'Відправлено',
            OrderStatus::Delivered->value => 'Виконано',
            OrderStatus::Cancelled->value => 'Скасовано',
        ];
    }

    public static function novaPostTrackingStatusLabels(?string $deliveryType = null): array
    {
        $labels = [
            'created' => 'Створено',
            'at_branch' => 'У відділенні',
            'in_transit' => 'В дорозі',
            'arrived' => 'Прибув у відділення',
            'received' => 'Отримано',
            'cancelled' => 'Скасовано',
        ];

        if (config('project.name') === 'duxi') {
            $labels['at_branch'] = 'Прийнято Новою поштою';
            $labels['in_transit'] = 'У дорозі';
            $labels['arrived'] = match ($deliveryType) {
                'postomat' => 'Очікує в поштоматі',
                null => 'Очікує у відділенні або поштоматі',
                default => 'Очікує у відділенні',
            };
        }

        return $labels;
    }

    public static function novaPostTrackingStatusColors(): array
    {
        return [
            'created' => ['bg' => '#E0F2FE', 'text' => '#075985'],
            'at_branch' => ['bg' => '#FEF3C7', 'text' => '#92400E'],
            'in_transit' => ['bg' => '#DBEAFE', 'text' => '#1E40AF'],
            'arrived' => ['bg' => '#DCFCE7', 'text' => '#166534'],
            'received' => ['bg' => '#BBF7D0', 'text' => '#166534'],
            'cancelled' => ['bg' => '#FEE2E2', 'text' => '#991B1B'],
        ];
    }

    protected static function normalizeNovaPostOrderStatus(mixed $status): string
    {
        $status = $status instanceof OrderStatus ? $status->value : (string) $status;

        return match ($status) {
            OrderStatus::OnHold->value => OrderStatus::Processing->value,
            OrderStatus::Molding->value,
            OrderStatus::Baking->value => OrderStatus::Filling->value,
            OrderStatus::Prepared->value => OrderStatus::Assembled->value,
            default => array_key_exists($status, static::novaPostOrderStatusLabels())
                ? $status
                : OrderStatus::New->value,
        };
    }

    protected static function novaPostOrderStatuses(): array
    {
        return collect(static::novaPostOrderStatusLabels())
            ->filter(fn (string $label, string $status): bool => static::canSetStatus($status))
            ->all();
    }

    public static function novaPostOrderStatusFilterValues(string $status): array
    {
        return match ($status) {
            OrderStatus::Processing->value => [
                OrderStatus::Processing->value,
                OrderStatus::OnHold->value,
            ],
            OrderStatus::Filling->value => [
                OrderStatus::Filling->value,
                OrderStatus::Molding->value,
                OrderStatus::Baking->value,
            ],
            OrderStatus::Assembled->value => [
                OrderStatus::Assembled->value,
                OrderStatus::Prepared->value,
            ],
            default => [$status],
        };
    }

    protected static function getNovaPostStatusesSchema(string $statePath = 'data'): array
    {
        return [
            Hidden::make('status')
                ->default(fn (?Order $record) => static::normalizeNovaPostOrderStatus($record?->status ?? OrderStatus::New))
                ->afterStateHydrated(function (Hidden $component, mixed $state, ?Order $record): void {
                    $component->state(static::normalizeNovaPostOrderStatus($record?->status ?? $state ?? OrderStatus::New));
                })
                ->dehydrated(true),
            Hidden::make('status_ui')
                ->default(fn (?Order $record) => static::normalizeNovaPostOrderStatus($record?->status ?? OrderStatus::New))
                ->dehydrated(false),
            Hidden::make('downgrade_pending')->default(false)->dehydrated(false),
            Hidden::make('pending_status')->dehydrated(false),
            Hidden::make('downgrade_reason')->dehydrated(false),

            View::make('filament.callcenter.order-status-timeline')
                ->dehydrated(false)
                ->live()
                ->viewData(function (Get $get, ?Order $record) use ($statePath): array {
                    $current = static::normalizeNovaPostOrderStatus($get('status') ?? $record?->status ?? OrderStatus::New);
                    $times = $record?->status_times ?? [];
                    $labels = static::novaPostOrderStatusLabels();
                    unset($labels[OrderStatus::Cancelled->value]);

                    return [
                        'current' => $current,
                        'cancelled' => $current === OrderStatus::Cancelled->value,
                        'statuses' => $labels,
                        'cancelStatus' => OrderStatus::Cancelled->value,
                        'cancelLabel' => static::novaPostOrderStatusLabels()[OrderStatus::Cancelled->value],
                        'times' => $times,
                        'timeAliases' => [
                            OrderStatus::Processing->value => [OrderStatus::OnHold->value],
                            OrderStatus::Filling->value => [OrderStatus::Molding->value, OrderStatus::Baking->value],
                            OrderStatus::Assembled->value => [OrderStatus::Prepared->value],
                        ],
                        'canDowngrade' => static::canDowngrade(),
                        'allowed' => static::novaPostOrderStatuses(),
                        'ranks' => collect(OrderStatus::cases())->mapWithKeys(fn (OrderStatus $status): array => [
                            $status->value => $status->rank(),
                        ])->all(),
                        'statePath' => $statePath,
                        'trackingStages' => config('project.name') === 'duxi'
                            ? array_intersect_key(
                                static::novaPostTrackingStatusLabels((string) ($get('nova_delivery_type') ?? $record?->nova_delivery_type)),
                                array_flip(['in_transit', 'arrived']),
                            )
                            : [],
                        'trackingStatus' => filled($get('nova_ttn') ?? $record?->nova_ttn)
                            ? ($get('nova_status') ?? $record?->nova_status)
                            : null,
                        'trackingLabel' => config('project.name') === 'duxi' && filled($get('nova_ttn') ?? $record?->nova_ttn)
                            ? (static::novaPostTrackingStatusLabels((string) ($get('nova_delivery_type') ?? $record?->nova_delivery_type))[$get('nova_status') ?? $record?->nova_status ?? ''] ?? 'Очікуємо дані відстеження')
                            : null,
                    ];
                }),

            static::cancellationReasonField(),

            Group::make([
                Textarea::make('downgrade_reason')
                    ->label(__('order.fields.rollback_reason'))
                    ->placeholder(__('order.placeholders.rollback_reason'))
                    ->required()
                    ->rows(3)
                    ->dehydrated(false),

                Actions::make([
                    FormAction::make('confirmNovaPostDowngradeInline')
                        ->label(__('order.actions.confirm_rollback'))
                        ->color('danger')
                        ->icon('heroicon-m-arrow-uturn-left')
                        ->action(function (callable $get, callable $set, $livewire, Order $record): void {
                            $to = $get('pending_status');
                            $reason = trim((string) $get('downgrade_reason'));

                            if (! $to) {
                                return;
                            }

                            if ($to === OrderStatus::Cancelled->value || ! static::canSetStatus($to) || ! static::canDowngrade()) {
                                Notification::make()->danger()->title('Немає прав')->send();
                                return;
                            }

                            $from = $record->status->value;
                            $record->extra_reason = $reason;
                            $record->status = OrderStatus::from($to);
                            $record->save();

                            activity('order')->performedOn($record)->causedBy(auth('admin')->user())
                                ->event('status_downgraded')->withProperties([
                                    'action' => 'status_downgraded',
                                    'from' => $from,
                                    'to' => $to,
                                    'reason' => $reason,
                                ])->log(__('order.journal.status_rollback'));

                            $set('status', $to);
                            $set('status_ui', $to);
                            $set('downgrade_pending', false);
                            $set('pending_status', null);
                            $set('downgrade_reason', null);
                            $livewire->prevStatus = $to;

                            Notification::make()->success()->title('Статус повернено')->send();
                        }),
                    FormAction::make('cancelNovaPostDowngradeInline')
                        ->label(__('order.actions.cancel'))
                        ->color('gray')
                        ->icon('heroicon-m-x-mark')
                        ->action(function (callable $set): void {
                            $set('downgrade_pending', false);
                            $set('pending_status', null);
                            $set('downgrade_reason', null);
                        }),
                ])->alignment('left'),
            ])->visible(fn (callable $get): bool => (bool) $get('downgrade_pending')),
        ];
    }

    protected static function getCallcenterHistorySchema(): array
    {
        return [
            View::make('filament.callcenter.order-history-sidebar-panel')
                ->dehydrated(false)
                ->live()
                ->viewData(function (Get $get, ?Order $record): array {
                    $clientId = (int) ($get('clients_id') ?? $record?->clients_id ?? 0);
                    $excludeOrderId = (int) ($record?->id ?? 0);

                    $orders = $clientId
                        ? \App\Models\Shop\Order::query()
                            ->where('clients_id', $clientId)
                            ->when($excludeOrderId > 0, fn ($q) => $q->whereKeyNot($excludeOrderId))
                            ->with(['clientAddress:id,street,house,apartment,city,intercom,floor,entrance,note,is_private_house,type,latitude,longitude,street_place_id,formatted_address'])
                            ->latest('created_at')
                            ->limit(15)
                            ->get(['id', 'number', 'created_at', 'client_address_id'])
                        : collect();

                    return [
                        'orders' => $orders,
                    ];
                })
                ->key(fn (Get $get, ?Order $record): string => 'cc-history-'
                    . ($get('clients_id') ?? $record?->clients_id ?? 'none')
                    . '-'
                    . ($get('history_refresh') ?? '0')),
        ];
    }

    protected static function getCallcenterMetadataSchema(): array
    {
        $sidebar = parent::getSidebarSchema();

        foreach ($sidebar as $section) {
            if (! $section instanceof Section) {
                continue;
            }

            $components = $section->getChildComponents();
            $hasCreatedAt = collect($components)
                ->contains(fn ($component) => method_exists($component, 'getName') && $component->getName() === 'created_at');

            if ($hasCreatedAt) {
                return $components;
            }
        }

        return [];
    }

    public static function getRelations(): array
    {
        return [];
    }

    protected static function getOrderItemsView(): string
    {
        $view = (string) Setting::admin('callcenter.order_items_view', 'compact');

        return in_array($view, ['compact', 'photo'], true) ? $view : 'compact';
    }

    protected static function renderOrderItemProductCard(int $productId, string $locale, float $qty = 0, int $orderItemId = 0): HtmlString
    {
        if ($productId <= 0) {
            return new HtmlString(
                '<div class="callcenter-product-card">'
                . '<div class="callcenter-product-card-image is-empty"></div>'
                . '<div class="callcenter-product-card-info">'
                . '<div class="callcenter-product-card-title">Товар не выбран</div>'
                . '<div class="callcenter-product-card-meta">Товар не выбран</div>'
                . '</div>'
                . '</div>'
            );
        }

        $product = Product::query()
            ->select(['id', 'title', 'short_name', 'parent_id', 'sku', 'code2', 'main_image', 'main_image_small'])
            ->with([
                'parent:id,title,short_name,sku,code2,main_image,main_image_small',
                'productCharacteristicValues.characteristic:id,slug,svg_image_id',
                'productCharacteristicValues.characteristic.svgImage',
                'productCharacteristicValues.characteristicValue:id,characteristic_id,value',
            ])
            ->find($productId);

        if (! $product) {
            return new HtmlString('<div class="callcenter-product-card"><div class="callcenter-product-card-title">Товар не найден</div></div>');
        }

        $title = static::productLabel($product, $locale);
        $article = trim((string) ($product->sku ?: $product->code2 ?: $product->parent?->sku ?: $product->parent?->code2 ?: ''));
        $image = static::resolveProductImageUrl($product);
        $chars = static::resolveProductCardCharacteristics($product);

        $meta = [];
        if (config('project.name') === '3piroga' && $orderItemId > 0
            && OrderItem::query()->whereKey($orderItemId)->where('meta->line_type', 'promo_gift')->exists()) {
            $meta[] = '<span class="callcenter-product-card-char">🎁 Подарунок</span>';
        }
        $unitLabel = static::getOrderItemUnitLabel($productId, $qty, [], $orderItemId);

        if ($unitLabel !== '' && $unitLabel !== '-') {
            $meta[] = '<span class="callcenter-product-card-char"><span>' . e($unitLabel) . '</span></span>';
        }

        if ($article !== '') {
            $meta[] = '<span class="callcenter-product-card-article">Артикул: ' . e($article) . '</span>';
        }

        foreach ($chars as $char) {
            $icon = $char['svg'] !== ''
                ? '<img src="' . e($char['svg']) . '" alt="" class="callcenter-product-card-char-icon">'
                : '';
            $meta[] = '<span class="callcenter-product-card-char">' . $icon . '<span>' . e($char['value']) . '</span></span>';
        }

        return new HtmlString(
            '<div class="callcenter-product-card">'
            . '<img src="' . e($image) . '" alt="" class="callcenter-product-card-image">'
            . '<div class="callcenter-product-card-info">'
            . '<div class="callcenter-product-card-title">' . e($title) . '</div>'
            . '<div class="callcenter-product-card-meta">' . implode('', $meta) . '</div>'
            . '</div>'
            . '</div>'
        );
    }

    protected static function resolveProductImageUrl(Product $product): string
    {
        $path = trim((string) ($product->main_image_small ?: $product->main_image ?: $product->parent?->main_image_small ?: $product->parent?->main_image ?: ''));

        if ($path === '') {
            return asset('images/no-image.svg');
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return asset('storage/' . ltrim($path, '/'));
    }

    protected static function resolveProductCardCharacteristics(Product $product): array
    {
        $keep = ['rozmir-pirogiv', 'rozmiri-insi', 'vaga-grami', 'vaga-setiv', 'vaga'];
        $rows = $product->productCharacteristicValues ?? collect();

        if ($rows->isEmpty() && $product->parent) {
            $product->parent->loadMissing([
                'productCharacteristicValues.characteristic:id,slug,svg_image_id',
                'productCharacteristicValues.characteristic.svgImage',
                'productCharacteristicValues.characteristicValue:id,characteristic_id,value',
            ]);
            $rows = $product->parent->productCharacteristicValues ?? collect();
        }

        return $rows
            ->map(function (ProductCharacteristicValue $row) use ($keep): ?array {
                $slug = (string) ($row->characteristic?->slug ?? $row->characteristicValue?->characteristic?->slug ?? '');

                if ($slug === '' || ! in_array($slug, $keep, true)) {
                    return null;
                }

                $value = static::resolveUnitValueFromRow($row);

                if ($value === '') {
                    return null;
                }

                return [
                    'value' => $value,
                    'svg' => (string) ($row->characteristic?->svgImage?->url ?? ''),
                ];
            })
            ->filter()
            ->values()
            ->take(2)
            ->all();
    }

    protected static function getOrderItemUnitLabel(int $productId, float $qty = 0, array $snapshot = [], int $orderItemId = 0): string
    {
        $metaLabel = static::resolveOrderItemMeasureLabelFromMeta((array) data_get($snapshot, 'meta', []));
        if ($metaLabel !== '') {
            return $metaLabel;
        }

        $snapshotLabel = trim((string) data_get($snapshot, 'menu_measure_label', ''));
        if ($snapshotLabel !== '') {
            return $snapshotLabel;
        }

        if ($orderItemId > 0) {
            $storedItem = OrderItem::query()
                ->whereKey($orderItemId)
                ->first(['id', 'product_snapshot', 'meta']);

            $storedMetaLabel = static::resolveOrderItemMeasureLabelFromMeta((array) ($storedItem?->meta ?? []));
            if ($storedMetaLabel !== '') {
                return $storedMetaLabel;
            }

            $storedSnapshot = $storedItem?->product_snapshot;

            if (is_array($storedSnapshot) || (is_string($storedSnapshot) && $storedSnapshot !== '')) {
                $decoded = is_array($storedSnapshot) ? $storedSnapshot : json_decode($storedSnapshot, true);
                $storedLabel = is_array($decoded)
                    ? trim((string) data_get($decoded, 'menu_measure_label', ''))
                    : '';

                if ($storedLabel !== '') {
                    return $storedLabel;
                }
            }
        }

        return static::getProductUnitLabel($productId, $qty);
    }

    protected static function resolveOrderItemMeasureLabelFromMeta(array $meta): string
    {
        $volume = trim((string) ($meta['volume'] ?? ''));
        if ($volume !== '') {
            return $volume;
        }

        $cartLabel = trim((string) ($meta['cart_label'] ?? ''));
        if ($cartLabel === '') {
            return '';
        }

        preg_match('/\d+(?:[.,]\d+)?\s*(?:мл|ml)/iu', $cartLabel, $matches);

        return trim((string) ($matches[0] ?? $cartLabel));
    }

    protected static function getProductUnitLabel(int $productId, float $qty = 0): string
    {
        static $cache = [];
        $cacheKey = $productId . ':' . rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.');

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $product = \App\Models\Shop\Product::query()
            ->with('unit')
            ->select(['id', 'parent_id', 'unit_id', 'price_unit_quantity'])
            ->find($productId);

        if ($product?->unit && $product->unit->code !== 'sht') {
            $locale = app()->getLocale();

            $quantity = (float) ($product->price_unit_quantity ?? 1);
            if ($product->unit->code === 'ml' && $qty > 1 && $quantity <= 1) {
                $quantity = $qty;
            }

            $quantityLabel = rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
            $unit = $product->unit->getTranslation('short_name', $locale, false)
                ?: $product->unit->getTranslation('name', $locale, false)
                ?: $product->unit->code;

            return $cache[$cacheKey] = ($quantityLabel ?: '1') . ' ' . $unit;
        }

        $productIds = array_values(array_unique(array_filter([
            $productId,
            (int) ($product?->parent_id ?? 0),
        ])));

        $priority = ['volume', 'obiem', 'obyem', 'obem', 'rozmir-pirogiv', 'rozmiri-insi', 'vaga-grami', 'vaga-setiv', 'vaga'];

        $rows = ProductCharacteristicValue::query()
            ->with([
                'characteristic:id,slug',
                'characteristicValue:id,characteristic_id,value',
                'characteristicValue.characteristic:id,slug',
            ])
            ->whereIn('product_id', $productIds)
            ->get();

        foreach ($productIds as $pid) {
            $productRows = $rows->where('product_id', $pid)->values();

            foreach ($priority as $slug) {
                $match = $productRows->first(function (ProductCharacteristicValue $row) use ($slug): bool {
                    $rowSlug = $row->characteristic?->slug
                        ?? $row->characteristicValue?->characteristic?->slug;

                    return $rowSlug === $slug;
                });

                if (! $match) {
                    continue;
                }

                $value = static::resolveUnitValueFromRow($match);

                if ($value !== '') {
                    return $cache[$cacheKey] = $value;
                }
            }
        }

        Log::info('Callcenter unit lookup: no unit found', [
            'product_id' => $productId,
            'checked_product_ids' => $productIds,
            'rows' => $rows->map(function (ProductCharacteristicValue $row) {
                return [
                    'product_id' => $row->product_id,
                    'characteristic_slug' => $row->characteristic?->slug,
                    'characteristic_value_slug' => $row->characteristicValue?->characteristic?->slug,
                    'value_text' => $row->value_text,
                    'value_number' => $row->value_number,
                    'value_label' => $row->characteristicValue?->label,
                ];
            })->values()->all(),
        ]);

        return $cache[$cacheKey] = '-';
    }

    protected static function getProductDescriptionForTooltip(int $productId): string
    {
        static $cache = [];

        if (isset($cache[$productId])) {
            return $cache[$productId];
        }

        $product = \App\Models\Shop\Product::query()
            ->select(['id', 'parent_id', 'description', 'short_desc'])
            ->find($productId);

        if (! $product) {
            return $cache[$productId] = 'Описание отсутствует';
        }

        $description = static::extractProductDescriptionText($product);

        if ($description === '' && (int) ($product->parent_id ?? 0) > 0) {
            $parent = \App\Models\Shop\Product::query()
                ->select(['id', 'description', 'short_desc'])
                ->find((int) $product->parent_id);

            if ($parent) {
                $description = static::extractProductDescriptionText($parent);
            }
        }

        if ($description === '') {
            $description = 'Описание отсутствует';
        }

        return $cache[$productId] = $description;
    }

    protected static function extractProductDescriptionText(\App\Models\Shop\Product $product): string
    {
        $locale = app()->getLocale();
        $defaultLocale = config('app.locale', 'uk');

        $description = static::extractLocalizedText($product->getRawOriginal('description'), $locale, $defaultLocale);

        if ($description === '') {
            $description = trim((string) ($product->short_desc ?? ''));
        }

        $description = preg_replace('/\s+/u', ' ', strip_tags($description));
        $description = trim((string) $description);

        if ($description === '') {
            return '';
        }

        if (mb_strlen($description) > 300) {
            return rtrim(mb_substr($description, 0, 297)) . '...';
        }

        return $description;
    }

    protected static function extractLocalizedText(mixed $raw, string $locale, string $defaultLocale): string
    {
        if (is_array($raw)) {
            $value = $raw[$locale]
                ?? $raw[$defaultLocale]
                ?? $raw['uk']
                ?? $raw['ru']
                ?? $raw['en']
                ?? (count($raw) ? reset($raw) : '');

            return trim((string) $value);
        }

        if (! is_string($raw)) {
            return '';
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return '';
        }

        $decoded = json_decode($trimmed, true);

        if (is_array($decoded)) {
            $value = $decoded[$locale]
                ?? $decoded[$defaultLocale]
                ?? $decoded['uk']
                ?? $decoded['ru']
                ?? $decoded['en']
                ?? (count($decoded) ? reset($decoded) : '');

            return trim((string) $value);
        }

        return $trimmed;
    }

    protected static function recalculateShippingFromCurrentForm(Get $get, Set $set, ?\App\Models\Shop\Order $record): void
    {
        $selfPickup = (bool) ($get('self_pickup') ?? false);

        if ($selfPickup) {
            $set('shipping_price', 0);
            $set('delivery_price_auto', 'items_pickup_' . microtime(true));
            return;
        }

        $address = (array) ($get('address') ?? []);
        $lat = $address['latitude'] ?? null;
        $lng = $address['longitude'] ?? null;

        if (! $lat || ! $lng) {
            return;
        }

        if (! $record) {
            $recordId = (int) ($get('id') ?? 0);
            $record = $recordId > 0 ? Order::query()->find($recordId) : null;
        }
        $orderTotal = (float) parent::calcDeliveryBaseFromGet($get, $record);

        $tempOrder = new Order();
        $tempOrder->address = $address;
        $tempOrder->self_pickup = false;

        $delivery = app(\App\Services\DeliveryCalculationService::class)
            ->calculateDelivery($tempOrder, $orderTotal);

        $set('shipping_price', (float) ($delivery['price'] ?? 0));
        $set('delivery_price_auto', 'items_recalc_' . microtime(true));
    }

    protected static function persistOrderItemInlineChanges(Get $get, array $changes, $livewire): void
    {
        if (! isset($livewire->record) || ! $livewire->record?->exists) {
            return;
        }

        $orderItemId = (int) ($get('id') ?? 0);

        if ($orderItemId <= 0) {
            return;
        }

        $item = OrderItem::query()->whereKey($orderItemId)->first();

        if (! $item) {
            return;
        }

        $item->update($changes);

        $record = $livewire->record->fresh();
        if (! $record) {
            return;
        }

        $pricing = app(\App\Services\OrderPricing::class);

        $timeAdj = $record->adjustments()
            ->where('type', 'time')
            ->whereNull('shop_order_item_id')
            ->latest('id')
            ->first();

        if ($timeAdj) {
            $timeId = (int) (data_get($timeAdj->meta, 'id') ?? data_get($timeAdj->meta, 'time_discount_id') ?? 0);

            if ($timeId > 0) {
                $pricing->applyTimeExclusive(
                    $record,
                    $timeId,
                    'single',
                    static::resolveDiscountMomentForOrder($record)
                );
            } else {
                $pricing->recalc($record);
            }
        } else {
            $fixedAdj = $record->adjustments()
                ->where('type', 'fixed')
                ->whereNull('shop_order_item_id')
                ->latest('id')
                ->first();

            if ($fixedAdj) {
                $fixedId = (int) (data_get($fixedAdj->meta, 'id') ?? data_get($fixedAdj->meta, 'fixed_discount_id') ?? 0);

                if ($fixedId > 0) {
                    $pricing->applyFixedExclusive($record, $fixedId, 'single');
                } else {
                    $pricing->recalc($record);
                }
            } else {
                $pricing->recalc($record);
            }
        }

        $livewire->record = $record->fresh();
        $livewire->record->recalculateTotalPrice();
    }

    protected static function persistOrderItemManualDiscount(Get $get, $state, $livewire): void
    {
        if (! isset($livewire->record) || ! $livewire->record?->exists) {
            return;
        }

        $orderItemId = (int) ($get('id') ?? 0);

        if ($orderItemId <= 0) {
            return;
        }

        $item = OrderItem::query()->whereKey($orderItemId)->first();

        if (! $item) {
            return;
        }

        $raw = trim((string) $state);

        $adjustment = OrderAdjustment::query()->firstOrNew([
            'shop_order_id' => $item->shop_order_id,
            'shop_order_item_id' => $item->id,
            'type' => 'manual_item_override',
        ]);

        if ($raw === '') {
            if ($adjustment->exists) {
                $adjustment->delete();
            }

            $record = $livewire->record->fresh();

            if ($record) {
                app(\App\Services\OrderPricing::class)->recalc($record);
                $livewire->record = $record->fresh();
                $livewire->record?->recalculateTotalPrice();
            }

            return;
        }

        $requested = max(0, (float) str_replace(',', '.', $raw));
        $subtotal = max(0, round((float) $item->unit_price * (float) $item->qty, 2));
        $targetDiscount = min($requested, $subtotal);

        if ($targetDiscount <= 0) {
            if ($adjustment->exists) {
                $adjustment->delete();
            }

            $record = $livewire->record->fresh();

            if ($record) {
                app(\App\Services\OrderPricing::class)->recalc($record);
                $livewire->record = $record->fresh();
                $livewire->record?->recalculateTotalPrice();
            }

            return;
        }

        $adjustment->fill([
            'label' => 'Ручна знижка на товар',
            'amount' => -1 * $targetDiscount,
            'meta' => [
                'amount' => $targetDiscount,
                'mode' => 'override',
                'source' => 'callcenter',
            ],
        ]);
        $adjustment->save();

        $record = $livewire->record->fresh();

        if (! $record) {
            return;
        }

        app(\App\Services\OrderPricing::class)->recalc($record);

        $livewire->record = $record->fresh();
        $livewire->record?->recalculateTotalPrice();
    }

    protected static function resolveDiscountMomentForOrder(Order $order): Carbon
    {
        $tz = config('app.timezone', 'Europe/Kyiv');

        if (! (bool) $order->as_soon_possible && $order->date_order) {
            $date = $order->date_order instanceof \DateTimeInterface
                ? Carbon::instance($order->date_order)->setTimezone($tz)
                : Carbon::parse((string) $order->date_order, $tz);

            if ($order->time_order) {
                $time = $order->time_order instanceof \DateTimeInterface
                    ? Carbon::instance($order->time_order)->setTimezone($tz)->format('H:i:s')
                    : Carbon::parse((string) $order->time_order, $tz)->format('H:i:s');
                $date->setTimeFromTimeString($time);
            }

            return $date;
        }

        if ($order->dat) {
            $date = $order->dat instanceof \DateTimeInterface
                ? Carbon::instance($order->dat)->setTimezone($tz)
                : Carbon::parse((string) $order->dat, $tz);

            if ($order->time_start) {
                $time = $order->time_start instanceof \DateTimeInterface
                    ? Carbon::instance($order->time_start)->setTimezone($tz)->format('H:i:s')
                    : Carbon::parse((string) $order->time_start, $tz)->format('H:i:s');
                $date->setTimeFromTimeString($time);
            }

            return $date;
        }

        return now($tz);
    }

    protected static function resolveUnitValueFromRow(ProductCharacteristicValue $row): string
    {
        $value = trim((string) ($row->value_text ?? ''));

        if ($value !== '') {
            return $value;
        }

        if ($row->value_number !== null) {
            return (string) $row->value_number;
        }

        if ($row->characteristicValue) {
            $label = trim((string) ($row->characteristicValue->label ?? ''));

            if ($label !== '') {
                return $label;
            }

            $raw = $row->characteristicValue->getRawOriginal('value');

            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);

                if (is_array($decoded)) {
                    $locale = app()->getLocale();

                    return trim((string) (
                        $decoded[$locale]
                        ?? $decoded['uk']
                        ?? $decoded['ru']
                        ?? $decoded['en']
                        ?? (count($decoded) ? reset($decoded) : '')
                    ));
                }

                return trim($raw, " \t\n\r\0\x0B\"");
            }
        }

        return '';
    }

    public static function getWidgets(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListOrders::route('/'),
            'create' => Pages\CreateOrder::route('/create'),
            'edit'   => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
