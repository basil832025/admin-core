<?php

namespace App\Filament\Resources\Shop;

use App\Filament\Resources\Shop\PrroResource\Pages;
use App\Models\Shop\Prro;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PrroResource extends Resource
{
    protected static ?string $model = Prro::class;

    protected static ?string $navigationIcon = 'heroicon-o-key';

    protected static ?string $navigationLabel = 'ПРРО';

    protected static ?string $modelLabel = 'ПРРО';

    protected static ?string $pluralModelLabel = 'ПРРО';

    protected static ?string $navigationGroup = null;

    protected static ?int $navigationSort = 96;

    protected static function canAccessModule(): bool
    {
        $user = Filament::auth()->user();

        if (! $user) {
            return false;
        }

        return (method_exists($user, 'hasRole') && $user->hasRole(config('shield.super_admin.name', 'super_admin')))
            || $user->can('view_any_shop::prro');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccessModule();
    }

    public static function canViewAny(): bool
    {
        return static::canAccessModule();
    }

    public static function canCreate(): bool
    {
        return \App\Models\Shop\CashalotLog::allowed('create_shop::prro');
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return \App\Models\Shop\CashalotLog::allowed('update_shop::prro');
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return \App\Models\Shop\CashalotLog::allowed('delete_shop::prro')
            && ! $record->use_for_liqpay && ! \App\Models\Shop\CashalotLog::where('prro_id', $record->id)->exists();
    }

    private static function checkboxSecret(string $field, string $label): Forms\Components\TextInput
    {
        $shown = fn ($livewire): bool => $livewire instanceof Pages\EditPrro
            && ($livewire->visibleSecrets[$field] ?? false);

        return Forms\Components\TextInput::make($field)->label($label)
            ->visible(fn (Forms\Get $get) => $get('provider') === 'checkbox')
            ->required(fn (?Prro $record) => ! $record)
            ->autocomplete('new-password')
            ->placeholder(fn (?Prro $record) => filled($record?->getRawOriginal($field)) ? '********' : null)
            ->password(fn ($livewire) => ! $shown($livewire))
            ->revealable(fn (?Prro $record) => ! $record)
            ->dehydrated(fn ($state, ?Prro $record) => filled($state)
                && (! $record || (string) $state !== $record->{$field}))
            ->suffixAction(Forms\Components\Actions\Action::make('toggle_' . $field)
                ->visible(fn (?Prro $record) => $record && static::canEdit($record))
                ->icon(fn ($livewire) => $shown($livewire) ? 'heroicon-o-eye-slash' : 'heroicon-o-eye')
                ->label(fn ($livewire) => $shown($livewire) ? 'Приховати' : 'Показати')
                ->action(function ($livewire, Prro $record, Forms\Get $get, Forms\Set $set) use ($field, $shown) {
                    abort_unless($livewire instanceof Pages\EditPrro && $record->provider === 'checkbox'
                        && static::canEdit($record), 403);

                    $reveal = ! $shown($livewire);
                    $livewire->visibleSecrets[$field] = $reveal;
                    if ($reveal && blank($get($field))) {
                        $set($field, $record->{$field});
                    } elseif (! $reveal && $get($field) === $record->{$field}) {
                        $set($field, null);
                    }
                }));
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Данные ПРРО')
                ->columns(2)
                ->schema([
                    Forms\Components\Select::make('provider')->label('Сервіс ПРРО')
                        ->options(['cashalot' => 'Cashalot', 'checkbox' => 'Checkbox'])
                        ->default('cashalot')->required()->live()->disabledOn('edit')
                        ->afterStateUpdated(fn ($state, Forms\Set $set) => $set('is_test', $state === 'checkbox')),
                    Forms\Components\Toggle::make('is_test')->label('Тестовий ПРРО')->default(fn (Forms\Get $get) => $get('provider') === 'checkbox')
                        ->helperText('Для Checkbox режим має збігатися з реальною касою.'),
                    static::checkboxSecret('checkbox_license', 'Ліцензійний ключ Checkbox'),
                    static::checkboxSecret('checkbox_pin', 'PIN касира'),
                    Forms\Components\TextInput::make('checkbox_tax')->label('Код податку Checkbox')->integer()->minValue(0)->maxValue(65535)
                        ->visible(fn (Forms\Get $get) => $get('provider') === 'checkbox'),
                    Forms\Components\Toggle::make('checkbox_sms')->label('Надіслати SMS через Checkbox')
                        ->visible(fn (Forms\Get $get) => $get('provider') === 'checkbox'),
                    Forms\Components\DatePicker::make('registered_at')
                        ->label('Дата регистрации')
                        ->default(now()->toDateString())
                        ->required(),

                    Forms\Components\DatePicker::make('certificate_expires_at')
                        ->visible(fn (Forms\Get $get) => $get('provider') === 'cashalot')
                        ->label('Дата окончания сертификата')
                        ->nullable(),

                    Forms\Components\TextInput::make('organization_name')
                        ->label('Название организации')
                        ->required()
                        ->maxLength(255),

                    Forms\Components\TextInput::make('prro_number')
                        ->label('Номер ПРРО')
                        ->required()
                        ->maxLength(255),

                    Forms\Components\TextInput::make('key_password')
                        ->visible(fn (Forms\Get $get) => $get('provider') === 'cashalot')
                        ->label('Пароль ключа')
                        ->password()
                        ->autocomplete('new-password')->required(fn (?Prro $record) => ! $record)->dehydrated(fn ($state) => filled($state))
                        ->maxLength(255),

                    Forms\Components\FileUpload::make('certificate_path')
                        ->visible(fn (Forms\Get $get) => $get('provider') === 'cashalot')
                        ->label('Сертификат')
                        ->disk('local')
                        ->directory('prro/certificates')
                        ->visibility('private')
                        ->helperText('Загрузите файл сертификата .CRT, .CER или .PEM (PEM и DER определяются автоматически)')
                        ->required(fn (?Prro $record): bool => $record === null),

                    Forms\Components\FileUpload::make('key_path')
                        ->visible(fn (Forms\Get $get) => $get('provider') === 'cashalot')
                        ->label('Ключ')
                        ->disk('local')
                        ->storeFiles(false)->maxSize(32)
                        ->visibility('private')
                        ->helperText('Загрузите файл ключа .ZS2 или .JKS')
                        ->required(fn (?Prro $record): bool => $record === null),

                    Forms\Components\Toggle::make('use_for_liqpay')
                        ->label('Автоматична фіскалізація на сайті')
                        ->helperText('Может быть включено только у одной записи')
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set): void {
                            if ($state) {
                                $set('is_active', true);
                            }
                        }),

                    Forms\Components\Toggle::make('is_active')
                        ->label('Активность')
                        ->default(true)
                        ->required(),
                ]),

        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('provider')->label('Сервіс')->badge(),
                Tables\Columns\IconColumn::make('is_test')->label('Тест')->boolean(),
                Tables\Columns\TextColumn::make('registered_at')
                    ->label('Дата регистрации')
                    ->date('d.m.Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('certificate_expires_at')
                    ->label('Сертификат до')
                    ->date('d.m.Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('organization_name')
                    ->label('Организация')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('prro_number')
                    ->label('Номер ПРРО')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\IconColumn::make('use_for_liqpay')
                    ->label('Для сайту')
                    ->boolean(),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Активность')
                    ->boolean(),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Обновлено')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->actions([
                Tables\Actions\Action::make('testConnection')->label('Перевірити касу')
                    ->visible(fn () => \App\Models\Shop\CashalotLog::allowed('page_CashalotShiftControl'))
                    ->action(function (Prro $record) {
                        try {
                            $result = $record->provider === 'checkbox'
                                ? (new \App\Services\CheckboxApiClient($record))->command('TransactionsRegistrarState')
                                : (new \App\Services\CashalotApiClient(app(\App\Services\PrroConfigService::class)
                                    ->getForCashalot($record)))->transactionsRegistrarState();
                            $ok = strtolower($result['ErrorCode'] ?? 'ok') === 'ok';
                            \Filament\Notifications\Notification::make()->title($ok ? 'З’єднання встановлено' : 'Помилка ПРРО')
                                ->body(json_encode(array_intersect_key($result, array_flip(['cashier', 'signature', 'online',
                                    'status', 'ErrorCode', 'ShiftId', 'NumFiscal'])), JSON_UNESCAPED_UNICODE))
                                ->color($ok ? 'success' : 'danger')->send();
                        } catch (\Throwable) {
                            \Filament\Notifications\Notification::make()->danger()->title('Перевірте номер, режим каси й журнал команд')->send();
                        }
                    }),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPrros::route('/'),
            'create' => Pages\CreatePrro::route('/create'),
            'edit' => Pages\EditPrro::route('/{record}/edit'),
        ];
    }

    public static function prepareFormData(array $data, ?Prro $record = null): array
    {
        if (! empty($data['use_for_liqpay'])) {
            $data['is_active'] = true;
        }
        if (($record?->provider ?? $data['provider'] ?? '') === 'checkbox') {
            return $data;
        }
        static::validateCertificateFilePath($data['certificate_path'] ?? $record?->certificate_path);

        $data['certificate_base64'] = static::resolveCertificateBase64ForPath(
            $data['certificate_path'] ?? null,
            $record?->certificate_path,
            $record?->certificate_base64,
        );

        $file = $data['key_path'] ?? null;
        unset($data['key_path']);
        if ($file instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile) {
            static::validateKeyFilePath($file->getClientOriginalName());
            $content = $file->get();
            if (! is_string($content) || $content === '') {
                throw ValidationException::withMessages(['data.key_path' => 'Невірний файл ключа']);
            }
            $data['protected_key'] = base64_encode($content);
            $data['key_base64'] = null;
            $data['key_path'] = null;
        } elseif (! $record) {
            throw ValidationException::withMessages(['data.key_path' => 'Завантажте файл ключа']);
        }
        if ($record && blank($data['key_password'] ?? null)) {
            unset($data['key_password']);
        }
        if (filled($data['key_password'] ?? null)) {
            $data['protected_password'] = $data['key_password'];
            $data['key_password'] = null;
        }

        return $data;
    }

    protected static function validateKeyFilePath(?string $path): void
    {
        if (! $path) {
            return;
        }

        Validator::make(
            ['key_path' => $path],
            ['key_path' => ['regex:/\.(zs2|jks)$/i']],
            ['key_path.regex' => 'Файл ключа должен быть формата .ZS2 или .JKS']
        )->validate();
    }

    protected static function validateCertificateFilePath(?string $path): void
    {
        if (! $path) {
            return;
        }

        Validator::make(
            ['certificate_path' => $path],
            ['certificate_path' => ['regex:/\.(crt|cer|pem)$/i']],
            ['certificate_path.regex' => 'Файл сертификата должен быть формата .CRT, .CER или .PEM']
        )->validate();
    }

    protected static function resolveCertificateBase64ForPath(?string $newPath, ?string $oldPath, ?string $oldBase64): ?string
    {
        $path = $newPath ?: $oldPath;
        if (! $path) {
            return $oldBase64;
        }

        if ($oldPath === $path && ! empty($oldBase64)) {
            return $oldBase64;
        }

        if (! Storage::disk('local')->exists($path)) {
            return $oldBase64;
        }

        $rawContent = Storage::disk('local')->get($path);

        return base64_encode(static::normalizeCertificateContent($rawContent));
    }

    protected static function normalizeCertificateContent(string $content): string
    {
        if (! str_contains($content, '-----BEGIN CERTIFICATE-----')) {
            return $content;
        }

        if (! preg_match('/-----BEGIN CERTIFICATE-----\s*(.*?)\s*-----END CERTIFICATE-----/s', $content, $matches)) {
            throw ValidationException::withMessages([
                'certificate_path' => 'Не удалось прочитать PEM-сертификат. Проверьте формат файла.',
            ]);
        }

        $pemBody = preg_replace('/\s+/', '', $matches[1]);
        $decoded = base64_decode($pemBody, true);

        if ($decoded === false || $decoded === '') {
            throw ValidationException::withMessages([
                'certificate_path' => 'Не удалось декодировать PEM-сертификат. Загрузите корректный .CER/.CRT/.PEM файл.',
            ]);
        }

        return $decoded;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.groups.settings');
    }
}
