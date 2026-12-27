<div class="catalog-category-node" wire:key="catalog-category-{{ $node->id }}"
     x-data="{ dragging: false, expanded: true }"
     @if($duxiTree)
         x-sortable-item="{{ $node->id }}"
     @else
     draggable="true" @dragstart="event.dataTransfer.setData('category', '{{ $node->id }}'); dragging = true" @dragend="dragging = false"
     @dragover.prevent @drop.prevent="let id = event.dataTransfer.getData('category'); if (id && id !== '{{ $node->id }}') $wire.moveCategory(parseInt(id), {{ $node->id }}, event.shiftKey)"
     @endif>
    <div class="catalog-manager-category {{ $category === $node->id ? 'is-selected' : '' }}">
        @if($sortGroups)
            <span x-sortable-handle title="Перетягніть, щоб змінити порядок груп" style="cursor:grab;touch-action:none;user-select:none;color:#64748b;padding:4px">
                <svg width="16" height="20" viewBox="0 0 16 20" fill="currentColor" aria-hidden="true">
                    <circle cx="5" cy="4" r="1.6"/><circle cx="11" cy="4" r="1.6"/>
                    <circle cx="5" cy="10" r="1.6"/><circle cx="11" cy="10" r="1.6"/>
                    <circle cx="5" cy="16" r="1.6"/><circle cx="11" cy="16" r="1.6"/>
                </svg>
            </span>
        @endif
        @if($node->children->isNotEmpty())
            <button type="button" class="catalog-manager-chevron" x-on:click.stop="expanded = !expanded"
                    :aria-expanded="expanded.toString()" aria-controls="catalog-children-{{ $node->id }}"
                    aria-label="Розгорнути або згорнути підкатегорії: {{ $node->name }}">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                     :style="expanded ? 'transform:rotate(90deg)' : 'transform:rotate(0deg)'" aria-hidden="true">
                    <path d="m9 5 7 7-7 7" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
            </button>
        @elseif(!$sortGroups)
            <span class="catalog-manager-chevron-spacer" aria-hidden="true"></span>
        @endif
        <button type="button" class="catalog-manager-category-select" wire:click="selectCategory({{ $node->id }})">
            <span class="catalog-manager-category-label">
                <x-product-category-icon :icon="$node->catalog_icon" :color="$node->catalog_icon_color" class="catalog-manager-category-icon" aria-hidden="true" />
                <span class="catalog-manager-category-name">{{ $node->name }}</span>
            </span>
            <span class="catalog-manager-count">{{ $node->products_count }}</span>
        </button>
    </div>
    @if($node->children->isNotEmpty())
        <div class="catalog-manager-children" id="catalog-children-{{ $node->id }}" x-show="expanded"
             @if($duxiTree) x-sortable x-on:end.stop="if ($event.oldIndex !== $event.newIndex) $wire.reorderCategories($event.target.sortable.toArray())" @endif>
            @foreach($node->children as $child)
                @include('filament.clusters.products.pages.partials.catalog-category-node', ['node' => $child, 'depth' => $depth + 1])
            @endforeach
        </div>
    @endif
</div>
