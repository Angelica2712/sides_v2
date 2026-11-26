<?php

namespace App\Services\Despacho;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lote con el que sale cada renglón. SEPED copia al pedido el lote que vence primero sin saber
 * cuánto de ese lote ya está comprometido en otros pedidos (si 4 clientes piden 10 y el lote A
 * tiene 10, a los 4 les sale el A). SIDES decide el lote cuando se hace el picking, en el orden
 * en que de verdad se arman los pedidos: el que vence primero con unidades libres, repartiendo
 * el renglón en varios lotes si uno no alcanza (4 del A + 6 del B).
 *
 * - Existencia: tabla `lotes` (SEPED la sincroniza del ERP); si el producto no está ahí, la
 *   foto de pedren.listalote que vino con el pedido.
 * - Comprometido: sides_pedren_lote de renglones con unidades en pedidos que todavía no están
 *   facturados (al facturar, la existencia del ERP ya las descuenta).
 * - Los lotes vencidos no se asignan solos. Si no alcanza la existencia, lo que falta queda en
 *   el último lote asignado y el renglón se marca con alerta de lote para revisarlo en packing.
 */
class AsignacionLotes
{
    public const ESTADOS_COMPROMETEN = ['PICKING', 'PACKING', 'PEND-FACTURA', 'FACTURANDO'];

    /**
     * Lotes del producto con sus unidades libres, del que vence primero al último. Lo que tenga
     * el renglón excluido no cuenta como comprometido (es lo que ese renglón puede conservar).
     *
     * @return Collection<int, array{clave: string, lote: string, feclote: string, vence: string, deposito: string, existencia: int, libre: int, vencido: bool}>
     */
    public function disponibles(string $codisb, string $codprod, ?string $listalote, ?int $excluirPedido = null, ?int $excluirItem = null, bool $bloquear = false): Collection
    {
        $consulta = DB::table('lotes')->where('codisb', $codisb)->where('codpadre', $codprod)->where('cantidad', '>', 0);
        if ($bloquear) {
            $consulta->lockForUpdate();
        }

        $existencia = $consulta->get(['lote', 'feclote', 'deposito', 'cantidad'])
            ->map(fn ($l) => ['lote' => trim((string) $l->lote), 'feclote' => (string) $l->feclote, 'deposito' => trim((string) $l->deposito), 'cantidad' => (int) $l->cantidad]);

        if ($existencia->isEmpty()) {
            $existencia = collect(RenglonesPedido::lotes($listalote))
                ->map(fn (array $l) => ['lote' => trim($l['lote']), 'feclote' => $l['vence'], 'deposito' => trim($l['deposito']), 'cantidad' => $l['cantidad']]);
        }

        $comprometido = $this->comprometido($codisb, $codprod, $excluirPedido, $excluirItem);
        $hoy = Carbon::today();

        return $existencia
            ->filter(fn (array $l) => $l['lote'] !== '')
            ->groupBy(fn (array $l) => self::clave($l['lote'], $l['deposito']))
            ->map(function (Collection $grupo, string $clave) use ($comprometido, $hoy) {
                $primero = $grupo->first();
                $total = (int) $grupo->sum('cantidad');
                $fecha = self::fecha($primero['feclote']);

                return [
                    'clave' => $clave,
                    'lote' => $primero['lote'],
                    'feclote' => $primero['feclote'],
                    'vence' => RenglonesPedido::limpiarFecha($primero['feclote']),
                    'deposito' => $primero['deposito'],
                    'existencia' => $total,
                    'libre' => max(0, $total - (int) ($comprometido[$clave] ?? 0)),
                    'vencido' => $fecha !== null && $fecha->lt($hoy),
                    'orden' => $fecha?->format('Y-m-d') ?? '9999-99-99',
                ];
            })
            ->sortBy([['orden', 'asc'], ['lote', 'asc']])
            ->map(fn (array $l) => array_diff_key($l, ['orden' => true]))
            ->values();
    }

