@if ($status)
    <x-filament::section>
        <div class="space-y-4 text-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <x-filament::badge :color="$status['color']" size="lg">{{ $status['title'] }}</x-filament::badge>
                    <strong>{{ $status['provider'] }} · ПРРО {{ $status['number'] }}</strong>
                    <x-filament::badge :color="$status['test'] ? 'warning' : 'gray'">
                        {{ $status['test'] ? 'Тестова каса' : 'Робоча каса' }}
                    </x-filament::badge>
                </div>
                <span class="text-xs text-gray-500 dark:text-gray-400">Перевірено {{ $status['time'] }} (Київ)</span>
            </div>
            @if (! empty($status['times']))
                <dl class="grid gap-3 sm:grid-cols-2">
                    @foreach ($status['times'] as $label => $value)
                        <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                            <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $label }} · Київ</dt>
                            <dd class="mt-1 text-lg font-semibold tabular-nums">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif
            @foreach ($status['warnings'] ?? [] as $warning)
                <p class="font-semibold text-danger-600 dark:text-danger-400">{{ $warning }}</p>
            @endforeach
            @if ($status['hint'])
                <p>{{ $status['hint'] }}</p>
            @endif
            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($status['rows'] as $key => $value)
                    <div @class(['col-span-full' => $key === 'Повідомлення каси'])>
                        <dt class="text-gray-500 dark:text-gray-400">{{ $key }}</dt>
                        <dd class="mt-1 font-semibold">{{ $value ?? 'Невідомо' }}</dd>
                    </div>
                @endforeach
            </dl>
            @if (! empty($status['previous']))
                <div class="text-sm">
                    <strong>{{ $status['previous']['title'] }} · запис від {{ $status['previous']['time'] }}</strong>
                    <p>Це архівні дані. Поточний стан каси не підтверджено.</p>
                    @foreach ($status['previous']['times'] ?? [] as $label => $value)
                        <p>{{ $label }}: {{ $value }}</p>
                    @endforeach
                </div>
            @endif
            @if ($status['details'])
                <details>
                    <summary class="cursor-pointer font-medium">Деталі зміни та каси</summary>
                    <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                        @foreach ($status['details'] as $key => $value)
                            @if ($value !== null)
                                <div><dt class="text-gray-500 dark:text-gray-400">{{ $key }}</dt><dd>{{ $value }}</dd></div>
                            @endif
                        @endforeach
                    </dl>
                </details>
            @endif
            <details>
                <summary class="cursor-pointer text-gray-500 dark:text-gray-400">Технічна відповідь (JSON)</summary>
                <pre class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap break-all text-xs">{{ $json }}</pre>
            </details>
        </div>
    </x-filament::section>
@endif
