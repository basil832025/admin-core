<x-filament::page>
    <div wire:init="refreshRegisterStatus">
        <div wire:loading wire:target="refreshRegisterStatus,data.prro_id" class="mb-3 text-sm" role="status">
            Перевіряємо стан каси та час зміни…
        </div>
        {{ $this->form }}
    </div>
</x-filament::page>
