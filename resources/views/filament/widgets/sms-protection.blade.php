<x-filament-widgets::widget>
    <x-filament::section collapsible>
        <x-slot name="heading">Захист SMS · сьогодні, {{ $start->format('d.m.Y') }}</x-slot>
        <div wire:poll.60s.visible style="font-variant-numeric:tabular-nums">
            <style>
                .sms-metrics,.sms-detail{display:grid;gap:1.25rem}
                .sms-metrics{grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:1.25rem}
                .sms-metrics strong{display:block;font-size:1.55rem;line-height:1.5}
                .sms-detail{grid-template-columns:minmax(0,2fr) minmax(210px,1fr)}
                .sms-detail h3{font-weight:600;font-size:.9rem;margin-bottom:.6rem}
                .sms-hour{display:flex;flex-direction:column;justify-content:end;align-items:center;gap:4px;min-width:0;font-size:10px}
                .sms-hour i{display:block;width:76%;border-radius:3px 3px 0 0}
                .sms-hour:hover i,.sms-hour:focus i{outline:2px solid currentColor}
                .sms-note{font-size:.78rem;opacity:.78}
                @media(max-width:760px){.sms-detail{grid-template-columns:minmax(0,1fr)}}
            </style>
            <div class="sms-metrics">
                <div><span class="sms-note">Заблоковано спроб</span><strong style="color:#e05247">{{ number_format($total, 0, ',', ' ') }}</strong></div>
                <div><span class="sms-note">Унікальні IP блокувань</span><strong>{{ $ips }}</strong></div>
                <div>
                    <span class="sms-note">Потенційна економія</span>
                    <strong>≈ {{ number_format($total * $price, 2, ',', ' ') }} грн</strong>
                    <div class="sms-note">{{ $total }} × {{ $price }} грн за SMS</div>
                </div>
            </div>
            <div class="sms-detail">
                <div>
                    <h3>Блокування за годинами · Київ</h3>
                    <div style="overflow-x:auto">
                        <div style="display:grid;grid-template-columns:repeat(24,1fr);min-width:510px;height:134px">
                            @foreach ($hours as $hour => $count)
                                @php($label = sprintf('%02d:00 · %d', $hour, $count))
                                <div class="sms-hour" tabindex="0" title="{{ $label }}" aria-label="{{ $label }}">
                                    <span>{{ $count ?: '' }}</span>
                                    <i style="height:{{ $count ? max(4, round(85 * $count / max($hours))) : 2 }}px;background:{{ $count ? '#e05247' : '#94a3b8' }}"></i>
                                    <span>{{ sprintf('%02d', $hour) }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
                <div>
                    <h3>Номери з найбільшою кількістю блокувань</h3>
                    @forelse ($top as $item)
                        <div style="display:flex;justify-content:space-between;padding:3px 0;font-size:.875rem">
                            <span>{{ $item->normalized_phone }}</span><b>{{ $item->total }}</b>
                        </div>
                    @empty
                        <p class="sms-note">Сьогодні блокувань ще не було.</p>
                    @endforelse
                </div>
            </div>
            <p class="sms-note" style="margin-top:1rem">За записами журналу без фільтрів таблиці. Під час сплесків частина спроб не записується. Оцінка передбачає одну SMS на спробу.</p>
            @unless ($directory)
                <p class="sms-note">Довідник IPtoASN не завантажено. Команда для сервера — <code>php artisan sms:update-ip-directory</code>.</p>
            @endunless
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
