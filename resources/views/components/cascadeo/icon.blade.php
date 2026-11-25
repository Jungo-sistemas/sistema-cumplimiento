{{-- Íconos del Cascadeo como SVG en línea (el prototipo usaba Iconify desde CDN). --}}
@props(['name', 'class' => 'h-4 w-4'])

<svg {{ $attributes->merge(['class' => $class]) }} xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"
     stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($name)
        @case('plus')
            <path d="M12 5v14M5 12h14"/>
            @break
        @case('minus')
            <path d="M5 12h14"/>
            @break
        @case('check')
            <circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.5 2.5L16 9.5"/>
            @break
        @case('warning')
            <path d="M12 3.5l9 16H3l9-16z"/><path d="M12 10v4M12 17h.01"/>
            @break
        @case('x')
            <circle cx="12" cy="12" r="9"/><path d="M9 9l6 6M15 9l-6 6"/>
            @break
        @case('dash')
            <circle cx="12" cy="12" r="9"/><path d="M8.5 12h7"/>
            @break
        @case('info')
            <circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>
            @break
        @case('gauge')
            <path d="M4 16a8 8 0 1 1 16 0"/><path d="M12 16l4-5"/>
            @break
        @case('lightning')
            <path d="M13 3L5 13h6l-1 8 8-10h-6l1-8z"/>
            @break
        @case('calendar')
            <rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 10h16"/>
            @break
        @case('arrow-left')
            <path d="M19 12H5M11 6l-6 6 6 6"/>
            @break
        @case('tree')
            <rect x="9" y="3" width="6" height="5" rx="1"/><rect x="3" y="16" width="6" height="5" rx="1"/><rect x="15" y="16" width="6" height="5" rx="1"/><path d="M12 8v4M6 16v-4h12v4"/>
            @break
        @case('filter')
            <path d="M4 5h16l-6 7.5V19l-4 1.5v-8L4 5z"/>
            @break
    @endswitch
</svg>
