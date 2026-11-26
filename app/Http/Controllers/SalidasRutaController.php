<?php

namespace App\Http\Controllers;

use App\Services\Rutas\SalidasRutaService;
use App\Support\Monitor\NotificarMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Programación de qué día sale cada ruta de la droguería (días fijos de la semana y/o fecha puntual).
 * Protegido con `permiso:configuracion`; accesible desde Picking, Alcabala de packing, Packing,
 * Batch Picking, Rutas y Configuración.
 */
class SalidasRutaController extends Controller
{
    private const ORIGENES = [
        'picking' => ['Picking', 'picking.index'],
        'retenidos' => ['Alcabala de packing', 'retenidos.index'],
        'packing' => ['Packing', 'packing.index'],
        'batch' => ['Batch Picking', 'batch.index'],
        'monitor' => ['Monitor', 'monitor.index'],
        'rutas' => ['Rutas', 'rutas.index'],
        'configuracion' => ['Configuración', 'configuracion.index'],
    ];

    public function __construct(private readonly SalidasRutaService $salidas)
    {
    }

    public function index(Request $request): View
    {
        $hoy = Carbon::today();
        $volver = $this->origen($request->query('volver'));

        return view('configuracion.salidas-rutas', [
            'rutas' => $this->salidas->rutasDeSucursal($request->user()->codisb, $hoy),
            'hoy' => $hoy,
            'manana' => $hoy->copy()->addDay(),
            'volver' => $volver,
            'volverMeta' => self::ORIGENES[$volver],
        ]);
    }

    public function guardar(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'rutas' => ['nullable', 'array'],
            'rutas.*.ruta' => ['required', 'string', 'max:100'],
            'rutas.*.dias' => ['nullable', 'array'],
            'rutas.*.dias.*' => ['integer', 'between:1,7'],
            'rutas.*.fecha_puntual' => ['nullable', 'date_format:Y-m-d'],
            'volver' => ['nullable', 'string'],
        ], [
            'rutas.*.fecha_puntual.date_format' => 'La fecha puntual debe tener formato AAAA-MM-DD.',
            'rutas.*.dias.*.between' => 'Día de la semana inválido.',
        ]);

        $usuario = $request->user();
        $guardadas = $this->salidas->guardarLote($usuario->codisb, $datos['rutas'] ?? [], $usuario->name);

        NotificarMonitor::cambio($usuario->codisb, 'salidas.guardar');

        $volver = $this->origen($datos['volver'] ?? $request->query('volver'));

        return redirect()
            ->route('salidas.index', ['volver' => $volver])
            ->with('mensaje', $guardadas === 0
                ? 'Programación de salidas actualizada (todas las rutas sin programar).'
                : "Programación guardada ({$guardadas} ".($guardadas === 1 ? 'ruta programada' : 'rutas programadas').').');
    }

    public function agregar(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'ruta' => ['required', 'string', 'max:100'],
            'dias' => ['nullable', 'array'],
            'dias.*' => ['integer', 'between:1,7'],
            'fecha_puntual' => ['nullable', 'date_format:Y-m-d'],
            'volver' => ['nullable', 'string'],
        ], [
            'ruta.required' => 'Escribe el nombre de la ruta.',
            'fecha_puntual.date_format' => 'La fecha puntual debe tener formato AAAA-MM-DD.',
        ]);

        $dias = SalidasRutaService::limpiarDias($datos['dias'] ?? []);
        $fecha = trim((string) ($datos['fecha_puntual'] ?? ''));
        if ($dias === [] && $fecha === '') {
            return back()->withInput()->withErrors(['ruta' => 'Elige al menos un día de la semana o una fecha puntual para la ruta.']);
        }

        $usuario = $request->user();
        $registro = $this->salidas->guardarUna($usuario->codisb, $datos['ruta'], $dias, $fecha ?: null, $usuario->name);

        NotificarMonitor::cambio($usuario->codisb, 'salidas.agregar');

        $volver = $this->origen($datos['volver'] ?? $request->query('volver'));

        return redirect()
            ->route('salidas.index', ['volver' => $volver])
            ->with('mensaje', "Salida programada para la ruta {$registro?->ruta}.");
    }

    private function origen(?string $valor): string
    {
        return array_key_exists((string) $valor, self::ORIGENES) ? (string) $valor : 'picking';
    }
}