    /**
     * Fija los lotes de un renglón para `cantidad` unidades. Conserva los lotes que ya tenía
     * mientras sigan libres (re-guardar no los cambia) y completa con el que vence primero.
     *
     * @return list<array{lote: string, vence: string, deposito: string, cantidad: int}>
     */
    public function asignar(int $pedidoId, int $item, int $cantidad): array
    {
        $renglon = DB::table('pedren')->where('id', $pedidoId)->where('item', $item)
            ->first(['codisb', 'codprod', 'listalote', 'lote', 'feclote', 'deposito']);
        if (! $renglon) {
            return [];
        }

        if ($cantidad <= 0) {
            DB::table('sides_pedren_lote')->where('id_pedido', $pedidoId)->where('item', $item)->delete();

            return [];
        }

        $disponibles = $this->disponibles($renglon->codisb, $renglon->codprod, $renglon->listalote, $pedidoId, $item, true)->keyBy('clave');
        if ($disponibles->isEmpty()) {
            // Producto sin lotes conocidos: queda el lote que mandó SEPED, sin reparto.
            return [];
        }

        $plan = [];
        $restante = $cantidad;
        $tomar = function (array $lote, int $unidades) use (&$plan, &$restante) {
            if ($unidades <= 0) {
                return;
            }
            $clave = $lote['clave'];
            $plan[$clave] ??= ['lote' => $lote['lote'], 'feclote' => $lote['feclote'], 'deposito' => $lote['deposito'], 'cantidad' => 0];
            $plan[$clave]['cantidad'] += $unidades;
            $restante -= $unidades;
        };

        $actuales = DB::table('sides_pedren_lote')->where('id_pedido', $pedidoId)->where('item', $item)->orderBy('id')->get();
        foreach ($actuales as $actual) {
            $lote = $disponibles->get(self::clave($actual->lote, $actual->deposito));
            if ($lote) {
                $tomar($lote, min((int) $actual->cantidad, $restante, $lote['libre']));
            }
        }

        foreach ($disponibles as $lote) {
            if ($restante <= 0) {
                break;
            }
            if (! $lote['vencido']) {
                $tomar($lote, min($restante, $lote['libre'] - ($plan[$lote['clave']]['cantidad'] ?? 0)));
            }
        }

        $faltante = $restante > 0;
        if ($faltante) {
            // La existencia del ERP no alcanza: lo que falta va al último lote asignado (o al
            // que mandó SEPED, o al que vence primero) y el renglón queda en alerta.
            $destino = $plan !== [] ? end($plan) : null;
            $lote = $destino
                ? $disponibles->get(self::clave($destino['lote'], $destino['deposito']))
                : ($disponibles->firstWhere('lote', trim((string) $renglon->lote)) ?? $disponibles->first());
            $tomar($lote, $restante);
        }

        $ahora = Carbon::now();
        DB::table('sides_pedren_lote')->where('id_pedido', $pedidoId)->where('item', $item)->delete();
        DB::table('sides_pedren_lote')->insert(array_map(fn (array $fila) => $fila + [
            'id_pedido' => $pedidoId,
            'item' => $item,
            'codisb' => $renglon->codisb,
            'codprod' => $renglon->codprod,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ], array_values($plan)));

        $principal = reset($plan);
        $operacion = ['lote' => $principal['lote'], 'feclote' => $principal['feclote']];
        if ($principal['deposito'] !== '') {
            $operacion['deposito'] = $principal['deposito'];
        }
        if ($faltante || count($plan) > 1) {
            $operacion['alertalote'] = 1;
        }
        DB::table('sides_pedren_operacion')->where('id_pedido', $pedidoId)->where('item', $item)->update($operacion);

        return self::formatear(array_values($plan));
    }

