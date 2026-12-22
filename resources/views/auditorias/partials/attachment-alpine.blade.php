{{-- Archivo adjunto dentro de un <template x-for="archivo in ..."> de Alpine. «archivo» trae
     name, url (descargar) y ver (null si el navegador no lo puede mostrar). Mismo diseño que <x-attachment>. --}}
<li class="inline-flex max-w-full items-stretch rounded-lg border border-gray-200 bg-white text-sm">
    <a :href="archivo.ver ?? archivo.url" :target="archivo.ver ? '_blank' : null" rel="noopener" :title="archivo.name"
       class="inline-flex min-w-0 items-center gap-1.5 px-3 py-2 font-semibold text-brand hover:bg-gray-50">
        <x-icon name="document" class="h-4 w-4 shrink-0" /><span class="min-w-0 break-words" x-text="archivo.name"></span>
    </a>
    <a x-show="archivo.ver" :href="archivo.url" class="flex items-center border-l border-gray-200 px-3 py-2 text-gray-600 hover:bg-gray-50">Descargar</a>
</li>
