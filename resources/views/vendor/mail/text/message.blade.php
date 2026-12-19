<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="config('app.url')">
            {{ in_array(config('project.name'), ['duxi', 'sevia'], true) ? 'Sevia' : config('app.name') }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            © {{ in_array((string) config('project.name', '3piroga'), ['duxi', 'sevia'], true) ? 'Sevia' : 'ТРИ ПИРОГИ' }}. Усі права захищені
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
