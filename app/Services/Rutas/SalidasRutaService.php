<?php

namespace App\Services\Rutas;

use App\Models\Sides\SidesRutaSalida;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prioridad y calendario de salida por ruta.
 *
 * Cada ruta puede tener:
 * - días fijos de la semana (ISO 1=Lunes .. 7=Domingo), ej. Mérida sale Mar y Jue;
 * - una fecha puntual de próxima salida (Y-m-d), que mientras sea >= hoy prevalece sobre los
 *   días fijos para adelantar, atrasar o programar un viaje especial; al pasar la fecha expira
 *   sola y vuelve a regir el calendario semanal.
 *
 * Con esto, Picking, Batch Picking, Packing, Alcabala de packing y Monitor ordenan los pedidos
 * automáticamente: primero los que salen hoy, luego los de mañana, luego próximos días y al final
 * los de rutas sin programar (respetando el orden original dentro de cada grupo).
 */
class SalidasRutaService
{
    public const TABLA = 'sides_ruta_salida';

    /** Días ISO (1=Lunes .. 7=Domingo) en versión corta para botones y etiquetas. */
    public const DIAS_SEMANA = [
        1 => 'Lun',
        2 => 'Mar',
        3 => 'Mié',
        4 => 'Jue',
        5 => 'Vie',
        6 => 'Sáb',
        7 => 'Dom',
    ];

    public const DIAS_LARGOS = [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo',
    ];

    public const FILTROS = [
        'hoy' => 'Salen hoy',
        'manana' => 'Salen mañana',
        'otros' => 'Otros días',
    ];

    private const ESTADOS_ACTIVOS = ['ALCABALA', 'RECIBIDO', 'PICKING', 'PACKING'];

    /** Normaliza el nombre de una ruta para comparar sin importar mayúsculas, espacios ni tildes. */
    public static function normalizar(?string $ruta): string
    {
        $limpia = preg_replace('/\s+/u', ' ', trim((string) $ruta)) ?? '';
        if ($limpia === '') {
            return '';
        }

        $sinTildes = strtr(mb_strtoupper($limpia, 'UTF-8'), [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U',
            'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
        ]);

        return $sinTildes;
    }

    public static function filtroValido(?string $valor): ?string
    {
        $valor = trim((string) $valor);

        return array_key_exists($valor, self::FILTROS) ? $valor : null;
    }

    /** @param iterable<int|string> $dias */
    public static function limpiarDias(iterable $dias): array
    {
        $limpios = [];
        foreach ($dias as $dia) {
            $n = (int) $dia;
            if ($n >= 1 && $n <= 7) {
                $limpios[$n] = $n;
            }
        }
        ksort($limpios);

        return array_values($limpios);
    }

    public static function textoDias(array $dias): string
    {
        $dias = self::limpiarDias($dias);
        if ($dias === []) {
            return '';
        }
        if (count($dias) === 7) {
            return 'Todos los días';
        }
        if ($dias === [1, 2, 3, 4, 5]) {
            return 'Lun a Vie';
        }
        if ($dias === [1, 2, 3, 4, 5, 6]) {
            return 'Lun a Sáb';
        }

        return implode(', ', array_map(fn (int $d) => self::DIAS_SEMANA[$d], $dias));
    }

    /** @return Collection<string, SidesRutaSalida> indexado por ruta normalizada */
    public function programacion(string $codisb): Collection
    {
        if (! Schema::hasTable(self::TABLA)) {
            return collect();
        }

        return SidesRutaSalida::query()
            ->where('codisb', $codisb)
            ->orderBy('ruta')
            ->get()
            ->keyBy(fn (SidesRutaSalida $r) => self::normalizar($r->ruta));
    }

    public function tieneProgramacion(string $codisb, ?Carbon $hoy = null): bool
    {
        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();

        return $this->programacion($codisb)->contains(fn (SidesRutaSalida $r) => $this->evaluar($r, $hoy) !== null);
    }

