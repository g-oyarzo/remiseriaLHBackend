<?php

declare(strict_types=1);

namespace App\Services\Viajes;

use App\Enums\EstadoViaje;
use App\Enums\TipoViaje;
use App\Events\ViajeListoParaDespacho;
use App\Jobs\DespacharReservaJob;
use App\Models\Cliente;
use App\Models\Viaje;
use App\Services\Cotizacion\CotizacionesEmitidas;
use App\Services\Cotizacion\CotizacionNoDisponible;
use App\Services\Cotizacion\CotizacionNoUtilizable;
use App\Services\Cotizacion\CotizadorService;
use App\Support\Dinero;
use Illuminate\Support\Facades\DB;

/**
 * Registro de solicitudes inmediatas (CU 01), reservas (CU 09) y viajes
 * cargados por teléfono (CU 10).
 *
 * La cotización se calcula siempre en el servidor (nunca se confía en un
 * monto enviado por el cliente): o bien se usa una cotización emitida y
 * vigente de la misma cuenta (precio cerrado), o bien se cotiza en el
 * momento, fuera de la transacción para no mantenerla abierta mientras se
 * espera al servicio de mapas. El viaje guarda el snapshot de la cotización.
 */
final class RegistroViajeService
{
    public function __construct(
        private readonly CotizadorService $cotizador,
        private readonly CotizacionesEmitidas $cotizaciones,
    ) {}

    /**
     * @throws CotizacionNoDisponible
     * @throws CotizacionDesactualizada
     * @throws CotizacionNoUtilizable
     * @throws ViajeActivoExistente
     */
    public function registrar(DatosSolicitud $datos): Viaje
    {
        $esReserva = $datos->fechaReserva !== null;
        $cotizacion = null;

        // Control previo (sin bloqueo) para no gastar cuota del servicio de
        // mapas en una solicitud que se va a rechazar; el control definitivo
        // se repite dentro de la transacción.
        $this->rechazarSiTieneViajeActivo($datos, $esReserva);

        // Sin cotización emitida se cotiza en el momento (fuera de la
        // transacción, por la llamada al servicio de mapas).
        if ($datos->cotizacionId === null) {
            $cotizacion = $this->cotizador->cotizar($datos->origen, $datos->destino, esReserva: $esReserva);

            // Si el cliente envió el monto que aceptó, debe coincidir al
            // centavo con la cotización vigente; si no, se le devuelve la nueva.
            if ($datos->montoConfirmado !== null
                && Dinero::aCentavos($datos->montoConfirmado) !== Dinero::aCentavos($cotizacion->monto)) {
                throw new CotizacionDesactualizada($cotizacion);
            }
        }

        $viaje = DB::transaction(function () use ($datos, $cotizacion, $esReserva): Viaje {
            // Revisión 2026-12-04: dos solicitudes simultáneas del mismo
            // pasajero se serializan con el bloqueo de su fila de cliente.
            $this->rechazarSiTieneViajeActivo($datos, $esReserva, bloquear: true);

            $atributosCotizacion = $cotizacion?->atributosViaje()
                ?? $this->cotizaciones->consumir($datos->cotizacionId, (int) $datos->cuentaId, $datos->origen, $datos->destino, $esReserva);

            $viaje = Viaje::query()->create([
                'cliente_id' => $datos->clienteId,
                'origen' => $datos->origen,
                'destino' => $datos->destino,
                'origen_localidad' => $datos->direccionOrigen['localidad'] ?? null,
                'origen_calle' => $datos->direccionOrigen['calle'] ?? null,
                'origen_numero' => $datos->direccionOrigen['numero'] ?? null,
                'destino_localidad' => $datos->direccionDestino['localidad'] ?? null,
                'destino_calle' => $datos->direccionDestino['calle'] ?? null,
                'destino_numero' => $datos->direccionDestino['numero'] ?? null,
                'estado' => $esReserva ? EstadoViaje::Reservado : EstadoViaje::Solicitado,
                'tipo' => $esReserva ? TipoViaje::Programado : TipoViaje::Actual,
                'metodo_pago' => $datos->metodoPago,
                'canal' => $datos->canal,
                'registrado_por_persona_id' => $datos->registradoPorPersonaId,
                'fecha_viaje' => $datos->fechaReserva ?? now(),
                'despachado_en' => $esReserva ? null : now(),
            ] + $atributosCotizacion);

            if ($datos->cotizacionId !== null) {
                $this->cotizaciones->vincularViaje($datos->cotizacionId, $viaje->id);
            }

            if ($esReserva) {
                // Recordatorio para el inicio de la ventana de despacho; se
                // encola recién al confirmar la transacción (afterCommit).
                DespacharReservaJob::dispatch($viaje->id)->delay(
                    $datos->fechaReserva->copy()->subMinutes((int) config('remiseria.ventana_despacho_programados_minutos')),
                );
            } else {
                ViajeListoParaDespacho::dispatch($viaje->id);
            }

            return $viaje;
        });

        return $viaje->refresh();
    }

    /**
     * Revisión 2026-12-04 (pruebas de la app): el pasajero no puede pedir un
     * viaje inmediato desde la app si ya tiene uno solicitado, aceptado o en
     * curso. Antes solo lo impedía la interfaz de la app. No aplica a las
     * reservas ni a la carga telefónica del administrador (la central puede
     * pedir dos autos para el mismo cliente).
     *
     * @throws ViajeActivoExistente
     */
    private function rechazarSiTieneViajeActivo(DatosSolicitud $datos, bool $esReserva, bool $bloquear = false): void
    {
        if ($esReserva || $datos->canal !== 'app') {
            return;
        }

        if ($bloquear) {
            Cliente::query()->lockForUpdate()->find($datos->clienteId);
        }

        $activo = Viaje::query()
            ->where('cliente_id', $datos->clienteId)
            ->whereIn('estado', [EstadoViaje::Solicitado, EstadoViaje::Aceptado, EstadoViaje::EnCurso])
            ->orderByDesc('id')
            ->value('id');

        if ($activo !== null) {
            throw new ViajeActivoExistente((int) $activo);
        }
    }
}
