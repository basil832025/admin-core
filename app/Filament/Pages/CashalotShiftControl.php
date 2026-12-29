<?php

namespace App\Filament\Pages;

use App\Models\Shop\CashalotCommandLog;
use App\Models\Shop\Prro;
use App\Services\CashalotApiClient;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Arr;

class CashalotShiftControl extends Page implements Forms\Contracts\HasForms
{
    use Forms\Concerns\InteractsWithForms;

    /**
     * Form state container.
     * Filament expects fields to live under a state path to avoid creating many public props.
     *
     * @var array<string, mixed>
     */
    public array $data = [];

    #[\Livewire\Attributes\Locked]
    public array $syncPreview = [];

    #[\Livewire\Attributes\Locked]
    public array $shiftReport = [];

    protected static ?string $navigationGroup = null;

    protected static ?string $navigationLabel = 'Управління змінами';

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?int $navigationSort = 97;

    protected static string $view = 'filament.pages.cashalot-shift-control';

    protected static ?string $title = 'Управління змінами';

    public ?string $prro_number = null;

    public ?string $organization_name = null;

    #[\Livewire\Attributes\Locked]
    public array $registerStatus = [];

    public array $last_response = [];

    public ?string $last_action = null;

    public string $last_response_json = '';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();
        if (! $user || ! $user instanceof \App\Models\User) {
            return false;
        }

        return (method_exists($user, 'hasRole') && $user->hasRole(config('shield.super_admin.name', 'super_admin')))
            || $user->can('page_CashalotShiftControl');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        $prro = Prro::query()
            ->where('is_active', true)
            ->orderByDesc('use_for_liqpay')
            ->latest('id')
            ->first();

        if ($prro) {
            $this->registerStatus = $this->savedStatus($prro);
        }
        $this->prro_number = $prro?->prro_number;
        $this->organization_name = $prro?->organization_name;

