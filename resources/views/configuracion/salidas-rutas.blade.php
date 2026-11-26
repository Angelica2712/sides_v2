@php
    use App\Services\Rutas\SalidasRutaService;

    $hoyIso = $hoy->format('Y-m-d');
    $mananaIso = $manana->format('Y-m-d');
    $hoyTexto = SalidasRutaService::DIAS_LARGOS[$hoy->dayOfWeekIso].' '.$hoy->format('d/m/Y');
    $mananaTexto = SalidasRutaService::DIAS_LARGOS[$manana->dayOfWeekIso].' '.$manana->format('d/m/Y');
    $campo = 'mt-1 block w-full rounded-xl border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-primary focus:ring-primary';
@endphp

<x-layouts.app titulo="Salidas por ruta">
    <div class="mx-auto max-w-5xl space-y-4" x-data="{ filtro: '' }">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <a href="{{ route($volverMeta[1]) }}" class="text-sm font-semibold text-primary-ink hover:underline">
                ← Volver a {{ $volverMeta[0] }}
            </a>
            <div class="flex flex-wrap items-center gap-2 text-xs font-semibold">
                <span class="rounded-full bg-rose-50 px-3 py-1 text-rose-700 ring-1 ring-rose-200">Hoy: {{ $hoyTexto }}</span>
                <span class="rounded-full bg-amber-50 px-3 py-1 text-amber-800 ring-1 ring-amber-200">Mañana: {{ $mananaTexto }}</span>
            </div>
        </div>

        <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
            <h2 class="text-xl font-extrabold text-slate-900">Salidas por ruta</h2>
            <p class="mt-1 text-sm text-slate-600">
                Define qué días de la semana sale cada ruta (ej. Mérida: Mar y Jue) o fija una <strong>fecha puntual</strong> si un viaje se adelanta o se reprograma.
                Los pedidos se ordenan automáticamente dando prioridad a los que <strong>salen hoy</strong> y luego a los que <strong>salen mañana</strong> en Picking, Batch Picking, Packing, Alcabala de packing y Monitor.
            </p>
        </div>

        @if ($errors->any())
            <div role="alert" class="rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-800 ring-1 ring-rose-200">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        {{-- Agregar o programar una ruta por nombre (útil si todavía no aparece en la lista) --}}
        <details class="group rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 open:ring-primary" @if ($rutas->isEmpty() || $errors->any()) open @endif>
            <summary class="cursor-pointer list-none px-5 py-3.5 text-sm font-bold text-slate-900">
                + Programar una ruta nueva por nombre
                <span class="ml-1 font-normal text-slate-500">(si aún no aparece abajo)</span>
            </summary>
            <form method="POST" action="{{ route('salidas.agregar') }}" class="space-y-3 border-t border-slate-200 p-5"
                  x-data="{ fecha: @js(old('fecha_puntual', '')) }">
                @csrf
                <input type="hidden" name="volver" value="{{ $volver }}">
                <div class="grid gap-4 md:grid-cols-[1fr_auto]">
                    <div>
                        <label for="nueva-ruta" class="block text-xs font-semibold text-slate-600">Nombre de la ruta (como viene en el pedido)</label>
                        <input id="nueva-ruta" name="ruta" type="text" maxlength="100" required placeholder="Ej.: MERIDA"
                               value="{{ old('ruta') }}" class="{{ $campo }}">
                    </div>
                    <div>
                        <label for="nueva-fecha" class="block text-xs font-semibold text-slate-600">Fecha puntual (opcional)</label>
                        <div class="mt-1 flex flex-wrap items-center gap-1.5">
                            <input id="nueva-fecha" name="fecha_puntual" type="date" min="{{ $hoyIso }}" x-model="fecha"
                                   class="rounded-xl border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-primary focus:ring-primary">
                            <button type="button" @click="fecha = '{{ $hoyIso }}'" class="rounded-lg bg-rose-50 px-2.5 py-2 text-xs font-bold text-rose-700 ring-1 ring-rose-200 hover:bg-rose-100">Hoy</button>
                            <button type="button" @click="fecha = '{{ $mananaIso }}'" class="rounded-lg bg-amber-50 px-2.5 py-2 text-xs font-bold text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100">Mañana</button>
                            <button type="button" x-show="fecha" x-cloak @click="fecha = ''" class="rounded-lg px-2 py-2 text-xs font-semibold text-slate-500 hover:bg-slate-100" title="Quitar fecha puntual">×</button>
                        </div>
                    </div>
                </div>
                <div>
                    <span class="block text-xs font-semibold text-slate-600">Días fijos de la semana</span>
                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                        @foreach (SalidasRutaService::DIAS_SEMANA as $num => $nombreDia)
                            <label class="cursor-pointer select-none rounded-lg px-3 py-1.5 text-xs font-bold ring-1 ring-slate-200 text-slate-700 hover:bg-slate-50 has-checked:bg-primary has-checked:text-on-primary has-checked:ring-primary">
                                <input type="checkbox" name="dias[]" value="{{ $num }}" class="sr-only" @checked(in_array($num, array_map('intval', (array) old('dias', [])), true))>
                                {{ $nombreDia }}
                            </label>
                        @endforeach
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="rounded-xl bg-primary px-4 py-2 text-sm font-bold text-on-primary hover:bg-primary-dark">Agregar ruta</button>
                </div>
            </form>
        </details>

        @if ($rutas->isNotEmpty())
            <form method="POST" action="{{ route('salidas.guardar') }}" class="space-y-3">
                @csrf
                @method('PUT')
                <input type="hidden" name="volver" value="{{ $volver }}">

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="w-full sm:w-72">
                        <label for="filtrar-rutas" class="sr-only">Filtrar rutas</label>
                        <input id="filtrar-rutas" type="search" x-model="filtro" placeholder="Filtrar rutas ({{ $rutas->count() }})..."
                               class="block w-full rounded-xl border-slate-300 bg-white px-3.5 py-2 text-sm shadow-sm focus:border-primary focus:ring-primary">
                    </div>
                    <button type="submit" class="rounded-xl bg-primary px-5 py-2.5 text-sm font-bold text-on-primary shadow-sm hover:bg-primary-dark">
                        Guardar programación
                    </button>
                </div>

                <div class="space-y-2.5">
                    @foreach ($rutas as $i => $item)
                        <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200"
                             x-data="{
                                 nombre: @js(mb_strtolower($item->ruta)),
                                 fecha: @js($item->fecha_puntual ?? ''),
                             }"
                             x-show="filtro.trim() === '' || nombre.includes(filtro.trim().toLowerCase())">
                            <input type="hidden" name="rutas[{{ $i }}][ruta]" value="{{ $item->ruta }}">

                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-base font-extrabold text-slate-900">{{ $item->ruta }}</h3>
                                    <x-salida-ruta :salida="$item->salida" />
                                    @if ($item->pedidos_activos > 0)
                                        <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600 tabular-nums">
                                            {{ $item->pedidos_activos }} {{ $item->pedidos_activos === 1 ? 'pedido activo' : 'pedidos activos' }}
                                        </span>
                                    @endif
                                </div>
                                @if ($item->salida && $item->salida['puntual'])
                                    <span class="text-xs font-medium text-slate-500">Usando fecha puntual (sobreescribe días fijos hasta pasar esa fecha)</span>
                                @endif
                            </div>

                            <div class="mt-3 flex flex-col gap-3 border-t border-slate-100 pt-3 lg:flex-row lg:items-center lg:justify-between">
                                <div>
                                    <span class="block text-[11px] font-bold uppercase tracking-wide text-slate-400">Días fijos</span>
                                    <div class="mt-1 flex flex-wrap gap-1.5">
                                        @foreach (SalidasRutaService::DIAS_SEMANA as $num => $nombreDia)
                                            <label class="cursor-pointer select-none rounded-lg px-2.5 py-1.5 text-xs font-bold ring-1 ring-slate-200 text-slate-700 hover:bg-slate-50 has-checked:bg-primary has-checked:text-on-primary has-checked:ring-primary">
                                                <input type="checkbox" name="rutas[{{ $i }}][dias][]" value="{{ $num }}" class="sr-only"
                                                       @checked(in_array($num, $item->dias_semana, true))>
                                                {{ $nombreDia }}
                                            </label>
                                        @endforeach
                                    </div>
                                </div>

                                <div>
                                    <span class="block text-[11px] font-bold uppercase tracking-wide text-slate-400">Fecha puntual (opcional)</span>
                                    <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                        <input type="date" name="rutas[{{ $i }}][fecha_puntual]" min="{{ $hoyIso }}" x-model="fecha"
                                               aria-label="Fecha puntual para {{ $item->ruta }}"
                                               class="rounded-lg border-slate-300 px-2.5 py-1.5 text-xs font-semibold text-slate-800 shadow-sm focus:border-primary focus:ring-primary">
                                        <button type="button" @click="fecha = '{{ $hoyIso }}'"
                                                class="rounded-lg bg-rose-50 px-2.5 py-1.5 text-xs font-bold text-rose-700 ring-1 ring-rose-200 hover:bg-rose-100">
                                            Hoy
                                        </button>
                                        <button type="button" @click="fecha = '{{ $mananaIso }}'"
                                                class="rounded-lg bg-amber-50 px-2.5 py-1.5 text-xs font-bold text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100">
                                            Mañana
                                        </button>
                                        <button type="button" x-show="fecha" x-cloak @click="fecha = ''"
                                                class="rounded-lg px-2 py-1.5 text-xs font-semibold text-slate-500 hover:bg-slate-100" title="Quitar fecha puntual">
                                            Quitar
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="sticky bottom-4 z-20 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-slate-900 px-4 py-3 text-white shadow-lg">
                    <p class="text-xs text-slate-300">Desmarca todos los días y quita la fecha puntual para dejar una ruta sin programar.</p>
                    <button type="submit" class="rounded-xl bg-primary px-5 py-2 text-sm font-bold text-on-primary hover:bg-primary-dark">
                        Guardar programación
                    </button>
                </div>
            </form>
        @else
            <div class="rounded-2xl bg-white p-10 text-center shadow-sm ring-1 ring-slate-200">
                <p class="font-bold text-slate-800">Todavía no hay rutas registradas en pedidos ni en el catálogo.</p>
                <p class="mt-1 text-sm text-slate-500">Agrega una ruta arriba para programar sus días de salida.</p>
            </div>
        @endif
    </div>
</x-layouts.app>
