@if ($report)
    @php
        $money = static fn ($value) => $value === null ? '—' : number_format($value / 100, 2, ',', ' ');
        $net = isset($report['sales'], $report['returns']) ? $report['sales'] - $report['returns'] : null;
    @endphp
    <div class="space-y-4 text-sm">
        <div>
            <strong>ПРРО {{ $report['number'] }} {{ $report['test'] ? '· Тестова каса' : '' }}</strong>
            <p>Станом на {{ $report['time'] }} (Київ) · Без закриття зміни</p>
            @if ($report['opened'])
                <p>Відкрито {{ $report['opened'] }}</p>
            @endif
        </div>
        @if (isset($report['sales']) || isset($report['returns']))
            <table class="w-full text-left tabular-nums">
                <thead class="text-gray-500">
                    <tr><th>Операція</th><th class="text-right">Чеків</th><th class="text-right">Сума, грн</th></tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach (['sales' => 'Продажі', 'returns' => 'Повернення'] as $key => $label)
                        <tr><td class="py-2">{{ $label }}</td><td class="text-right">{{ $report[$key.'Count'] ?? '—' }}</td><td class="text-right">{{ $money($report[$key]) }}</td></tr>
                    @endforeach
                    <tr class="font-semibold"><td colspan="2" class="py-2">Продажі мінус повернення</td><td class="text-right">{{ $money($net) }}</td></tr>
                </tbody>
            </table>
            @if ($report['payments'])
                <table class="w-full text-left tabular-nums">
                    <thead class="text-gray-500">
                        <tr><th>Оплата, грн</th><th class="text-right">Продажі</th><th class="text-right">Повернення</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($report['payments'] as $row)
                            <tr><td class="py-1">{{ $row['label'] }}</td><td class="text-right">{{ $money($row['sales']) }}</td><td class="text-right">{{ $money($row['returns']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <p>Службове внесення: {{ $money($report['in']) }} грн · Видача: {{ $money($report['out']) }} грн</p>
        @endif
        @if ($report['text'])
            <details @if (! isset($report['sales'], $report['returns'])) open @endif>
                <summary class="cursor-pointer font-medium">Оригінал X-звіту Cashalot</summary>
                <pre class="mt-2 overflow-x-auto text-xs">{{ $report['text'] }}</pre>
            </details>
        @endif
    </div>
@endif
