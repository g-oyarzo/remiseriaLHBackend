<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoViaje;
use App\Enums\MetodoPago;
use App\Http\Controllers\Controller;
use App\Models\Viaje;
use App\Support\Dinero;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * BK-04 / BACK-006 (2026-12-01): resumen de actividad del propio conductor.
 *
 * Cuenta los viajes finalizados del período (por `finalizado_en`) y suma
 * los cobros confirmados de esos viajes. Es lo cobrado al pasajero, no la
 * ganancia neta del conductor (no hay liquidaciones en el sistema).
 */
class ResumenConductorController extends Controller
{
    private const RANGO_MAXIMO_DIAS = 366;

    #[OA\Get(
        path: '/conductor/resumen',
        summary: 'Resumen de viajes y cobros del conductor autenticado',
        description: 'Por defecto, el día de hoy. Rango máximo 366 días. monto_cobrado suma pagos confirmados de viajes finalizados del período.',
        tags: ['Conductor'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'desde', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'hasta', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'OK.', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'desde', type: 'string', format: 'date'),
                    new OA\Property(property: 'hasta', type: 'string', format: 'date'),
                    new OA\Property(property: 'viajes_finalizados', type: 'integer'),
                    new OA\Property(property: 'monto_cobrado', type: 'string', example: '12500.00'),
                    new OA\Property(property: 'por_metodo_pago', type: 'object'),
                    new OA\Property(property: 'calificacion_promedio', type: 'number', nullable: true),
                ]),
            ])),
            new OA\Response(response: 422, description: 'Fechas inválidas o rango mayor a 366 días.'),
        ],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ]);

        $zona = (string) config('app.timezone');
        $hoy = CarbonImmutable::now($zona)->toDateString();
        $desde = CarbonImmutable::parse($validated['desde'] ?? ($validated['hasta'] ?? $hoy), $zona)->startOfDay();
        $hasta = CarbonImmutable::parse($validated['hasta'] ?? $hoy, $zona)->endOfDay();

        if ($hasta->lessThan($desde)) {
            throw ValidationException::withMessages(['hasta' => ['La fecha final debe ser posterior a la inicial.']]);
        }
        if ($desde->diffInDays($hasta) > self::RANGO_MAXIMO_DIAS) {
            throw ValidationException::withMessages(['desde' => ['El rango no puede superar '.self::RANGO_MAXIMO_DIAS.' días.']]);
        }

        $viajes = Viaje::query()
            ->with('pago')
            ->where('conductor_id', $request->user()->persona_id)
            ->where('estado', EstadoViaje::Finalizado)
            ->whereBetween('finalizado_en', [$desde, $hasta])
            ->get();

        $porMetodo = array_fill_keys(array_column(MetodoPago::cases(), 'value'), 0);
        $total = 0;

        foreach ($viajes as $viaje) {
            $pago = $viaje->pago;
            if ($pago === null || $pago->estado !== EstadoPago::Confirmado) {
                continue;
            }
            $centavos = Dinero::aCentavos((string) $pago->monto);
            $total += $centavos;
            $porMetodo[$pago->metodo_pago->value] += $centavos;
        }

        $calificacion = $viajes->whereNotNull('calificacion')->avg('calificacion');

        return response()->json(['data' => [
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'viajes_finalizados' => $viajes->count(),
            'monto_cobrado' => Dinero::desdeCentavos($total),
            'por_metodo_pago' => array_map(fn (int $c): string => Dinero::desdeCentavos($c), $porMetodo),
            'calificacion_promedio' => $calificacion !== null ? round((float) $calificacion, 2) : null,
        ]]);
    }
}
