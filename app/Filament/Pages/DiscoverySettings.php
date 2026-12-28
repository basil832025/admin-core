<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Models\Shop\Product;
use App\Models\Shop\ProductCategory;
use App\Services\Discovery;
use Filament\Forms\Components\{DateTimePicker,FileUpload,Hidden,Placeholder,Repeater,Section,Select,Textarea,TextInput,Toggle};
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class DiscoverySettings extends Page
{
    protected static string $view = 'filament.pages.discovery-settings';
    protected static ?string $title = 'Discovery';
    protected static ?string $navigationIcon = 'heroicon-o-gift';
    public array $data = [];

    public static function getNavigationGroup(): ?string
    {
        return GeneralSettings::getNavigationGroup();
    }

    public static function canAccess(): bool
    {
        return Discovery::enabled()
            && auth('admin')->user()?->can('page_DiscoverySettings');
    }

    public function mount(): void
    {
        $this->form->fill(Discovery::settings());
    }

    private function exclusions(string $key, string $label, string $model): Select
    {
        $query = fn () => $model === Product::class ? Product::query()->mainProduct() : $model::query();
        return Select::make($key)->label($label)->multiple()->searchable()
            ->getSearchResultsUsing(fn (string $search) => $query()->where('title', 'like', "%{$search}%")
                ->limit(40)->get()->pluck('title', 'id')->all())
            ->getOptionLabelsUsing(fn (array $values) => $query()->whereKey($values)->get()->pluck('title', 'id')->all());
    }

    public function form(Form $form): Form
    {
        $photo = fn ($key, $label) => FileUpload::make($key)->label($label)->disk('public')
            ->directory('uploads/discovery')->visibility('public')->image()
            ->acceptedFileTypes(['image/png','image/jpeg','image/webp','image/avif'])->maxSize(8192);
        $volumes = array_filter(array_map('intval', explode(',', config('services.callcenter.order_menu_unit_options.ml', '3,5,10,15,20,30'))));
        return $form->statePath('data')->schema([
            Section::make('Конструктор')->columns(3)->schema([
                Toggle::make('active')->label('Увімкнено'),
                Toggle::make('duplicates')->label('Дозволити повтори'),
                Toggle::make('stack')->label('Суміщати з промокодами й акціями'),
                TextInput::make('size')->label('Кількість ароматів')->integer()->minValue(1)->maxValue(20)->required(),
                Select::make('volume')->label('Об’єм, мл')->options(array_combine($volumes, $volumes))->required(),
                TextInput::make('discount')->label('Знижка, %')->numeric()->minValue(0)->maxValue(100)->step(0.01)->required(),
                DateTimePicker::make('start')->label('Початок дії'),
                DateTimePicker::make('end')->label('Завершення дії')->rules(fn ($get) => filled($get('start')) ? ['after_or_equal:data.start'] : []),
                $this->exclusions('products', 'Виключити аромати', Product::class)->columnSpanFull(),
                $this->exclusions('brands', 'Виключити бренди', ProductCategory::class)->columnSpanFull(),
            ]),
            Section::make('Пакування')->columns(2)->schema([
                Toggle::make('required')->label('Обов’язковий вибір коробки'),
                Toggle::make('discount_box')->label('Застосувати знижку до коробки'),
                Repeater::make('boxes')->label('Коробки в порядку показу')->columnSpanFull()
                    ->addActionLabel('Додати коробку')->collapsible()->itemLabel(fn ($state) => $state['name'] ?? null)
                    ->columns(2)->schema([
                        Hidden::make('preset'),
                        TextInput::make('name')->label('Назва')->required()->distinct()->maxLength(80),
                        TextInput::make('price')->label('Ціна, грн')->numeric()->step(0.01)->minValue(0)->maxValue(999999)->required(),
                        Toggle::make('active')->label('Активна')->default(true),
                        Toggle::make('default')->label('Обрати за замовчуванням')->default(false),
                        Placeholder::make('preview')->label('Початкове фото')->content(function ($get) {
                            $id = $get('preset');
                            return in_array($id, ['standard','premium'], true)
                                ? new HtmlString('<img width="140" src="'.e(asset("vendor/frontend-sevia/images/discovery-$id.png")).'">') : '';
                        })->visible(fn ($get) => $get('preset') && ! $get('image')),
                        $photo('image', 'Основне фото')->required(fn ($get) => ! $get('preset')),
                        $photo('gallery', 'Галерея')->multiple()->reorderable()->columnSpanFull(),
                        ...array_map(fn ($lang) => Textarea::make("description.$lang")->label('Опис '.strtoupper($lang))->rows(2), ['uk','ru','en']),
                        Repeater::make('colors')->label('Кольори')->columnSpanFull()->columns(2)->defaultItems(0)
                            ->addActionLabel('Додати колір')->schema([
                                TextInput::make('name')->label('Колір')->required()->distinct()->maxLength(60),
                                $photo('image', 'Фото кольору'),
                            ]),
                    ]),
            ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $state = $this->form->getState();
        if ($state['required'] && ! collect($state['boxes'])->contains('active', true)) {
            throw ValidationException::withMessages(['data.boxes' => 'Увімкніть хоча б одну коробку.']);
        }
        if (collect($state['boxes'])->where('active', true)->where('default', true)->count() > 1) {
            throw ValidationException::withMessages(['data.boxes' => 'Можна обрати лише одну коробку за замовчуванням.']);
        }
        Setting::putAdmin('discovery', $state);
        Notification::make()->success()->title('Налаштування Discovery збережено')->send();
    }
}
