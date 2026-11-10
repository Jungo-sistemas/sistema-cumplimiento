{{-- Menú lateral del módulo Cascadeo (lo incluye el layout vigia vía App\Support\ModuleRegistry). $mobile: menú del celular --}}
@php
    $user  = auth()->user();
    $link  = fn (bool $active) => 'block rounded-md px-3 py-2 ' . ($active ? 'bg-gray-100 font-semibold text-[#1A428A]' : 'text-gray-700 hover:bg-gray-50');
    $close = ($mobile ?? false) ? '@click="mobileMenuOpen = false"' : '';
@endphp

<a href="{{ route('cascadeo.index') }}" {!! $close !!}
   class="{{ $link(request()->routeIs('cascadeo.*') && ! request()->routeIs('cascadeo.capture.*', 'cascadeo.summary')) }}">Cascadeo de objetivos</a>
<a href="{{ route('cascadeo.summary') }}" {!! $close !!}
   class="{{ $link(request()->routeIs('cascadeo.summary')) }}">Resumen del Cascadeo</a>
@if($user?->canManageCascadeo())
    <a href="{{ route('cascadeo.capture.index') }}" {!! $close !!}
       class="{{ $link(request()->routeIs('cascadeo.capture.*')) }}">Captura de objetivos</a>
@endif
