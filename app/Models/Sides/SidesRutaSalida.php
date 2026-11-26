<?php

namespace App\Models\Sides;

use Illuminate\Database\Eloquent\Model;

/**
 * Programación de días de salida por ruta de una droguería.
 *
 * Se guarda por (codisb, ruta) de forma independiente al módulo opcional `rutas` (sides_rutas),
 * así funciona en todas las droguerías usando la ruta que traen los pedidos desde SEPED.
 */
class SidesRutaSalida extends Model
{
    protected $table = 'sides_ruta_salida';

    protected $fillable = [
        'codisb',
        'ruta',
        'dias_semana',
        'fecha_puntual',
        'actualizado_por',
    ];

    protected $casts = [
        'dias_semana' => 'array',
        'fecha_puntual' => 'date:Y-m-d',
    ];
}
