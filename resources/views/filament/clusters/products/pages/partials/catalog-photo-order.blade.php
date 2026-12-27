<div>
    @if($products->isEmpty())
        <p>У цій групі немає власних товарів. Виберіть підгрупу з товарами.</p>
    @else
        <p style="margin-bottom:16px">
            {{ $products->count() > 1 ? 'Перетягніть фото на потрібне місце. Порядок зберігається автоматично для всієї групи.' : 'У групі лише один товар.' }}
            <span wire:loading wire:target="reorderProducts">Збереження…</span>
        </p>
        <div x-sortable x-on:end.stop="if ($event.oldIndex !== $event.newIndex) $wire.reorderProducts($event.target.sortable.toArray())"
             wire:loading.class="pointer-events-none" wire:target="reorderProducts"
             style="display:grid;grid-template-columns:repeat(auto-fill,minmax(155px,1fr));gap:14px">
            @foreach($products as $product)
                <div wire:key="photo-order-{{ $product->id }}" x-sortable-item="{{ $product->id }}" @if($products->count() > 1) x-sortable-handle @endif
                     style="position:relative;cursor:grab;user-select:none;touch-action:none;border:1px solid #cbd5e1;border-radius:14px;padding:10px">
                    <span style="position:absolute;top:6px;left:6px;background:#172554;color:white;padding:2px 8px;border-radius:12px;font-size:13px">{{ $loop->iteration }}</span>
                    <div style="display:grid;place-items:center;background:white;border-radius:8px;height:115px">
                        @if($product->main_image_url)
                            <img draggable="false" src="{{ $product->main_image_url }}" alt="" style="width:100%;height:115px;object-fit:contain">
                        @else
                            <span style="color:#64748b">Без фото</span>
                        @endif
                    </div>
                    <div style="font-weight:600;font-size:14px;margin-top:8px;overflow-wrap:anywhere">{{ $product->title }}</div>
                    <div style="font-size:13px">{{ $product->sku }} · {{ $product->price }} грн</div>
                </div>
            @endforeach
        </div>
    @endif
</div>
