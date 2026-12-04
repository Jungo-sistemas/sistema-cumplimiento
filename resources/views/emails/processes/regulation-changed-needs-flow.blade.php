@extends('emails.layouts.jungo')

@section('title', 'Se hizo un cambio, revísalo y asigna flujo')
@section('headline', 'Proceso modificado')
@section('tone', 'brand')

@section('content')
    <p>Hola <strong>{{ $notifiable->name }}</strong>,</p>
    <p>{{ $editor?->name ?? 'Alguien' }} hizo un cambio en un proceso. Por eso su flujo de aprobación
       se reinició y el proceso quedó <strong>sin flujo</strong>. Revisa el cambio y vuelve a
       asignarle el flujo (o apruébalo sin flujo si fue un cambio menor).</p>

    <table class="info-table">
        <tr><td>Nombre</td><td><strong>{{ $regulation->name }}</strong></td></tr>
        <tr><td>Código</td><td>{{ $regulation->code ?? '—' }}</td></tr>
        <tr><td>Empresa</td><td>{{ $regulation->company->procesos_name ?? '—' }}</td></tr>
        @if($previousStatus)
            <tr><td>Estaba</td><td>{{ \App\Models\Regulation::APPROVAL_STATUSES[$previousStatus] ?? 'Sin flujo' }}</td></tr>
        @endif
        <tr><td>Modificó</td><td>{{ $editor?->name ?? '—' }}</td></tr>
    </table>

    <a href="{{ route('processes.show', ['regulation' => $regulation->id, 'review_flow' => 1]) }}" class="btn">Revisar y asignar flujo</a>
@endsection