    /**
     * Calcula cuándo sale una ruta a partir de su regla.
     *
     * @return array{clave: 'hoy'|'manana'|'otros', prioridad: int, dias: int, fecha: string, etiqueta: string, corto: string, puntual: bool, dias_texto: string}|null
     */
    public function evaluar(?SidesRutaSalida $regla, ?Carbon $hoy = null): ?array
    {
        if (! $regla) {
            return null;
        }

        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();
        $diasFijos = self::limpiarDias(is_array($regla->dias_semana) ? $regla->dias_semana : []);
        $fechaPuntual = $regla->fecha_puntual ? Carbon::parse($regla->fecha_puntual)->startOfDay() : null;

        $proxima = null;
        $esPuntual = false;

        if ($fechaPuntual && $fechaPuntual->gte($hoy)) {
            $proxima = $fechaPuntual;
            $esPuntual = true;
        } elseif ($diasFijos !== []) {
            for ($offset = 0; $offset < 7; $offset++) {
                $candidata = $hoy->copy()->addDays($offset);
                if (in_array($candidata->dayOfWeekIso, $diasFijos, true)) {
                    $proxima = $candidata;
                    break;
                }
            }
        }

        if (! $proxima) {
            return null;
        }

        $dias = (int) $hoy->diffInDays($proxima);
        $clave = match (true) {
            $dias === 0 => 'hoy',
            $dias === 1 => 'manana',
            default => 'otros',
        };
        $prioridad = match ($clave) {
            'hoy' => 0,
            'manana' => 1,
            default => 2,
        };
        $diaCorto = self::DIAS_SEMANA[$proxima->dayOfWeekIso];
        $fechaCorta = $proxima->format('d/m');

        $etiqueta = match ($clave) {
            'hoy' => 'Sale hoy',
            'manana' => 'Sale mañana',
            default => "Sale {$diaCorto} {$fechaCorta}",
        };
        $corto = match ($clave) {
            'hoy' => 'Hoy',
            'manana' => 'Mañana',
            default => "{$diaCorto} {$fechaCorta}",
        };

        return [
            'clave' => $clave,
            'prioridad' => $prioridad,
            'dias' => $dias,
            'fecha' => $proxima->format('Y-m-d'),
            'etiqueta' => $etiqueta,
            'corto' => $corto,
            'puntual' => $esPuntual,
            'dias_texto' => self::textoDias($diasFijos),
        ];
    }

    /** @return array{clave: 'hoy'|'manana'|'otros', prioridad: int, dias: int, fecha: string, etiqueta: string, corto: string, puntual: bool, dias_texto: string}|null */
    public function paraRuta(string $codisb, ?string $ruta, ?Carbon $hoy = null, ?Collection $programadas = null): ?array
    {
        $clave = self::normalizar($ruta);
        if ($clave === '') {
            return null;
        }

        return $this->evaluar(($programadas ?? $this->programacion($codisb))->get($clave), $hoy);
    }

    /**
     * Mapa id => salida evaluada para mostrar badges en listas de pedidos.
     *
     * @return array<int|string, ?array>
     */
    public function mapaParaLista(string $codisb, iterable $items, callable $claveFn, callable $rutaFn, ?Carbon $hoy = null): array
    {
        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();
        $programadas = $this->programacion($codisb);
        $mapa = [];
        foreach ($items as $item) {
            $mapa[$claveFn($item)] = $this->paraRuta($codisb, $rutaFn($item), $hoy, $programadas);
        }

        return $mapa;
    }

    /**
     * Ordena una colección por prioridad de salida (hoy → mañana → próximos días → sin programar),
     * conservando el orden original dentro de cada nivel.
     */
    public function ordenar(Collection $items, callable $rutaFn, string $codisb, ?Carbon $hoy = null): Collection
    {
        if ($items->isEmpty()) {
            return $items;
        }

        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();
        $programadas = $this->programacion($codisb);
        if (! $programadas->contains(fn (SidesRutaSalida $r) => $this->evaluar($r, $hoy) !== null)) {
            return $items;
        }

        return $items->values()
            ->map(function ($item, int $indice) use ($rutaFn, $codisb, $hoy, $programadas) {
                $salida = $this->paraRuta($codisb, $rutaFn($item), $hoy, $programadas);

                return [
                    'item' => $item,
                    'prioridad' => $salida['prioridad'] ?? 3,
                    'dias' => $salida['dias'] ?? 9999,
                    'indice' => $indice,
                ];
            })
            ->sort(fn (array $a, array $b) => [$a['prioridad'], $a['dias'], $a['indice']] <=> [$b['prioridad'], $b['dias'], $b['indice']])
            ->pluck('item')
            ->values();
    }

