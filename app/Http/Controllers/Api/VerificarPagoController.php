<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\DescargarDocumentosWati;
use App\Jobs\VerificarPagoWati;
use App\SolicitudServicio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\CreateSolicitudExpressService;

class VerificarPagoController extends Controller
{
    public function verificar(Request $request)
    {
        log::info('VerificarPago recibido', ['body' => $request->all()]);
        $bsuid       = trim((string) $request->input('bsuid'));
        $telefono    = trim((string) $request->input('numberPhone'));
        // WATI deja la variable literal ({{BSUID}}) cuando el contacto no la tiene
        $esVacio     = fn (string $v) => $v === '' || (bool) preg_match('/^\{\{.*\}\}$|^@/', $v);
        $numberPhone = !$esVacio($bsuid) ? $bsuid : (!$esVacio($telefono) ? $telefono : null);
        $monto       = $request->input('monto');
        // Margen de días aceptado para la fecha del comprobante (0 = solo hoy)
        $diasMargen  = (int) $request->input('diasMargen', 30);
        $idSolicitud = $request->input('idSolicitud');

        Log::info('VerificarPago iniciado', ['phone' => $numberPhone, 'monto' => $monto, 'diasMargen' => $diasMargen, 'idSolicitud' => $idSolicitud]);

        if (!$numberPhone) {
            Log::warning('VerificarPago: falta numberPhone y bsuid', ['body' => array_keys($request->all())]);
            return response()->json(['error' => 'numberPhone o bsuid es requerido'], 422);
        }

        $idSolicitud = $request->input('idSolicitud');
        if ($idSolicitud !== null && (!ctype_digit((string) $idSolicitud) || (int) $idSolicitud <= 0)) {
            return response()->json(['error' => 'idSolicitud debe ser un identificador válido'], 422);
        }

        // Nuevo ciclo de verificación: limpiar marcador y resultado anterior
        $phoneLimpio = VerificarPagoWati::claveIdentificador($numberPhone);
        $marcador    = storage_path('app/verificaciones/' . $phoneLimpio . '.saved');
        $resultado   = storage_path('app/verificaciones/' . $phoneLimpio . '.json');
        if (file_exists($marcador)) {
            @unlink($marcador);
        }
        if (file_exists($resultado)) {
            @unlink($resultado);
        }

        $job = new VerificarPagoWati($numberPhone, $monto, $diasMargen, $idSolicitud === null ? null : (int) $idSolicitud);
        $job->handle();
        log::info('VerificarPago retorna: ', ['job' => json_encode($job)]);

        return response()->json(['ok' => true], 200);
    }

    public function resultado(Request $request, string $phone)
    {
        // Disparar internamente el guardado del/los comprobante(s) de pago en el proyecto,
        // se acepte o se rechace el pago. Usa el mismo flujo que el endpoint de documentos.
        $this->guardarComprobantes($request, $phone);

        $archivo = storage_path('app/verificaciones/' . VerificarPagoWati::claveIdentificador($phone) . '.json');

        if (!file_exists($archivo)) {
            return response()->json([
                'ok'      => false,
                'mensaje' => 'Estamos verificando tu pago, espera unos segundos...',
            ]);
        }

        $resultado = json_decode(file_get_contents($archivo), true);
        if (!is_array($resultado)) {
            Log::error('resultado-pago: resultado de verificación inválido', ['phone' => $phone]);
            return response()->json(['success' => false, 'message' => 'El resultado de pago no es válido'], 500);
        }

        $respuesta = VerificarPagoWati::enriquecerResultado(
            $resultado,
            $request->input('monto')
        );

        if ($respuesta['ok'] && $request->filled('idCliente')) {
            $idCliente = $request->input('idCliente');
            $idSolicitud = $resultado['idSolicitud'] ?? null;
            if (!ctype_digit((string) $idCliente) || (int) $idCliente <= 0
                || !is_int($idSolicitud) || $idSolicitud <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Se requiere un idCliente válido y verificar el pago con idSolicitud.',
                ], 422);
            }

