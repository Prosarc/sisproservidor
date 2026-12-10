<?php

namespace Tests\Feature;

use App\Services\CreateSolicitudExpressService;
use App\SolicitudServicio;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ResultadoPagoSolicitudTest extends TestCase
{
    private string $directorio;
    private string $phone = 'CO.123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.wati.endpoint' => '',
            'services.wati.token' => '',
        ]);
        DB::purge('sqlite');

        $this->directorio = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pago-test-' . bin2hex(random_bytes(8));
        mkdir($this->directorio . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'verificaciones', 0755, true);
        $this->app->useStoragePath($this->directorio);

        Schema::create('solicitudes_express', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('idSolicitud');
            $table->unsignedBigInteger('idCliente');
            $table->string('tipoResiduo')->nullable();
        });
        Schema::create('solicitud_servicios', function (Blueprint $table) {
            $table->id('ID_SolSer');
            $table->string('SolSerSlug')->unique();
            $table->unsignedBigInteger('FK_Cliente_Express');
            $table->boolean('SolSerDelete')->default(false);
        });
        Schema::create('progvehiculos', function (Blueprint $table) {
            $table->id('ID_ProgVeh');
            $table->unsignedBigInteger('FK_ProgServi');
            $table->string('ProgVehFecha');
            $table->boolean('ProgVehDelete')->default(false);
        });
        DB::table('solicitudes_express')->insert([
            ['id' => 92, 'idSolicitud' => 93, 'idCliente' => 7, 'tipoResiduo' => 'Biosanitarios, Cortopunzantes'],
            ['id' => 93, 'idSolicitud' => 94, 'idCliente' => 7, 'tipoResiduo' => null],
        ]);
    }

    protected function tearDown(): void
    {
        $carpeta = $this->directorio . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'verificaciones';
        foreach ([$this->phone . '.json', $this->phone . '.saved'] as $archivo) {
            $ruta = $carpeta . DIRECTORY_SEPARATOR . $archivo;
            if (is_file($ruta)) {
                unlink($ruta);
            }
        }
        rmdir($carpeta);
        rmdir($this->directorio . DIRECTORY_SEPARATOR . 'app');
        rmdir($this->directorio);
        parent::tearDown();
    }

    private function guardarResultado(array $resultado): void
    {
        file_put_contents(storage_path('app/verificaciones/' . $this->phone . '.json'), json_encode($resultado));
        file_put_contents(storage_path('app/verificaciones/' . $this->phone . '.saved'), '1');
    }

    public function test_verificacion_guarda_identificador_de_solicitud(): void
    {
        $this->postJson('/api/v1/verificar-pago', [
            'bsuid' => $this->phone, 'monto' => '60000', 'idSolicitud' => '93',
        ])->assertOk();

        $resultado = json_decode(file_get_contents(storage_path('app/verificaciones/' . $this->phone . '.json')), true);
        $this->assertSame(93, $resultado['idSolicitud']);
    }

    public function test_usa_solicitud_verificada_y_no_repite_el_servicio_en_cada_consulta(): void
    {
        $this->guardarResultado(['ok' => true, 'idSolicitud' => 93, 'datos' => ['prosarc_valido' => true]]);
        $servicio = $this->createMock(CreateSolicitudExpressService::class);
        $servicio->expects($this->once())->method('createSolicitud')
            ->willReturnCallback(function ($cliente, $fila, $slug) {
                $this->assertSame(7, $cliente);
                $this->assertSame(92, $fila);
                $id = DB::table('solicitud_servicios')->insertGetId([
                    'SolSerSlug' => $slug, 'FK_Cliente_Express' => $cliente, 'SolSerDelete' => 0,
                ]);
                DB::table('progvehiculos')->insert([
                    'FK_ProgServi' => $id, 'ProgVehFecha' => '2026-12-10', 'ProgVehDelete' => 0,
                ]);
                $modelo = new SolicitudServicio();
                $modelo->ID_SolSer = $id;
                return $modelo;
            });
        $this->app->instance(CreateSolicitudExpressService::class, $servicio);

        for ($i = 0; $i < 2; $i++) {
            $this->getJson('/api/v1/resultado-pago/' . $this->phone . '?idCliente=7&minutosAtras=12')
                ->assertOk()->assertJsonPath('fecha_programada', '2026-12-10');
        }
        $this->assertDatabaseCount('solicitud_servicios', 1);
        $this->assertDatabaseCount('solicitudes_express', 2);
    }

    public function test_rechaza_solicitud_vacia_o_de_otro_cliente_y_resultado_sin_identificador(): void
    {
        $this->guardarResultado(['ok' => true, 'idSolicitud' => 94]);
        $this->getJson('/api/v1/resultado-pago/' . $this->phone . '?idCliente=7')->assertStatus(422);

        $this->guardarResultado(['ok' => true, 'idSolicitud' => 93]);
        $this->getJson('/api/v1/resultado-pago/' . $this->phone . '?idCliente=8')->assertNotFound();

        $this->guardarResultado(['ok' => true]);
        $this->getJson('/api/v1/resultado-pago/' . $this->phone . '?idCliente=7')->assertStatus(422);
        $this->assertDatabaseCount('solicitud_servicios', 0);
    }

    public function test_error_de_creacion_revierte_registros_parciales(): void
    {
        $this->guardarResultado(['ok' => true, 'idSolicitud' => 93]);
        $servicio = $this->createMock(CreateSolicitudExpressService::class);
        $servicio->method('createSolicitud')->willReturnCallback(function ($cliente, $fila, $slug) {
            DB::table('solicitud_servicios')->insert([
                'SolSerSlug' => $slug, 'FK_Cliente_Express' => $cliente, 'SolSerDelete' => 0,
            ]);
            throw new \RuntimeException('Error de prueba');
        });
        $this->app->instance(CreateSolicitudExpressService::class, $servicio);

        $this->getJson('/api/v1/resultado-pago/' . $this->phone . '?idCliente=7')->assertStatus(500);
        $this->assertDatabaseCount('solicitud_servicios', 0);
    }
}