    /** Contadores para las pestañas Todos / Salen hoy / Salen mañana / Otros días. */
    public function contadores(Collection $items, callable $rutaFn, string $codisb, ?Carbon $hoy = null): array
    {
        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();
        $programadas = $this->programacion($codisb);
        $totales = ['todos' => $items->count(), 'hoy' => 0, 'manana' => 0, 'otros' => 0];

        foreach ($items as $item) {
            $clave = $this->paraRuta($codisb, $rutaFn($item), $hoy, $programadas)['clave'] ?? 'otros';
            $totales[$clave]++;
        }

        return $totales;
    }

    /** Filtra por 'hoy', 'manana' u 'otros' (incluye próximos días y rutas sin programar). */
    public function filtrar(Collection $items, callable $rutaFn, string $codisb, ?string $filtro, ?Carbon $hoy = null): Collection
    {
        $filtro = self::filtroValido($filtro);
        if ($filtro === null) {
            return $items;
        }

        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();
        $programadas = $this->programacion($codisb);

        return $items->filter(function ($item) use ($rutaFn, $codisb, $filtro, $hoy, $programadas) {
            $clave = $this->paraRuta($codisb, $rutaFn($item), $hoy, $programadas)['clave'] ?? 'otros';

            return $clave === $filtro;
        })->values();
    }

    /**
     * Anota cada retención de la Alcabala de packing con su salida más urgente (según las rutas de
     * sus pedidos) y las ordena de mayor a menor prioridad.
     */
    public function prepararRetenciones(Collection $retenciones, string $codisb, ?Carbon $hoy = null): Collection
    {
        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();
        $programadas = $this->programacion($codisb);

        $anotadas = $retenciones->values()->map(function ($retencion, int $indice) use ($codisb, $hoy, $programadas) {
            $masUrgente = null;
            foreach ($retencion->pedidos as $pedido) {
                $salida = $this->paraRuta($codisb, $pedido->ruta, $hoy, $programadas);
                $pedido->salida = $salida;

                if ($salida !== null && ($masUrgente === null || [$salida['prioridad'], $salida['dias']] < [$masUrgente['prioridad'], $masUrgente['dias']])) {
                    $masUrgente = $salida;
                }
            }
            $retencion->salida = $masUrgente;
            $retencion->ruta_principal = $retencion->pedidos->pluck('ruta')->filter()->first();

            return [
                'retencion' => $retencion,
                'prioridad' => $masUrgente['prioridad'] ?? 3,
                'dias' => $masUrgente['dias'] ?? 9999,
                'indice' => $indice,
            ];
        });

        if (! $programadas->contains(fn (SidesRutaSalida $r) => $this->evaluar($r, $hoy) !== null)) {
            return $anotadas->pluck('retencion')->values();
        }

        return $anotadas
            ->sort(fn (array $a, array $b) => [$a['prioridad'], $a['dias'], $a['indice']] <=> [$b['prioridad'], $b['dias'], $b['indice']])
            ->pluck('retencion')
            ->values();
    }

    /** @return array{todos: int, hoy: int, manana: int, otros: int} */
    public function contadoresRetenciones(Collection $retenciones): array
    {
        $totales = ['todos' => $retenciones->count(), 'hoy' => 0, 'manana' => 0, 'otros' => 0];
        foreach ($retenciones as $retencion) {
            $clave = $retencion->salida['clave'] ?? 'otros';
            $totales[$clave]++;
        }

        return $totales;
    }

    public function filtrarRetenciones(Collection $retenciones, ?string $filtro): Collection
    {
        $filtro = self::filtroValido($filtro);
        if ($filtro === null) {
            return $retenciones;
        }

        return $retenciones->filter(fn ($r) => ($r->salida['clave'] ?? 'otros') === $filtro)->values();
    }

