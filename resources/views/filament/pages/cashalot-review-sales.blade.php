@if ($sales)
    <div class="space-y-3 text-sm">
        <strong>ПРРО {{ $sales[0]['register'] }} · {{ count($sales) }} чеків · {{ number_format(array_sum(array_column($sales, 'sum')), 2, ',', ' ') }} грн</strong>
        <div class="max-h-64 overflow-auto">
            <table class="w-full text-left">
                <thead><tr><th>Перша спроба</th><th>Замовлення</th><th>Оплата</th><th>Сума, грн</th></tr></thead>
                <tbody>
                    @foreach ($sales as $sale)
                        <tr><td class="py-1">{{ $sale['date'] }}</td><td>№{{ $sale['order'] }}</td><td>{{ $sale['payment'] }}</td><td>{{ $sale['sum'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p>Перевірте відкриту зміну. Будуть відправлені збережені чеки без повторного списання коштів. Після реєстрації можливе сповіщення клієнта.</p>
        <p>Залиште сторінку відкритою. Чеки обробляються по одному до першої помилки. Перевірка дублів у журналі не замінює звірку з ДПС.</p>
    </div>
@endif