        $this->form->fill([
            'prro_id' => $prro?->id,
            'zrep_auto' => true,
            'visualization' => false,
            'service_deposit_sum' => null,
            'service_issue_sum' => null,
            'last_response_json' => '',
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->statePath('data')
            ->schema([
                Forms\Components\Section::make('Активний ПРРО')
                    ->schema([
                        Forms\Components\Select::make('prro_id')->label('Каса')->required()->live()
                            ->options(fn () => Prro::options())
                            ->afterStateUpdated(function ($state): void {
                                $this->registerStatus = [];
                                $this->last_response = [];
                                $this->data['last_response_json'] = $this->last_response_json = '';
                                $this->last_action = null;
                                $this->refreshRegisterStatus();
                            }),
                    ]),

                Forms\Components\View::make('filament.pages.prro-status')
                    ->visible(fn () => ! empty($this->registerStatus))
                    ->viewData(fn () => ['status' => $this->registerStatus, 'json' => $this->registerStatus['json'] ?? '']),

                Forms\Components\Section::make('Керування Cashalot')->visible(fn () => $this->cashalotSelected())
                    ->columns(3)
                    ->schema([
                        Forms\Components\Toggle::make('zrep_auto')
                            ->label('Auto Z при закритті')
                            ->default(true),
                        Forms\Components\Toggle::make('visualization')
                            ->label('Visualization (Base64)')
                            ->default(false)
                            ->helperText('Відповідь може бути дуже великою.'),
                    ]),

                Forms\Components\Section::make('Службові операції')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('service_deposit_sum')
                            ->label('Внесення (сума)')
                            ->numeric()
                            ->minValue(0.01)
                            ->step('0.01')
                            ->placeholder('0.00'),
                        Forms\Components\TextInput::make('service_issue_sum')
                            ->label('Інкасація (сума)')
                            ->numeric()
                            ->minValue(0.01)
                            ->step('0.01')
                            ->placeholder('0.00'),
                    ]),

                Forms\Components\Section::make('Остання відповідь')
                    ->visible(fn () => $this->last_action !== null && $this->last_action !== 'TransactionsRegistrarState')
                    ->schema([
                        Forms\Components\Placeholder::make('last_action')
                            ->label('Операція')
                            ->content(fn (): string => $this->last_action ?: '-'),
                        Forms\Components\Textarea::make('last_response_json')
                            ->label('JSON')
                            ->rows(14)
                            ->disabled()
                            ->dehydrated(false),
                    ]),
            ]);
    }

    protected function getActions(): array
    {
        return [
            Action::make('state')
                ->label('Стан ПРРО')
                ->icon('heroicon-o-signal')
                ->action(function (): void {
                    $this->refreshRegisterStatus();
                }),

            Action::make('openShift')
                ->label('Відкрити зміну')
                ->icon('heroicon-o-play')
                ->color('gray')
                ->action(function (): void {
                    $this->call('OpenShift', fn (CashalotApiClient $api) => $api->openShift());
                }),

            Action::make('closeShift')->requiresConfirmation()
                ->label('Закрити зміну')
                ->icon('heroicon-o-stop')
                ->color('warning')
                ->action(function (): void {
                    $state = $this->form->getState();
                    $zrepAuto = (bool) Arr::get($state, 'zrep_auto', true);
                    $vis = (bool) Arr::get($state, 'visualization', false);
                    $this->call('CloseShift', fn (CashalotApiClient $api) => $api->closeShift($zrepAuto, $vis));
                }),

            Action::make('xReport')
                ->label('X-звіт')
                ->icon('heroicon-o-chart-bar')
                ->color('gray')
                ->modalHeading('X-звіт · Поточна зміна')
                ->modalWidth('2xl')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Закрити звіт')
                ->mountUsing(function (Action $action): void {
                    abort_unless(static::canAccess(), 403);
                    $this->shiftReport = [];
                    $register = Prro::where('is_active', true)->findOrFail($this->data['prro_id'] ?? null);
                    try {
                        $report = match ($register->provider) {
                            'cashalot' => (new CashalotApiClient(app(\App\Services\PrroConfigService::class)
                                ->getForCashalot($register)))->xReport(),
                            'checkbox' => (new \App\Services\CheckboxApiClient($register))->command('XReport'),
                            default => throw new \RuntimeException('Каса не підтримує X-звіт.'),
                        };
                        $this->shiftReport = $report + ['number' => $register->prro_number,
                            'test' => $register->is_test, 'time' => now('Europe/Kyiv')->format('d.m.Y H:i:s')];
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('X-звіт недоступний')
                            ->body(get_class($e) === \RuntimeException::class
                                ? $e->getMessage() : 'Перевірте журнал команд та стан каси.')->send();
                        $action->cancel();
                    }
                })
                ->modalContent(fn () => view('filament.pages.shift-x-report', ['report' => $this->shiftReport])),

            Action::make('registerZ')->visible(fn () => $this->cashalotSelected())
                ->label('Z-звіт')
                ->icon('heroicon-o-document-text')
                ->color('primary')
                ->action(function (): void {
                    $state = $this->form->getState();
                    $vis = (bool) Arr::get($state, 'visualization', false);
                    $this->call('RegisterZRep', fn (CashalotApiClient $api) => $api->registerZRep(null, $vis));
                }),

            Action::make('documentInfo')->visible(fn () => $this->cashalotSelected())
                ->label('Документ за номером')
                ->form([
                    Forms\Components\TextInput::make('number')->label('Локальний номер')
                        ->required()->integer()->minValue(1)->maxValue(9999999999),
                ])
                ->action(function (array $data): void {
                    $this->call('DocumentInfoByLocalNum', fn (CashalotApiClient $api) => $api->documentInfoByLocalNum((int) $data['number']));
                }),

            Action::make('cleanup')->visible(fn () => $this->cashalotSelected())
                ->label('Синхронізувати ПРРО')
                ->icon('heroicon-o-wrench-screwdriver')
                ->color('danger')
                ->requiresConfirmation()
                ->mountUsing(function (Form $form, Action $action): void {
                    abort_unless(static::canAccess(), 403);
                    $this->syncPreview = [];
                    $register = Prro::where('is_active', true)->where('provider', 'cashalot')
                        ->findOrFail($this->data['prro_id'] ?? null);
                    try {
                        $config = app(\App\Services\PrroConfigService::class)->getForCashalot($register);
                        $this->syncPreview = (new CashalotApiClient($config))->previewSynchronization();
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->persistent()->title('Синхронізацію заблоковано')
                            ->body(get_class($e) === \RuntimeException::class
                                ? $e->getMessage() : 'Не вдалося перевірити касу. Перегляньте журнал команд.')->send();
                        $action->cancel();
                    }
                    $form->fill(['confirmed' => false]);
                })
                ->modalHeading(fn () => 'Синхронізувати ПРРО '.($this->syncPreview['Register'] ?? '').'?')
                ->modalContent(fn () => view('filament.pages.cashalot-sync-preview', ['audit' => $this->syncPreview]))
                ->form([
                    Forms\Components\Checkbox::make('confirmed')->accepted()
                        ->label(fn () => ($this->syncPreview['WasOpen'] ?? false)
                            ? 'Підтверджую очищення локальних даних, закриття зміни та можливе формування Z-звіту'
                            : 'Підтверджую очищення локальних даних і синхронізацію'),
                ])
                ->modalSubmitActionLabel('Синхронізувати')
                ->action(function (array $data): void {
                    $preview = $this->syncPreview;
                    $this->syncPreview = [];
                    $this->call('Cleanup', fn (CashalotApiClient $api) => $api->synchronize(
                        $preview, ($data['confirmed'] ?? false) === true
                    ));
                }),

            Action::make('serviceDeposit')->requiresConfirmation()
                ->label('Внесення')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('primary')
                ->action(function (): void {
                    $state = $this->form->getState();
                    $sum = (float) (Arr::get($state, 'service_deposit_sum') ?? 0);
                    if ($sum <= 0) {
                        Notification::make()
                            ->title('ПРРО: помилка')
                            ->body('Вкажіть суму внесення')
                            ->danger()
                            ->send();

                        return;
                    }

                    $vis = (bool) Arr::get($state, 'visualization', false);
                    $check = $this->buildServiceCheck('ServiceDeposit', $sum);
                    $this->call('RegisterCheck:ServiceDeposit', fn (CashalotApiClient $api) => $api->registerCheck($check, [
                        'auto_open_shift' => false,
                        'visualization' => $vis,
                    ]));
                }),

            Action::make('serviceIssue')->requiresConfirmation()
                ->label('Інкасація')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('warning')
                ->action(function (): void {
                    $state = $this->form->getState();
                    $sum = (float) (Arr::get($state, 'service_issue_sum') ?? 0);
                    if ($sum <= 0) {
                        Notification::make()
                            ->title('ПРРО: помилка')
                            ->body('Вкажіть суму інкасації')
                            ->danger()
                            ->send();

                        return;
                    }

                    $vis = (bool) Arr::get($state, 'visualization', false);
                    $check = $this->buildServiceCheck('ServiceIssue', $sum);
                    $this->call('RegisterCheck:ServiceIssue', fn (CashalotApiClient $api) => $api->registerCheck($check, [
                        'auto_open_shift' => false,
                        'visualization' => $vis,
                    ]));
                }),
        ];
    }

    private function cashalotSelected(): bool
    {
        return Prro::whereKey($this->data['prro_id'] ?? null)->where('provider', 'cashalot')->exists();
    }

    private function savedStatus(Prro $register): array
    {
        $saved = CashalotCommandLog::lastShiftState($register);
        if (! $saved || ($saved->request_payload['test'] ?? null) !== (bool) $register->is_test) {
            return [];
        }
        $data = $saved->response_payload;
        $view = \App\Support\Presenters\PrroStatusPresenter::present(
            $data, $register->provider, $register->prro_number, (bool) $register->is_test
        );

        return [
            'title' => $saved->command === 'ShiftOpened' ? 'Остання дія: відкриття зміни' : 'Остання дія: закриття зміни',
            'hint' => 'Збережені дані. Поточний стан каси ще не підтверджено.',
            'color' => 'warning', 'rows' => [], 'details' => [], 'warnings' => [],
            'time' => $saved->created_at->timezone('Europe/Kyiv')->format('d.m.Y H:i:s'),
            'json' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        ] + $view;
    }

    public function refreshRegisterStatus(): void
    {
        $this->registerStatus = [];
        if (! empty($this->data['prro_id'])) {
            $this->call('TransactionsRegistrarState', fn (CashalotApiClient $api) => $api->stateWithShiftTimes());
        }
    }

    private function call(string $action, callable $runner, ?string $event = null): void
    {
        abort_unless(static::canAccess(), 403);
        $isStatus = $action === 'TransactionsRegistrarState';
        $state = $isStatus ? $this->data : $this->form->getState();
        $register = Prro::where('is_active', true)->findOrFail($state['prro_id']);
        if (in_array($action, ['Cleanup', 'DocumentInfoByLocalNum'], true)) {
            abort_unless($register->provider === 'cashalot', 403);
        }
        if (! $isStatus) {
            $this->last_action = $action;
        }
        $this->prro_number = $register->prro_number;
        $this->organization_name = $register->organization_name;
        try {
            if ($register->provider === 'checkbox') {
                $response = (new \App\Services\CheckboxApiClient($register))->command($action, $state);
            } else {
                $config = app(\App\Services\PrroConfigService::class)->getForCashalot($register);
                $api = new CashalotApiClient($config);
                $response = $runner($api);
            }
        } catch (\Throwable $e) {
            $response = ['ErrorCode' => 'EXCEPTION', 'ErrorMessage' => get_class($e) === \RuntimeException::class
                ? $e->getMessage() : 'Перевірте журнал команд та стан каси.'];
        }
        $response = CashalotCommandLog::sanitize($response);
        $json = json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($isStatus) {
            $this->registerStatus = \App\Support\Presenters\PrroStatusPresenter::present(
                $response, $register->provider, $register->prro_number, (bool) $register->is_test
            ) + ['time' => now('Europe/Kyiv')->format('d.m.Y H:i:s'), 'json' => $json];
            if ($event !== null) {
                CashalotCommandLog::recordShiftState($register, $event, $response);
            }
            if (empty($this->registerStatus['times'])) {
                $this->registerStatus['previous'] = $this->savedStatus($register);
            }

            return;
        }
        $this->last_response = $response;
        $this->data['last_response_json'] = $this->last_response_json = $json;
        $failed = strtolower($response['ErrorCode'] ?? 'ok') !== 'ok'
            || in_array($response['status'] ?? '', ['ERROR', 'CANCELLED'], true);
        if (in_array($action, ['OpenShift', 'CloseShift', 'RegisterZRep', 'Cleanup'], true)) {
            $confirmed = $register->provider === 'checkbox'
                ? ($response['status'] ?? '') === ($action === 'OpenShift' ? 'OPENED' : 'CLOSED')
                : strtolower($response['ErrorCode'] ?? '') === 'ok';
            $event = $confirmed && ($action === 'OpenShift' || $action === 'CloseShift'
                || ($action === 'Cleanup' && ! empty($response['WasOpen']))) ? $action : null;
            $this->call('TransactionsRegistrarState', fn (CashalotApiClient $api) => $api->stateWithShiftTimes(), $event);
        }
        Notification::make()->title($failed ? 'Помилка ПРРО' : 'Відповідь ПРРО')
            ->body($response['ErrorMessage'] ?? $response['status'] ?? $action)
            ->color($failed ? 'danger' : 'success')->send();
    }

    /**
     * Build Cashalot RegisterCheck payload for service cash operations.
     *
     * @return array<string, mixed>
     */
    private function buildServiceCheck(string $docSubType, float $sum): array
    {
        $sum = round(max(0, $sum), 2);

        return [
            'CHECKHEAD' => [
                'DOCTYPE' => 'SaleGoods',
                'DOCSUBTYPE' => $docSubType,
                'TESTING' => false,
                'COMMENT' => $docSubType === 'ServiceDeposit'
                    ? 'Службове внесення (адмінка)'
                    : 'Інкасація (адмінка)',
            ],
            'CHECKTOTAL' => [
                'SUM' => $sum,
            ],
        ];
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.groups.settings');
    }
}