    /**
     * Peso numérico para ordenar en SQL (usado por el Monitor con paginación).
     * Devuelve [rutaOriginal => peso] solo para las rutas que tienen salida programada.
     *
     * @param  iterable<string|null>  $rutas
     * @return array<string, int>
     */
    public function pesosPorRuta(string $codisb, iterable $rutas, ?Carbon $hoy = null): array
    {
        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();
        $programadas = $this->programacion($codisb);
        $pesos = [];
        foreach ($rutas as $ruta) {
            if ($ruta === null || $ruta === '') {
                continue;
            }
            $salida = $this->paraRuta($codisb, $ruta, $hoy, $programadas);
            if ($salida !== null) {
                $pesos[$ruta] = $salida['prioridad'] * 1000 + min($salida['dias'], 999);
            }
        }

        return $pesos;
    }

    /**
     * Rutas conocidas de la sucursal (programadas, en sides_rutas, en pedidos activos/recientes y
     * en clientes), con su configuración actual y pedidos activos en cada una.
     *
     * @return Collection<int, object>
     */
    public function rutasDeSucursal(string $codisb, ?Carbon $hoy = null): Collection
    {
        $hoy = ($hoy ?? Carbon::today())->copy()->startOfDay();
        $programadas = $this->programacion($codisb);

        $nombres = [];
        $registrar = function (?string $nombre) use (&$nombres): void {
            $limpio = preg_replace('/\s+/u', ' ', trim((string) $nombre)) ?? '';
            $clave = self::normalizar($limpio);
            if ($clave !== '' && ! isset($nombres[$clave])) {
                $nombres[$clave] = $limpio;
            }
        };

        foreach ($programadas as $clave => $regla) {
            $nombres[$clave] = $regla->ruta;
        }

        if (Schema::hasTable('sides_rutas')) {
            foreach (DB::table('sides_rutas')->where('codisb', $codisb)->orderBy('nombre')->pluck('nombre') as $n) {
                $registrar($n);
            }
        }

        $activosPorRuta = [];
        if (Schema::hasTable('pedido')) {
            $activos = DB::table('pedido')
                ->where('codisb', $codisb)
                ->whereIn('estado', self::ESTADOS_ACTIVOS)
                ->whereNotNull('ruta')
                ->where('ruta', '<>', '')
                ->selectRaw('ruta, COUNT(*) as total')
                ->groupBy('ruta')
                ->get();

            foreach ($activos as $fila) {
                $registrar($fila->ruta);
                $clave = self::normalizar($fila->ruta);
                $activosPorRuta[$clave] = ($activosPorRuta[$clave] ?? 0) + (int) $fila->total;
            }

            // También rutas usadas en los últimos 30 días para facilitar su programación aunque hoy no tengan cola.
            $recientes = DB::table('pedido')
                ->where('codisb', $codisb)
                ->where('fecha', '>=', $hoy->copy()->subDays(30)->toDateTimeString())
                ->whereNotNull('ruta')
                ->where('ruta', '<>', '')
                ->distinct()
                ->pluck('ruta');
            foreach ($recientes as $n) {
                $registrar($n);
            }
        }

        if (Schema::hasTable('cliente')) {
            foreach (DB::table('cliente')->where('codisb', $codisb)->whereNotNull('ruta')->where('ruta', '<>', '')->distinct()->pluck('ruta') as $n) {
                $registrar($n);
            }
        }

        return collect($nombres)
            ->map(function (string $nombre, string $clave) use ($programadas, $activosPorRuta, $hoy) {
                $regla = $programadas->get($clave);
                $salida = $this->evaluar($regla, $hoy);
                $fechaPuntual = $regla?->fecha_puntual ? Carbon::parse($regla->fecha_puntual)->startOfDay() : null;

                return (object) [
                    'clave' => $clave,
                    'ruta' => $nombre,
                    'dias_semana' => self::limpiarDias(is_array($regla?->dias_semana) ? $regla->dias_semana : []),
                    'fecha_puntual' => $fechaPuntual && $fechaPuntual->gte($hoy) ? $fechaPuntual->format('Y-m-d') : null,
                    'salida' => $salida,
                    'pedidos_activos' => $activosPorRuta[$clave] ?? 0,
                    'actualizado_por' => $regla?->actualizado_por,
                ];
            })
            ->sort(fn ($a, $b) => [
                $a->salida['prioridad'] ?? 3,
                $a->salida['dias'] ?? 9999,
                $a->pedidos_activos > 0 ? 0 : 1,
                $a->clave,
            ] <=> [
                $b->salida['prioridad'] ?? 3,
                $b->salida['dias'] ?? 9999,
                $b->pedidos_activos > 0 ? 0 : 1,
                $b->clave,
            ])
            ->values();
    }

