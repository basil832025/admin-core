@if ($audit)
    <div class="space-y-3 text-sm">
        <p>Зміна <strong>{{ $audit['WasOpen'] ? 'відкрита' : 'закрита' }}</strong> · Офлайн-документів у черзі: 0</p>
        @if ($audit['Documents'])
            <p>Наступний номер у модулі: <strong>{{ $audit['Before'] }}</strong> · На сервері: <strong>{{ $audit['ServerNext'] }}</strong></p>
            <table class="w-full text-left">
                <thead><tr><th>№</th><th>Операція</th><th>Фіскальний №</th></tr></thead>
                <tbody>
                    @foreach ($audit['Documents'] as $number => $document)
                        <tr>
                            <td class="py-1">{{ $number }}</td>
                            <td>{{ ['ZRep' => 'Z-звіт', 'OpenShift' => 'Відкриття зміни', 'CloseShift' => 'Закриття зміни'][$document['Type']] }}</td>
                            <td>{{ $document['Fiscal'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p>Серед цих документів продажів немає.</p>
        @else
            <p>Розбіжності не виявлено. Наступний номер: {{ $audit['Before'] }}. Якщо очищення не потрібне, скасуйте дію.</p>
        @endif
        <p><strong>Cleanup видалить локальні дані каси.</strong> Зупиніть роботу на всіх пристроях і звірте чеки.</p>
        @if ($audit['WasOpen'])
            <p class="font-semibold text-danger-600">Зміна закриється автоматично. Cashalot може сформувати Z-звіт.</p>
        @endif
    </div>
@endif
