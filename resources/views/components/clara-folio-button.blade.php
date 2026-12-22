{{--
    Tarjeta Clara › buscar a mano el folio fiscal de una compra (ClaraInvoiceController).
    Gasta 1 llamada de la API, por eso pide confirmación (layouts.partials.confirm-dialog).
--}}
@props(['uuid', 'description' => 'esta compra'])

<form method="POST" action="{{ route('tarjeta-clara.folio', $uuid) }}" class="inline"
      data-confirm-title="Buscar folio en Clara"
      data-confirm="Se consumirá 1 llamada de la API de Clara (2 si hay que renovar el token del día) para buscar la factura de {{ $description }}.&#10;&#10;Si Clara no tiene factura para esta compra, la llamada se cuenta igual."
      data-confirm-button="Sí, consumir 1 llamada">
    @csrf
    <button type="submit" {{ $attributes->merge(['class' => 'mt-1 inline-flex items-center gap-1 rounded-md border border-brand/30 bg-white px-2 py-0.5 text-[11px] font-semibold text-brand hover:bg-brand-50']) }}
            title="Busca la factura de esta compra en Clara (1 llamada)">
        <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M11 18a7 7 0 100-14 7 7 0 000 14z"/></svg>
        Buscar folio
    </button>
</form>