    /**
     * Guarda la programación de varias rutas a la vez. Si una ruta queda sin días fijos ni fecha
     * puntual, se borra su registro para dejarla sin programar.
     *
     * @param  list<array{ruta: string, dias?: array, fecha_puntual?: ?string}>  $rutas
     */
    public function guardarLote(string $codisb, array $rutas, string $usuario): int
    {
        $guardadas = 0;

        DB::transaction(function () use ($codisb, $rutas, $usuario, &$guardadas) {
            $existentes = SidesRutaSalida::query()
                ->where('codisb', $codisb)
                ->get()
                ->keyBy(fn (SidesRutaSalida $r) => self::normalizar($r->ruta));

            foreach ($rutas as $entrada) {
                $nombre = preg_replace('/\s+/u', ' ', trim((string) ($entrada['ruta'] ?? ''))) ?? '';
                $clave = self::normalizar($nombre);
                if ($clave === '') {
                    continue;
                }

                $dias = self::limpiarDias($entrada['dias'] ?? []);
                $fechaPuntual = trim((string) ($entrada['fecha_puntual'] ?? ''));
                $fecha = $fechaPuntual !== '' ? Carbon::parse($fechaPuntual)->format('Y-m-d') : null;
                $actual = $existentes->get($clave);

                if ($dias === [] && $fecha === null) {
                    if ($actual) {
                        $actual->delete();
                        $existentes->forget($clave);
                    }
                    continue;
                }

                if ($actual) {
                    $actual->update([
                        'ruta' => mb_substr($nombre, 0, 100),
                        'dias_semana' => $dias === [] ? null : $dias,
                        'fecha_puntual' => $fecha,
                        'actualizado_por' => $usuario,
                    ]);
                } else {
                    $nuevo = SidesRutaSalida::query()->create([
                        'codisb' => $codisb,
                        'ruta' => mb_substr($nombre, 0, 100),
                        'dias_semana' => $dias === [] ? null : $dias,
                        'fecha_puntual' => $fecha,
                        'actualizado_por' => $usuario,
                    ]);
                    $existentes->put($clave, $nuevo);
                }
                $guardadas++;
            }
        });

        return $guardadas;
    }

    /** Agrega o actualiza una ruta individual (útil para rutas que aún no tienen pedidos). */
    public function guardarUna(string $codisb, string $ruta, array $dias, ?string $fechaPuntual, string $usuario): ?SidesRutaSalida
    {
        $nombre = mb_substr(preg_replace('/\s+/u', ' ', trim($ruta)) ?? '', 0, 100);
        $clave = self::normalizar($nombre);
        if ($clave === '') {
            return null;
        }

        $diasLimpios = self::limpiarDias($dias);
        $fecha = trim((string) $fechaPuntual) !== '' ? Carbon::parse($fechaPuntual)->format('Y-m-d') : null;

        $existente = SidesRutaSalida::query()
            ->where('codisb', $codisb)
            ->get()
            ->first(fn (SidesRutaSalida $r) => self::normalizar($r->ruta) === $clave);

        if ($diasLimpios === [] && $fecha === null) {
            $existente?->delete();

            return null;
        }

        if ($existente) {
            $existente->update([
                'ruta' => $nombre,
                'dias_semana' => $diasLimpios === [] ? null : $diasLimpios,
                'fecha_puntual' => $fecha,
                'actualizado_por' => $usuario,
            ]);

            return $existente;
        }

        return SidesRutaSalida::query()->create([
            'codisb' => $codisb,
            'ruta' => $nombre,
            'dias_semana' => $diasLimpios === [] ? null : $diasLimpios,
            'fecha_puntual' => $fecha,
            'actualizado_por' => $usuario,
        ]);
    }
}
