{{-- Archivo adjunto: el nombre lo abre en otra pestaña y al lado va "Descargar".
     Si el navegador no lo puede mostrar (HEIC, por ejemplo), el nombre lo descarga.
     Uso: <x-attachment :nombre="$file->original_name" :ver="route(...)" :descargar="route(...)" />
     En las listas que arma Alpine se usa auditorias/partials/attachment-alpine (mismo diseño). --}}
@props(['nombre', 'ver', 'descargar'])

@php $puedeVer = \App\Support\FilePreview::canPreview($nombre); @endphp

<span {{ $attributes->class('inline-flex max-w-full items-stretch rounded-lg border border-gray-200 bg-white text-sm') }}>
    <a href="{{ $puedeVer ? $ver : $descargar }}" @if($puedeVer) target="_blank" rel="noopener" @endif title="{{ $nombre }}"
       class="inline-flex min-w-0 items-center gap-1.5 px-3 py-2 font-semibold text-brand hover:bg-gray-50">
        <x-icon name="document" class="h-4 w-4 shrink-0" /><span class="min-w-0 break-words">{{ $nombre }}</span>
    </a>
    @if($puedeVer)
        <a href="{{ $descargar }}" class="flex items-center border-l border-gray-200 px-3 py-2 text-gray-600 hover:bg-gray-50">Descargar</a>
    @endif
</span>
