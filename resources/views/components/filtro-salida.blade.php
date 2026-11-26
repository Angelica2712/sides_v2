@props(['ruta', 'activo' => null, 'contadores', 'parametros' => []])

@php
    $pestanas = [
        [null, 'Todos', $contadores['todos'] ?? 0, null],
        ['hoy', 'Salen hoy', $contadores['hoy'] ?? 0, 'bg-rose-500'],
        ['manana', 'Salen mañana', $contadores['manana'] ?? 0, 'bg-amber-500'],
        ['otros', 'Otros días', $contadores['otros'] ?? 0, 'bg-slate-400'],
    ];
    $url = function (?string $clave) use ($ruta, $parametros): string {
        $query = array_filter([...$parametros, 'salida' => $clave], fn ($v) => $v !== null && $v !== '');

        return $query === [] ? $ruta : $ruta.'?'.http_build_query($query);
    };
@endphp

<nav aria-label="Filtrar por día de salida" class="flex gap-2 overflow-x-auto pb-1">
    @foreach ($pestanas as [$clave, $etiqueta, $total, $punto])
        @php $esActiva = $activo === $clave; @endphp
        <a href="{{ $url($clave) }}"
           @if ($esActiva) aria-current="page" @endif
           class="flex shrink-0 items-center gap-2 rounded-xl px-3.5 py-2 text-sm font-bold shadow-sm ring-1 transition-colors {{ $esActiva ? 'bg-primary text-on-primary ring-primary' : 'bg-white text-slate-700 ring-slate-200 hover:bg-slate-50' }}">
            @if ($punto)
                <span class="size-2 shrink-0 rounded-full {{ $esActiva ? 'bg-on-primary' : $punto }}" aria-hidden="true"></span>
            @endif
            {{ $etiqueta }}
            <span class="rounded-full px-2 py-0.5 text-xs font-black tabular-nums {{ $esActiva ? 'bg-on-primary/20 text-on-primary' : 'bg-slate-100 text-slate-700' }}">
                {{ number_format((int) $total, 0, ',', '.') }}
            </span>
        </a>
    @endforeach
</nav>