            $idCliente = (int) $idCliente;
            $slug = hash('sha256', 'solicitud-express:' . $idSolicitud);
            try {
                $solicitudServicio = DB::transaction(function () use ($idCliente, $idSolicitud, $slug) {
                    $datos = DB::table('solicitudes_express')
                        ->where('idSolicitud', $idSolicitud)
                        ->where('idCliente', $idCliente)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();

                    if (!$datos) {
                        return response()->json([
                            'success' => false,
                            'message' => 'La solicitud no existe o no pertenece al cliente.',
                        ], 404);
                    }
                    if (!$datos->tipoResiduo || trim($datos->tipoResiduo) === '') {
                        return response()->json([
                            'success' => false,
                            'message' => 'La solicitud no tiene residuos registrados.',
                        ], 422);
                    }

                    $existente = SolicitudServicio::where('SolSerSlug', $slug)->first();
                    if ($existente) {
                        if ($existente->SolSerDelete) {
                            return response()->json([
                                'success' => false,
                                'message' => 'El servicio asociado a la solicitud fue eliminado.',
                            ], 409);
                        }
                        return $existente;
                    }

                    return app(CreateSolicitudExpressService::class)->createSolicitud($idCliente, (int) $datos->id, $slug);
                });
                if ($solicitudServicio instanceof \Illuminate\Http\JsonResponse) {
                    return $solicitudServicio;
                }
            } catch (\Throwable $e) {
                Log::error('Error al crear SolicitudServicio: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'message' => 'Error interno al procesar la solicitud: ' . $e->getMessage(),
                ], 500);
            }
            $fechaProgramada = $this->obtenerFechaProgramada((int) $solicitudServicio->ID_SolSer);
            $respuesta['fecha_programada'] = $fechaProgramada;

            if ($fechaProgramada) {
                $respuesta['mensaje'] .= ' Tu solicitud fue programada para el ' . $fechaProgramada . '.';
            }
        }

        return response()->json($respuesta);
    }

    /**
     * Descarga y guarda el/los comprobante(s) de pago que el contacto envió por Wati.
     */
    private function guardarComprobantes(Request $request, string $phone): void
    {
        try {
            // Idempotencia: solo guardar una vez por ciclo de verificación (resultado-pago es polleado)
            $phoneLimpio = VerificarPagoWati::claveIdentificador($phone);
            $marcador    = storage_path('app/verificaciones/' . $phoneLimpio . '.saved');
            if (file_exists($marcador)) {
                return;
            }

            // El comprobante se archiva en la carpeta del cliente: documentos/{idCliente}/año/mes.
            // Wati DEBE enviar idCliente en la llamada a resultado-pago (?idCliente=17).
            $idCliente = $request->input('idCliente');
            if (!$idCliente) {
                Log::warning('resultado-pago: no se guarda comprobante, falta idCliente', ['phone' => $phone]);
                return;
            }

            $numberDocument = (int) $request->input('numberDocument', 1);
            $sheet          = (int) $request->input('sheet', 0);
            $minutosAtras   = (int) $request->input('minutosAtras', 10);

            $ahora   = now();
            $mes     = str_pad($ahora->month, 2, '0', STR_PAD_LEFT);
            $carpeta = public_path('documentos/' . $idCliente . '/' . $ahora->year . '/' . $mes);

            if (!file_exists($carpeta)) {
                mkdir($carpeta, 0755, true);
            }

            $timestampLimite = time() - ($minutosAtras * 60);

            $job = new DescargarDocumentosWati(
                $phone,
                $numberDocument,
                $sheet,
                $carpeta,
                $timestampLimite
            );
            $job->handle();

            // Marcar como guardado para no re-descargar en los siguientes polls
            if (!is_dir(dirname($marcador))) {
                mkdir(dirname($marcador), 0755, true);
            }
            file_put_contents($marcador, (string) time());

            Log::info('resultado-pago: comprobante(s) guardados', [
                'phone'          => $phone,
                'idCliente'      => $idCliente,
                'numberDocument' => $numberDocument,
            ]);

        } catch (\Exception $e) {
            Log::error('resultado-pago: error al lanzar guardado de comprobante(s)', [
                'phone' => $phone,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Obtiene la programación vigente del servicio creado para la solicitud.
     */
    private function obtenerFechaProgramada(int $idServicio): ?string
    {
        return DB::table('progvehiculos as programacion')
            ->join('solicitud_servicios as servicio', 'servicio.ID_SolSer', '=', 'programacion.FK_ProgServi')
            ->where('servicio.ID_SolSer', $idServicio)
            ->where('servicio.SolSerDelete', 0)
            ->where('programacion.ProgVehDelete', 0)
            ->orderByDesc('programacion.ID_ProgVeh')
            ->value('programacion.ProgVehFecha');
    }
}
