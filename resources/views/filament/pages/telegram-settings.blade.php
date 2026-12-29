<x-filament-panels::page>
    <form wire:submit="perform('save')" class="space-y-6">
        <x-filament::section heading="Як підключити групу">
            <p>Введіть токен і перевірте бота. Додайте його до групи та надішліть у потрібну тему команду <strong>{{ $command }}</strong></p>
            <p>Натисніть «Знайти групу» або додайте її вручну, якщо бот використовує webhook. Збережіть налаштування перед тестом.</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <x-filament::button type="button" color="gray" wire:click="perform('verify')">Перевірити бота</x-filament::button>
                <x-filament::button type="button" color="gray" wire:click="perform('find')">Знайти групу</x-filament::button>
            </div>
        </x-filament::section>
        {{ $this->form }}
        <div class="flex flex-wrap gap-3">
            <x-filament::button type="submit">Зберегти</x-filament::button>
            <x-filament::button type="button" color="gray" wire:click="perform('test')" wire:confirm="Надіслати тестове повідомлення до всіх збережених груп?">Надіслати тест</x-filament::button>
        </div>
    </form>
    <x-filament::section heading="Журнал останніх 30 відправлень">
        @forelse (app(\App\Services\TelegramBot::class)->history() as $entry)
            <p class="text-sm">{{ $entry }}</p>
        @empty
            Повідомлень ще немає.
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
