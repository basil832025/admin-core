<?php

namespace App\Filament\Pages;

use App\Services\TelegramBot;
use Filament\Forms\Components\{CheckboxList, Repeater, Section, Textarea, TextInput, Toggle};
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Throwable;

class TelegramSettings extends Page
{
    protected static string $view = 'filament.pages.telegram-settings';
    protected static ?string $title = 'Telegram';
    protected static ?string $navigationIcon = 'heroicon-o-paper-airplane';
    public array $data = [];
    #[Locked] public string $bot = '';
    #[Locked] public string $command = '';

    public static function getNavigationGroup(): ?string
    {
        return GeneralSettings::getNavigationGroup();
    }

    public static function canAccess(): bool
    {
        return config('telegram.enabled') && GeneralSettings::canAccess();
    }

    public function mount(TelegramBot $service): void
    {
        $state = $service->settings();
        unset($state['token']);
        $this->bot = $state['username'];
        $this->command = '/connect_'.bin2hex(random_bytes(6));
        $this->form->fill($state);
    }

    public function form(Form $form): Form
    {
        return $form->statePath('data')->schema([
            Section::make('Підключення')->schema([
                Toggle::make('enabled')->label('Надсилати сповіщення про замовлення'),
                TextInput::make('token')->label('Токен бота від @BotFather')->password()->autocomplete('new-password')
                    ->placeholder(fn () => $this->bot ?: '123456789:…')
                    ->helperText('Після збереження токен приховано. Залиште поле порожнім, щоб не змінювати його.'),
            ]),
            Repeater::make('targets')->label('Групи Telegram')->addActionLabel('Додати групу вручну')
                ->columns(3)->maxItems(10)->schema([
                    TextInput::make('name')->label('Назва групи')->required()->maxLength(120),
                    TextInput::make('chat')->label('ID групи')->required()->regex('/^-[1-9]\d{0,18}$/D')->placeholder('-100…'),
                    TextInput::make('topic')->label('ID теми (за потреби)')->regex('/^[1-9]\d{0,9}$/D'),
                    CheckboxList::make('events')->label('Події')->options(TelegramBot::EVENTS)
                        ->default(['new','paid','cancel'])->required()->columns(2)->columnSpanFull(),
                ]),
            Textarea::make('template')->label('Шаблон повідомлення')->required()->rows(6)->maxLength(1200)
                ->helperText('Поля: {event}, {number}, {status}, {payment}, {items}, {total}, {url}. Додатково можна вказати {name} і {phone}, якщо всі учасники групи мають право бачити дані покупця.'),
        ]);
    }

    public function perform(string $action, TelegramBot $service): void
    {
        abort_unless(static::canAccess() && in_array($action, ['verify','find','save','test'], true), 403);
        $state = $action === 'save' ? $this->form->getState() : [];
        try {
            $stored = $service->settings();
            $token = trim((string) ($this->data['token'] ?? '')) ?: $stored['token'];
            if ($action === 'test') {
                if (! $stored['targets']) {
                    throw new \RuntimeException('Спочатку збережіть групу.');
                }
                $sent = 0;
                foreach ($stored['targets'] as $target) {
                    try {
                        $service->send($stored['token'], $target, '✅ Тестове повідомлення · '.config('app.name').' · '.config('project.name'), 'Тест');
                        $sent++;
                    } catch (\RuntimeException) {
                        // Show each result in the delivery history.
                    }
                }
                $count = count($stored['targets']);
                if ($sent !== $count) {
                    throw new \RuntimeException("Надіслано $sent із $count. Перевірте журнал.");
                }
                $message = "Тест надіслано у групи ($sent)";
            } elseif ($action === 'find') {
                $target = $service->findGroup($token, $this->command);
                $this->data['targets'][(string) Str::uuid()] = $target + ['events' => ['new','paid','cancel']];
                $this->command = '/connect_'.bin2hex(random_bytes(6));
                $message = 'Групу знайдено. Перевірте поля та збережіть.';
            } else {
                $this->bot = $action === 'save' && ! $state['enabled'] && $token === $stored['token']
                    ? $stored['username'] : $service->identity($token);
                $message = $this->bot;
                if ($action === 'save') {
                    $targets = collect($state['targets']);
                    if ($state['enabled'] && $targets->isEmpty()) {
                        throw new \RuntimeException('Додайте хоча б одну групу.');
                    }
                    if ($targets->unique(fn ($t) => $t['chat'].'/'.($t['topic'] ?? ''))->count() !== $targets->count()) {
                        throw new \RuntimeException('Група з такою темою вже додана.');
                    }
                    $state['username'] = $this->bot;
                    $state['token'] = $token;
                    $service->save($state);
                    $this->data['token'] = null;
                    $message = 'Налаштування Telegram збережено';
                }
            }
            Notification::make()->success()->title($message)->send();
        } catch (Throwable $e) {
            Notification::make()->danger()->title(get_class($e) === \RuntimeException::class
                ? $e->getMessage() : 'Помилка Telegram. Перевірте налаштування та доступ до приватного сховища.')->send();
        }
    }
}
