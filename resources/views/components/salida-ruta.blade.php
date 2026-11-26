@props(['salida' => null, 'compacto' => false])

@if ($salida)
    @php
        $clases = match ($salida['clave']) {
            'hoy' => 'bg-rose-50 text-rose-700 ring-rose-300',
            'manana' => 'bg-amber-50 text-amber-800 ring-amber-300',
            default => 'bg-sky-50 text-sky-700 ring-sky-200',
        };
        $punto = match ($salida['clave']) {
            'hoy' => 'bg-rose-500',
            'manana' => 'bg-amber-500',
            default => 'bg-sky-500',
        };
        $titulo = $salida['puntual']
            ? 'Salida puntual programada para '.$salida['fecha']
            : ('Días fijos: '.$salida['dias_texto'].' · Próxima salida: '.$salida['fecha']);
    @endphp
    <span {{ $attributes->merge(['class' => "inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-bold ring-1 {$clases}"]) }}
          title="{{ $titulo }}">
        <span class="size-1.5 shrink-0 rounded-full {{ $punto }}" aria-hidden="true"></span>
        {{ $compacto ? $salida['corto'] : $salida['etiqueta'] }}
    </span>
@endif
