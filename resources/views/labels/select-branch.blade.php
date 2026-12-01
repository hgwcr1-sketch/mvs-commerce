@extends('layouts.app')

@section('content')
<div class="mx-auto max-w-3xl px-4 py-8">
    <div class="rounded-2xl border border-amber-300 bg-white p-6 shadow-sm">
        <h1 class="text-2xl font-bold text-slate-900">
            Centro de Etiquetas
        </h1>

        <div class="mt-4 rounded-xl bg-amber-50 p-4 text-amber-900">
            <h2 class="font-semibold">Seleccione una sucursal</h2>
            <p class="mt-2 text-sm">
                Para configurar, generar o imprimir etiquetas,
                seleccione primero una sucursal activa
                desde el selector del encabezado.
            </p>
        </div>
    </div>
</div>
@endsection