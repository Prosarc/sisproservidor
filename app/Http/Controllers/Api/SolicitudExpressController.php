<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\SolicitudExpress;
use App\SedeExpress;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Services\CreateSolicitudExpressService;

class SolicitudExpressController extends Controller
{
    public function tiposResiduo($idSolicitud)
    {
        $filas = SolicitudExpress::where('idSolicitud', (int) $idSolicitud)
            ->orderBy('id')
            ->get(['tipoResiduo']);

        if ($filas->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontraron registros para ese idSolicitud',
            ], 404);
        }

        $residuos = [];
        foreach ($filas as $fila) {
            foreach (explode(',', (string) $fila->tipoResiduo) as $residuo) {
                $residuo = trim($residuo);
                if ($residuo !== '' && !in_array($residuo, $residuos, true)) {
                    $residuos[] = $residuo;
                }
            }
        }

        return response()->json([
            'success' => true,
            'idSolicitud' => (int) $idSolicitud,
            'data' => [
                'tipoResiduo' => implode(', ', $residuos),
            ],
        ]);
    }

    /**
     * Endpoint unificado de solicitudes express.
     * Crea una solicitud o actualiza sus datos y tipos de residuo.
     */
    public function solicitud(Request $request)
    {
        try {
            log::info('Esta es la información que esta llegando: ', $request->all());
            $idSolicitud  = $request->input('idSolicitud');
            $tipoResiduo  = $request->input('tipoResiduo');

            Log::info('Solicitud Express recibida desde Wati', [
                'idSolicitud' => $idSolicitud,
                'tipoResiduo' => $tipoResiduo,
                'peso' => $request->input('peso'),
            ]);

            $sinIdSolicitud = !$idSolicitud || !is_numeric($idSolicitud) || $idSolicitud == '@idSolicitud';

            // Compatibilidad con solicitudes provisionales creadas antes de este cambio.
            $placeholder = $sinIdSolicitud ? null
                : SolicitudExpress::where('id', (int) $idSolicitud)->where('idSolicitud', 0)->first();
            if ($placeholder && SolicitudExpress::where('idSolicitud', (int) $idSolicitud)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'El identificador corresponde a una solicitud y a una fila provisional; no se puede resolver con seguridad.',
                ], 409);
            }

            // Crear la solicitud o agregar un residuo a una solicitud existente.
            if ($tipoResiduo || $sinIdSolicitud) {
                if ($tipoResiduo === '@residuo') {
                    return response()->json([
                        'success' => false,
                        'message' => 'tipoResiduo debe contener un residuo real.',
                    ], 422);
                }

                $datos = [];
                if ($tipoResiduo) {
                    $datos['tipoResiduo'] = trim($tipoResiduo);
                    if ($datos['tipoResiduo'] === '' || mb_strlen($datos['tipoResiduo']) > 100) {
                        return response()->json([
                            'success' => false,
                            'message' => 'tipoResiduo debe contener entre 1 y 100 caracteres.',
                        ], 422);
                    }
                }

                if ($request->has('idCliente')) {
                    $idCliente = $this->idNumerico($request->input('idCliente'));
                    if ($idCliente === null) {
                        return response()->json([
                            'success' => false,
                            'message' => 'idCliente debe ser un ID numérico real; no envíes variables sin reemplazar.',
                        ], 422);
                    }
                    $datos['idCliente'] = $idCliente;
                }
                if ($request->filled('idSede')) {
                    if ($this->idNumerico($request->input('idSede')) === null) {
                        return response()->json([
                            'success' => false,
                            'message' => 'idSede debe ser una opción numérica real; no envíes variables sin reemplazar.',
                        ], 422);
                    }
                    $this->aplicarSede($request->input('idSede'), $datos['idCliente'] ?? null, $datos);
                }
                if ($request->has('localidad'))        $datos['localidad']        = $request->input('localidad');
                if ($request->has('estado'))           $datos['estado']           = $request->input('estado');
                if ($request->has('RequiereContrato')) $datos['RequiereContrato'] = $request->input('RequiereContrato');
                if ($request->has('peso')) {
                    $parsed = $this->parsearPesoYPrecio($request->input('peso'));
                    $datos['peso']   = $parsed['peso'];
                    $datos['precio'] = $parsed['precio'];
                }

                $guardar = function () use ($sinIdSolicitud, $idSolicitud, $placeholder, $datos) {
                    if ($sinIdSolicitud) {
                        $datos['idSolicitud'] = 0;
                        $base = SolicitudExpress::create($datos);
                        $base->update(['idSolicitud' => $this->siguienteIdSolicitud()]);
                        return $base->fresh();
                    }

                    $base = SolicitudExpress::where('idSolicitud', (int) $idSolicitud)
                        ->orderBy('id')->lockForUpdate()->first();
                    if (!$base && $placeholder) {
                        $base = SolicitudExpress::where('id', $placeholder->id)
                            ->where('idSolicitud', 0)->lockForUpdate()->first();
                        if ($base) {
                            // En SQLite, adquirir el bloqueo de escritura antes de calcular el ID.
                            if (DB::connection()->getDriverName() === 'sqlite') {
                                DB::table('solicitudes_express')->where('id', $base->id)->update(['idSolicitud' => 0]);
                            }
                            $datos['idSolicitud'] = $this->siguienteIdSolicitud();
                        }
                    }
                    if (!$base) {
                        return null;
                    }

                    if (isset($datos['tipoResiduo']) && $base->tipoResiduo) {
                        $residuos = array_map('trim', explode(',', $base->tipoResiduo));
                        if (!in_array($datos['tipoResiduo'], $residuos, true)) {
                            $residuos[] = $datos['tipoResiduo'];
                        }
                        $datos['tipoResiduo'] = implode(', ', $residuos);
                    }
                    if (isset($datos['tipoResiduo']) && mb_strlen($datos['tipoResiduo']) > 100) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Los residuos seleccionados superan el límite de 100 caracteres.',
                        ], 422);
                    }
                    $base->update($datos);
                    return $base->fresh();
                };
                $solicitud = $sinIdSolicitud || $placeholder
                    ? $this->conBloqueoIdentificador($guardar)
                    : DB::transaction($guardar);

                if ($solicitud instanceof \Illuminate\Http\JsonResponse) {
                    return $solicitud;
                }

                if (!$solicitud) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No se encontraron registros para ese idSolicitud',
                    ], 404);
                }

                $idSolicitud = $solicitud->idSolicitud;

                return response()->json([
                    'success'     => true,
                    'message'     => 'Solicitud creada exitosamente',
                    'idSolicitud' => $idSolicitud,
                    'data'        => $solicitud,
                ], 201);
            }

            // UPDATE: no llega tipoResiduo, actualiza todas las filas del idSolicitud
            if (!$idSolicitud || !is_numeric($idSolicitud)) {
                return response()->json([
                    'success' => false,
                    'message' => 'idSolicitud válido es requerido para actualizar',
                ], 422);
            }

            $idSolicitud = (int) $idSolicitud;
            $datos       = [];
            $filas       = fn () => DB::table('solicitudes_express')->when(
                $placeholder,
                fn ($q) => $q->where('id', $placeholder->id),
                fn ($q) => $q->where('idSolicitud', $idSolicitud)
            );

            if ($request->has('idCliente')) {
                $idCliente = $this->idNumerico($request->input('idCliente'));
                if ($idCliente === null) {
                    return response()->json([
                        'success' => false,
                        'message' => 'idCliente debe ser un ID numérico real; no envíes variables sin reemplazar.',
                    ], 422);
                }
                $datos['idCliente'] = $idCliente;
            }
            if ($request->filled('idSede')) {
                if ($this->idNumerico($request->input('idSede')) === null) {
                    return response()->json([
                        'success' => false,
                        'message' => 'idSede debe ser una opción numérica real; no envíes variables sin reemplazar.',
                    ], 422);
                }
                $idClienteSede = $datos['idCliente']
                    ?? $filas()->value('idCliente');
                $this->aplicarSede($request->input('idSede'), $idClienteSede, $datos);
            }
            if ($request->has('localidad'))        $datos['localidad']        = $request->input('localidad');
            if ($request->has('estado'))           $datos['estado']           = $request->input('estado');
            if ($request->has('RequiereContrato')) $datos['RequiereContrato'] = $request->input('RequiereContrato');
            if ($request->has('peso')) {
                $parsed = $this->parsearPesoYPrecio($request->input('peso'));
                $datos['peso']   = $parsed['peso'];
                $datos['precio'] = $parsed['precio'];
            }

            if (empty($datos)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se recibió ningún campo para actualizar',
                ], 422);
            }

            if (!$filas()->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontraron registros para ese idSolicitud',
                ], 404);
            }

            $afectados = $filas()->update($datos);

            /* if (isset($datos['estado']) && $datos['estado'] === 'Pagado') {
                try {
                    log::info('Creando SolicitudServicio para idSolicitud API: ' . $idSolicitud);
                    $service = new CreateSolicitudExpressService();
                    $solicitudServicio = $service->createSolicitud($datos, $idSolicitud);
                    return response()->json([
                        'success'     => true,
                        'message'     => 'Solicitud programada correctamente',
                        'idSolicitud' => $idSolicitud,
                        'fecha'        => $solicitudServicio->ProgVehFecha ?? null,
                    ], 200);
                } catch (\Exception $e) {
                    Log::error('Error al crear SolicitudServicio: ' . $e->getMessage());
                    return response()->json([
                        'success' => false,
                        'message' => 'Error interno al procesar la solicitud: ' . $e->getMessage(),
                    ], 500);
                }
            } */

            // Wati corta el valor en "<"; se expone una versión sin ese carácter.
            if (isset($datos['peso'])) {
                $datos['pesoTexto'] = trim(preg_replace('/\s+/', ' ', str_replace('<', 'Menos de', $datos['peso'])));
            }

            return response()->json([
                'success'     => true,
                'message'     => 'Solicitud actualizada correctamente',
                'idSolicitud' => $idSolicitud,
                'data'        => $datos,
            ], 200);

        } catch (Exception $e) {
            Log::error('Error en solicitud unificada: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error interno al procesar la solicitud',
            ], 500);
        }
    }

    private function siguienteIdSolicitud(): int
    {
        return max(
            (int) DB::table('solicitudes_express')->max('idSolicitud'),
            (int) DB::table('solicitudes_express')->max('id')
        ) + 1;
    }

    private function conBloqueoIdentificador(callable $guardar)
    {
        $conexion = DB::connection();
        $driver = $conexion->getDriverName();
        if ($driver === 'sqlite') {
            return DB::transaction($guardar);
        }
        if ($driver !== 'mysql') {
            throw new \RuntimeException('El bloqueo de solicitudes express requiere MySQL o SQLite.');
        }

        $nombre = 'solicitud_express_' . sha1($conexion->getDatabaseName());
        $bloqueo = $conexion->selectOne('SELECT GET_LOCK(?, 10) AS adquirido', [$nombre]);
        if ((int) $bloqueo->adquirido !== 1) {
            throw new \RuntimeException('No se pudo adquirir el bloqueo para crear la solicitud.');
        }

        try {
            return DB::transaction($guardar);
        } finally {
            $resultado = $conexion->selectOne('SELECT RELEASE_LOCK(?) AS liberado', [$nombre]);
            if ((int) $resultado->liberado !== 1) {
                Log::error('No se pudo liberar el bloqueo de solicitudes express.');
            }
        }
    }

    /**
     * Guarda el idSede en la solicitud y, si la sede tiene localidad, la copia
     * como localidad de recolección (un `localidad` explícito en el request la
     * sobreescribe luego porque se procesa después). Si la sede no existe, se
     * guarda 0 (la solicitud usa la dirección del cliente).
     *
     * Wati envía el número de "opcion" (1..N) que verificarNit mostró en el
     * listado de sedes, no el id real de sedes_express, así que se resuelve
     * contra las sedes del cliente en el mismo orden (por id) que formatearSedes().
     */
    private function aplicarSede($idSede, $idCliente, array &$datos): void
    {
        $opcion = (int) $idSede;
        $sede   = null;

        if ($idCliente && $opcion > 0) {
            $sede = SedeExpress::where('idClienteExpress', $idCliente)
                ->orderBy('id')
                ->get()
                ->values()
                ->get($opcion - 1);
        } else {
            // Sin idCliente no se puede mapear la opción con seguridad: no
            // buscar por PK global, se cruzaría con la sede de otro cliente.
            Log::warning('aplicarSede: no se pudo resolver idCliente para mapear la opción de sede', [
                'opcion' => $opcion,
            ]);
        }

        $datos['idSede'] = $sede ? $sede->id : 0;

        if ($sede && $sede->localidad) {
            $datos['localidad'] = $sede->localidad;
        }
    }

    private function idNumerico($valor): ?int
    {
        if ($valor === null || $valor === '' || !is_numeric($valor)) {
            return null;
        }

        $id = (int) $valor;
        return $id > 0 ? $id : null;
    }

     private function calcularPrecio(string $peso): int|string
    {
        // Opcion numerica (Wati envia "1", "2", etc.)
        if (is_numeric(trim($peso))) {
            return $this->parsearPesoYPrecio($peso)['precio'];
        }

        // Nuevo formato (con o sin prefijo): "Microgenerador < 12 Kg - $60.000"
        if (preg_match('/\$\s*([\d.]+)/', $peso, $m)) {
            return (int) str_replace('.', '', $m[1]);
        }

        // Formato antiguo: "Menos de 20 kg"
        $mapa = [
            'menos de 12 kg'  => 60000,
            'menos de 20 kg'  => 80000,
            'menos de 40 kg'  => 115000,
            'menos de 60 kg'  => 150000,
            'menos de 100 kg' => 240000,
            'menos de 150 kg' => 342000,
        ];

        return $mapa[strtolower(trim($peso))] ?? 'Precio no definido';
    }
    /*
     * Parsea el peso recibido y devuelve [peso, precio].
     * Soporta 3 formatos: opcion numerica, texto nuevo Wati, texto antiguo.
     */
     private function parsearPesoYPrecio(string $peso): array
    {
        $peso = trim($peso);

        // Formato: opcion numerica "2"
        if (is_numeric($peso)) {
            $opciones = [
                1 => ['peso' => 'Menos de 12 kg',  'precio' => 60000],
                2 => ['peso' => 'Menos de 20 kg',  'precio' => 80000],
                3 => ['peso' => 'Menos de 40 kg',  'precio' => 115000],
                4 => ['peso' => 'Menos de 60 kg',  'precio' => 150000],
                5 => ['peso' => 'Menos de 100 kg', 'precio' => 240000],
                6 => ['peso' => 'Menos de 150 kg', 'precio' => 342000],
                7 => ['peso' => 'Mas de 200 kg',   'precio' => 'Precio no definido'],
            ];
            $opcion = (int) $peso;
            if (isset($opciones[$opcion])) {
                return $opciones[$opcion];
            }
            return ['peso' => $peso, 'precio' => 'Precio no definido'];
        }

        // Formato nuevo (con o sin prefijo): "2. ... - $80.000" o "... - $80.000"
        if (preg_match('/^(?:\d+\.\s*)?(.+?)\s*-\s*\$\s*([\d.]+)\s*$/u', $peso, $m)) {
            $precioNum = (int) str_replace('.', '', $m[2]);
            return ['peso' => trim($m[1]), 'precio' => $precioNum];
        }

        // Formato antiguo: "Menos de 20 kg"
        return ['peso' => $peso, 'precio' => $this->calcularPrecio($peso)];
    }
}
