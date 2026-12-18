<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SolicitudExpressController;
use App\Services\CreateSolicitudExpressService;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SolicitudExpressResiduosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('solicitudes_express', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('idSolicitud');
            $table->unsignedBigInteger('idCliente')->nullable();
            $table->unsignedBigInteger('idSede')->default(0);
            $table->string('peso')->nullable();
            $table->string('tipoResiduo', 100)->nullable();
            $table->string('localidad')->nullable();
            $table->string('estado')->nullable();
            $table->string('precio')->nullable();
            $table->string('RequiereContrato')->nullable();
        });
        Schema::create('sedes_express', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('idClienteExpress');
            $table->string('localidad')->nullable();
        });

        DB::table('solicitudes_express')->insert([
            'id' => 89, 'idSolicitud' => 86, 'idCliente' => 7,
            'tipoResiduo' => 'Biosanitarios', 'estado' => 'En proceso',
        ]);
    }

    public function test_flujo_conserva_identificador_y_guarda_residuos_en_una_fila(): void
    {
        DB::table('sedes_express')->insert(['id' => 11, 'idClienteExpress' => 7, 'localidad' => 'comuna oriental']);

        $response = $this->postJson('/api/v1/solicitud', ['idCliente' => '7'])->assertCreated();
        $id = $response->json('idSolicitud');
        $this->assertGreaterThan(89, $id);
        $this->assertSame($id, $response->json('data.idSolicitud'));

        $this->postJson('/api/v1/solicitud', ['idSolicitud' => $id, 'idSede' => '1'])
            ->assertOk()->assertJsonPath('data.idSede', 11);

        foreach (['Biosanitarios', 'Químicos', 'Cortopunzantes', 'Químicos'] as $residuo) {
            $this->postJson('/api/v1/solicitud', [
                'idSolicitud' => $id, 'tipoResiduo' => $residuo, 'estado' => 'En proceso',
            ])->assertCreated()->assertJsonPath('idSolicitud', $id);
        }

        $this->postJson('/api/v1/solicitud', [
            'idSolicitud' => $id, 'peso' => 'Microgenerador < 12 Kg - $60.000',
        ])->assertOk()->assertJsonPath('data.precio', 60000);

        $this->getJson('/api/v1/solicitud/' . $id)
            ->assertOk()
            ->assertJsonPath('idSolicitud', $id)
            ->assertJsonPath('data.tipoResiduo', 'Biosanitarios, Químicos, Cortopunzantes');

        $this->assertDatabaseCount('solicitudes_express', 2);
        $this->assertDatabaseHas('solicitudes_express', [
            'idSolicitud' => $id, 'idCliente' => 7, 'idSede' => 11,
            'tipoResiduo' => 'Biosanitarios, Químicos, Cortopunzantes',
            'localidad' => 'comuna oriental', 'estado' => 'En proceso',
            'peso' => 'Microgenerador < 12 Kg', 'precio' => '60000',
        ]);
        $this->assertDatabaseHas('solicitudes_express', [
            'id' => 89, 'idSolicitud' => 86, 'tipoResiduo' => 'Biosanitarios',
            'idCliente' => 7, 'estado' => 'En proceso', 'peso' => null,
        ]);
    }

    public function test_get_tipos_residuo_devuelve_404_si_no_existe_la_solicitud(): void
    {
        $this->getJson('/api/v1/solicitud/999')->assertNotFound();
    }

    public function test_residuo_con_identificador_inexistente_no_crea_una_fila_huerfana(): void
    {
        $this->postJson('/api/v1/solicitud', [
            'idSolicitud' => 999, 'tipoResiduo' => 'Químicos',
        ])->assertNotFound();

        $this->assertDatabaseCount('solicitudes_express', 1);
    }

    public function test_crear_otra_solicitud_para_el_mismo_cliente_genera_otra_fila(): void
    {
        $primera = $this->postJson('/api/v1/solicitud', ['idCliente' => 7])
            ->assertCreated()->json('idSolicitud');
        $segunda = $this->postJson('/api/v1/solicitud', ['idCliente' => 7])
            ->assertCreated()->json('idSolicitud');

        $this->assertNotSame($primera, $segunda);
        $this->assertDatabaseCount('solicitudes_express', 3);
    }

    public function test_rechaza_lista_mayor_a_cien_caracteres_sin_perder_residuos(): void
    {
        $id = $this->postJson('/api/v1/solicitud', ['idCliente' => 7])
            ->assertCreated()->json('idSolicitud');
        $residuos = [str_repeat('Á', 48), str_repeat('B', 50), 'C'];

        foreach (array_slice($residuos, 0, 2) as $residuo) {
            $this->postJson('/api/v1/solicitud', ['idSolicitud' => $id, 'tipoResiduo' => $residuo])
                ->assertCreated();
        }
        $this->postJson('/api/v1/solicitud', ['idSolicitud' => $id, 'tipoResiduo' => $residuos[2]])
            ->assertStatus(422);

        $this->assertDatabaseHas('solicitudes_express', [
            'idSolicitud' => $id, 'tipoResiduo' => implode(', ', array_slice($residuos, 0, 2)),
        ]);
    }

    public function test_rechaza_identificador_ambiguo_sin_modificar_registros(): void
    {
        DB::table('solicitudes_express')->insert([
            'id' => 86, 'idSolicitud' => 0, 'idCliente' => 8,
        ]);

        $this->postJson('/api/v1/solicitud', [
            'idSolicitud' => 86, 'tipoResiduo' => 'Químicos',
        ])->assertStatus(409);

        $this->assertDatabaseHas('solicitudes_express', [
            'id' => 89, 'idSolicitud' => 86, 'tipoResiduo' => 'Biosanitarios',
        ]);
        $this->assertDatabaseHas('solicitudes_express', [
            'id' => 86, 'idSolicitud' => 0, 'idCliente' => 8, 'tipoResiduo' => null,
        ]);
    }

    public function test_solicitud_provisional_anterior_devuelve_identificador_definitivo(): void
    {
        DB::table('solicitudes_express')->insert([
            'id' => 80, 'idSolicitud' => 0, 'idCliente' => 7,
        ]);

        $id = $this->postJson('/api/v1/solicitud', [
            'idSolicitud' => 80, 'tipoResiduo' => 'Biosanitarios',
        ])->assertCreated()->json('idSolicitud');

        $this->postJson('/api/v1/solicitud', [
            'idSolicitud' => $id, 'tipoResiduo' => 'Químicos',
        ])->assertCreated()->assertJsonPath('idSolicitud', $id);

        $this->assertDatabaseCount('solicitudes_express', 2);
        $this->assertDatabaseHas('solicitudes_express', [
            'id' => 80, 'idSolicitud' => $id, 'idCliente' => 7,
            'tipoResiduo' => 'Biosanitarios, Químicos',
        ]);
    }

    public function test_libera_bloqueo_mysql_si_falla_la_transaccion(): void
    {
        $conexion = $this->createMock(Connection::class);
        $conexion->method('getDriverName')->willReturn('mysql');
        $conexion->method('getDatabaseName')->willReturn('pruebas');
        $nombre = 'solicitud_express_' . sha1('pruebas');
        $conexion->expects($this->exactly(2))->method('selectOne')
            ->willReturnCallback(function ($sql, $bindings) use ($nombre) {
                $this->assertSame([$nombre], $bindings);
                if ($sql === 'SELECT GET_LOCK(?, 10) AS adquirido') {
                    return (object) ['adquirido' => 1];
                }
                $this->assertSame('SELECT RELEASE_LOCK(?) AS liberado', $sql);
                return (object) ['liberado' => 1];
            });
        $original = DB::getFacadeRoot();
        DB::swap(new class($conexion) {
            public function __construct(private Connection $conexion) {}
            public function connection() { return $this->conexion; }
            public function transaction($callback) { throw new \RuntimeException('Error de prueba'); }
        });
        $metodo = new \ReflectionMethod(SolicitudExpressController::class, 'conBloqueoIdentificador');
        $this->expectExceptionMessage('Error de prueba');
        try {
            $metodo->invoke(new SolicitudExpressController(), function () {});
        } finally {
            DB::swap($original);
        }
    }

    public function test_el_servicio_procesa_listas_y_filas_historicas(): void
    {
        Schema::create('respels', function (Blueprint $table) {
            $table->id('ID_Respel');
            $table->string('RespelName');
        });
        Schema::create('requerimientos', function (Blueprint $table) {
            $table->id('ID_Req');
            $table->unsignedBigInteger('FK_ReqRespel');
        });
        Schema::create('residuos_geners', function (Blueprint $table) {
            $table->id('ID_SGenerRes');
            $table->unsignedBigInteger('FK_SGener');
            $table->unsignedBigInteger('FK_Respel');
        });
        Schema::create('solicitud_residuos', function (Blueprint $table) {
            $table->id('ID_SolRes');
            foreach ([
                'SolResKgEnviado', 'SolResDelete', 'SolResSlug', 'FK_SolResSolSer',
                'FK_SolResRg', 'SolResTypeUnidad', 'SolResCantiUnidad', 'SolResEmbalaje',
                'SolResAuditoria', 'SolResPrecio', 'auto_SolResFotoDescargue_Pesaje',
                'auto_SolResFotoTratamiento', 'auto_SolResVideoDescargue_Pesaje',
                'auto_SolResVideoTratamiento', 'auto_SolResDevolucion',
                'auto_SolResAuditoria', 'SolResTypePrecio', 'FK_SolResRequerimiento',
            ] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        DB::table('solicitudes_express')->insert([
            'idSolicitud' => 86, 'tipoResiduo' => 'Químicos, Cortopunzantes', 'precio' => '60000',
        ]);
        foreach (['Biosanitarios', 'Químicos', 'Cortopunzantes'] as $index => $nombre) {
            DB::table('respels')->insert(['ID_Respel' => $index + 1, 'RespelName' => $nombre]);
            DB::table('residuos_geners')->insert(['FK_SGener' => 4, 'FK_Respel' => $index + 1]);
        }

        (new CreateSolicitudExpressService())->createRespel(86, (object) ['ID_GSede' => 4], 20);

        $this->assertDatabaseCount('solicitud_residuos', 3);
        foreach ([1, 2, 3] as $residuo) {
            $this->assertDatabaseHas('solicitud_residuos', [
                'FK_SolResSolSer' => '20', 'FK_SolResRg' => (string) $residuo,
            ]);
        }
    }
}