    /**
     * El operario dice de qué lote salió todo el renglón (cambio manual en packing).
     *
     * @return array{lote: string, vence: string, deposito: string, cantidad: int}
     */
    public function fijar(int $pedidoId, int $item, string $clave, int $cantidad): array
    {
        $renglon = DB::table('pedren')->where('id', $pedidoId)->where('item', $item)->first(['codisb', 'codprod', 'listalote']);
        $lote = $renglon
            ? $this->disponibles($renglon->codisb, $renglon->codprod, $renglon->listalote, $pedidoId, $item, true)->firstWhere('clave', $clave)
            : null;

        if (! $lote) {
            throw new LoteNoDisponible('Ese lote no está disponible para el producto.');
        }
        if ($cantidad > $lote['libre']) {
            throw new LoteNoDisponible("La cantidad a despachar ({$cantidad}) supera lo libre del lote {$lote['lote']} ({$lote['libre']}).");
        }

        DB::table('sides_pedren_lote')->where('id_pedido', $pedidoId)->where('item', $item)->delete();
        $fila = ['lote' => $lote['lote'], 'feclote' => $lote['feclote'], 'deposito' => $lote['deposito'], 'cantidad' => $cantidad];
        if ($cantidad > 0) {
            DB::table('sides_pedren_lote')->insert($fila + [
                'id_pedido' => $pedidoId, 'item' => $item, 'codisb' => $renglon->codisb, 'codprod' => $renglon->codprod,
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
        }

        $operacion = ['lote' => $lote['lote'], 'feclote' => $lote['feclote']];
        if ($lote['deposito'] !== '') {
            $operacion['deposito'] = $lote['deposito'];
        }
        DB::table('sides_pedren_operacion')->where('id_pedido', $pedidoId)->where('item', $item)->update($operacion);

        return self::formatear([$fila])[0];
    }

    /**
     * Lotes asignados a los renglones de un pedido.
     *
     * @return Collection<int, list<array{lote: string, vence: string, deposito: string, cantidad: int}>> por item
     */
    public function delPedido(int $pedidoId): Collection
    {
        return DB::table('sides_pedren_lote')->where('id_pedido', $pedidoId)->orderBy('item')->orderBy('id')->get()
            ->groupBy(fn ($fila) => (int) $fila->item)
            ->map(fn (Collection $filas) => self::formatear($filas->map(fn ($f) => (array) $f)->all()));
    }

    /**
     * Lotes que le tocarían a cada renglón pendiente si se pickeara ahora, en el orden dado
     * (no compromete nada). Los ya revisados devuelven lo asignado.
     *
     * @param  iterable<object>  $renglones  con item, codprod, cantidad, cantdesp, listalote y numped (o el pedido dado)
     * @return array<string, list<array{lote: string, vence: string, deposito: string, cantidad: int}>> por "pedido|item"
     */
    public function sugerir(string $codisb, iterable $renglones, ?int $pedidoId = null): array
    {
        $renglones = collect($renglones);
        $pedidos = $renglones->map(fn ($r) => (int) ($r->numped ?? $pedidoId))->unique()->all();
        $asignados = DB::table('sides_pedren_lote')->whereIn('id_pedido', $pedidos)->orderBy('id')->get()
            ->groupBy(fn ($f) => $f->id_pedido.'|'.$f->item);

        $libres = [];
        $resultado = [];
        foreach ($renglones as $renglon) {
            $clave = ((int) ($renglon->numped ?? $pedidoId)).'|'.((int) $renglon->item);

            if ((int) $renglon->cantdesp >= 0) {
                $resultado[$clave] = self::formatear(($asignados->get($clave) ?? collect())->map(fn ($f) => (array) $f)->all());

                continue;
            }

            $codprod = (string) $renglon->codprod;
            $libres[$codprod] ??= $this->disponibles($codisb, $codprod, $renglon->listalote ?? null)->all();

            $plan = [];
            $restante = (int) $renglon->cantidad;
            foreach ($libres[$codprod] as $i => $lote) {
                if ($restante <= 0) {
                    break;
                }
                $unidades = $lote['vencido'] ? 0 : min($restante, $lote['libre']);
                if ($unidades > 0) {
                    $plan[] = ['lote' => $lote['lote'], 'feclote' => $lote['feclote'], 'deposito' => $lote['deposito'], 'cantidad' => $unidades];
                    $libres[$codprod][$i]['libre'] -= $unidades;
                    $restante -= $unidades;
                }
            }
            if ($restante > 0 && $plan !== []) {
                $plan[count($plan) - 1]['cantidad'] += $restante;
            }

            $resultado[$clave] = self::formatear($plan);
        }

        return $resultado;
    }

    /** "A01 (4) · B02 (6)" para mostrar o entregar en un solo texto. */
    public static function texto(array $lotes): string
    {
        return collect($lotes)->map(fn (array $l) => "{$l['lote']} ({$l['cantidad']})")->implode(' · ');
    }

    /** Reparto en el formato de pedren.listalote: "lote_vencimiento_cantidad_deposito;". */
    public static function listalote(array $lotes, string $codprod): string
    {
        return collect($lotes)->map(fn (array $l) => "{$l['lote']}_{$l['vence']}_{$l['cantidad']}_{$l['deposito']}_{$codprod};")->implode('');
    }

    /** @return array<string, int> comprometido por clave de lote */
    private function comprometido(string $codisb, string $codprod, ?int $excluirPedido, ?int $excluirItem): array
    {
        $consulta = DB::table('sides_pedren_lote as pl')
            ->join('pedido', 'pedido.id', '=', 'pl.id_pedido')
            ->join('sides_pedren_operacion as op', function ($join) {
                $join->on('op.id_pedido', '=', 'pl.id_pedido')->on('op.item', '=', 'pl.item');
            })
            ->where('pl.codisb', $codisb)
            ->where('pl.codprod', $codprod)
            ->whereIn('pedido.estado', self::ESTADOS_COMPROMETEN)
            ->where('op.cantdesp', '>', 0);

        if ($excluirPedido !== null) {
            $consulta->where(function ($q) use ($excluirPedido, $excluirItem) {
                $q->where('pl.id_pedido', '<>', $excluirPedido);
                if ($excluirItem !== null) {
                    $q->orWhere('pl.item', '<>', $excluirItem);
                }
            });
        }

        return $consulta->get(['pl.lote', 'pl.deposito', 'pl.cantidad'])
            ->groupBy(fn ($f) => self::clave((string) $f->lote, (string) $f->deposito))
            ->map(fn (Collection $filas) => (int) $filas->sum('cantidad'))
            ->all();
    }

    private static function clave(string $lote, ?string $deposito): string
    {
        return trim($lote).'|'.trim((string) $deposito);
    }

    /** @return list<array{lote: string, vence: string, deposito: string, cantidad: int}> */
    private static function formatear(array $filas): array
    {
        return array_values(array_map(fn (array $f) => [
            'lote' => (string) $f['lote'],
            'vence' => RenglonesPedido::limpiarFecha($f['feclote'] ?? ''),
            'deposito' => (string) ($f['deposito'] ?? ''),
            'cantidad' => (int) $f['cantidad'],
        ], $filas));
    }

    /** Fechas de lote como las manda el ERP: "2028-04-01 11:00:00" o "4/1/2028 12:00:00 AM". */
    private static function fecha(?string $texto): ?Carbon
    {
        $texto = trim((string) $texto);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $texto, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3])->startOfDay();
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $texto, $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
            return Carbon::create((int) $m[3], (int) $m[1], (int) $m[2])->startOfDay();
        }

        return null;
    }
}
