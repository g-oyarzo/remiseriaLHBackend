<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use App\Enums\EstadoViaje;
use App\Enums\RolPersona;
use App\Models\Cliente;
use App\Models\Conductor;
use App\Models\Cuenta;
use App\Models\Marca;
use App\Models\Persona;
use App\Models\Tarifa;
use App\Models\Viaje;
use App\Services\Mapas\ProveedorDistancia;
use App\Services\Mapas\Ruta;
use App\ValueObjects\Coordinate;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Auditoría del 2026-11-21 (BK-17 + revisión integral): almacenamiento de
 * contraseñas, SEC-17, SEC-18, asignación masiva del rol, manipulación del
 * precio y accesos a recursos ajenos (IDOR) que no tenían test.
 */
class ContrasenasYAccesoTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'Clave-de-prueba-2026';

    private function cliente(): Cuenta
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Cliente]);
        Cliente::factory()->create(['persona_id' => $cuenta->persona_id]);

        return $cuenta;
    }

    private function conductor(): Cuenta
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Conductor]);
        Conductor::factory()->create(['persona_id' => $cuenta->persona_id]);

        return $cuenta;
    }

    private function admin(): Cuenta
    {
        return Cuenta::factory()->create(['rol' => RolPersona::Administrador]);
    }

    /** Valor guardado en la columna, sin pasar por el modelo. */
    private function passwordEnLaBase(string $email): string
    {
        return (string) DB::table('cuentas')->where('email', $email)->value('password');
    }

    private function assertHashSeguro(string $guardado, string $textoPlano): void
    {
        $this->assertNotSame($textoPlano, $guardado, 'La contraseña quedó en texto plano.');
        $this->assertStringNotContainsString($textoPlano, $guardado);
        $this->assertTrue(Hash::isHashed($guardado), 'El valor guardado no es un hash reconocido.');
        $info = Hash::info($guardado);
        $this->assertSame('bcrypt', $info['algoName']);
        $this->assertSame((int) config('hashing.bcrypt.rounds'), (int) $info['options']['cost']);
        $this->assertTrue(Hash::check($textoPlano, $guardado), 'El hash no verifica: ¿doble hash?');
    }

    private function assertSinHash(TestResponse $respuesta): void
    {
        $contenido = (string) $respuesta->getContent();
        $this->assertDoesNotMatchRegularExpression('/\$2[aby]\$\d{2}\$/', $contenido, 'La respuesta incluye un hash bcrypt.');
        $this->assertStringNotContainsString('$argon2', $contenido);
        $this->assertStringNotContainsString(self::CLAVE, $contenido, 'La respuesta repite la contraseña.');
    }

    // --- 5.1 Contraseñas ---------------------------------------------------

    public function test_el_registro_guarda_un_hash_bcrypt_y_nunca_el_texto_plano(): void
    {
        $respuesta = $this->postJson('/api/v1/auth/register', [
            'dni' => '40111222',
            'nombre' => 'Ana',
            'apellido' => 'Pérez',
            'email' => 'ana@example.com',
            'password' => self::CLAVE,
            'password_confirmation' => self::CLAVE,
        ])->assertCreated();

        $this->assertSinHash($respuesta);
        $this->assertHashSeguro($this->passwordEnLaBase('ana@example.com'), self::CLAVE);
    }

    public function test_el_alta_y_la_modificacion_de_conductor_guardan_un_hash(): void
    {
        $admin = $this->admin();
        $alta = $this->actingAs($admin)->postJson('/api/v1/admin/conductores', [
            'dni' => '30111222',
            'nombre' => 'Marcos',
            'apellido' => 'Gómez',
            'email' => 'marcos@example.com',
            'password' => self::CLAVE,
            'cuil' => '20301112223',
            'fecha_nacimiento' => '1990-05-12',
            'domicilio_localidad' => 'La Plata',
            'domicilio_calle' => 'Calle 50',
            'domicilio_numero' => '1234',
            'vehiculo' => [
                'marca_id' => Marca::factory()->create()->id,
                'modelo' => 'Etios',
                'patente' => 'AB123CD',
                'color' => 'Blanco',
                'anio' => 2019,
            ],
        ])->assertCreated();

        $this->assertSinHash($alta);
        $this->assertHashSeguro($this->passwordEnLaBase('marcos@example.com'), self::CLAVE);

        $personaId = Cuenta::query()->where('email', 'marcos@example.com')->value('persona_id');
        $nueva = 'Otra-clave-segura-99';
        $modificacion = $this->actingAs($admin)->putJson("/api/v1/admin/conductores/{$personaId}", [
            'dni' => '30111222',
            'nombre' => 'Marcos',
            'apellido' => 'Gómez',
            'email' => 'marcos@example.com',
            'password' => $nueva,
            'cuil' => '20301112223',
            'fecha_nacimiento' => '1990-05-12',
            'domicilio_localidad' => 'La Plata',
            'domicilio_calle' => 'Calle 50',
            'domicilio_numero' => '1234',
        ]);
        $modificacion->assertOk();

        $this->assertStringNotContainsString($nueva, (string) $modificacion->getContent());
        $this->assertHashSeguro($this->passwordEnLaBase('marcos@example.com'), $nueva);
    }

    public function test_el_admin_seeder_hashea_una_sola_vez(): void
    {
        $_ENV['ADMIN_PASSWORD'] = $_SERVER['ADMIN_PASSWORD'] = self::CLAVE;
        putenv('ADMIN_PASSWORD='.self::CLAVE);

        try {
            $this->app->make(AdminSeeder::class)->run();
        } finally {
            unset($_ENV['ADMIN_PASSWORD'], $_SERVER['ADMIN_PASSWORD']);
            putenv('ADMIN_PASSWORD');
        }

        // Hash::make() en el seeder + cast 'hashed': el cast reconoce el hash
        // y no lo vuelve a hashear.
        $this->assertHashSeguro($this->passwordEnLaBase('admin@remiserialh.com'), self::CLAVE);
    }

    public function test_el_login_funciona_con_la_contrasena_correcta_y_falla_con_la_incorrecta(): void
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Cliente, 'password' => self::CLAVE]);
        Cliente::factory()->create(['persona_id' => $cuenta->persona_id]);

        $this->postJson('/api/v1/auth/login', ['email' => $cuenta->email, 'password' => self::CLAVE.'x'])
            ->assertUnauthorized()
            ->assertJsonMissingPath('data');

        $ok = $this->postJson('/api/v1/auth/login', ['email' => $cuenta->email, 'password' => self::CLAVE])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'token_type', 'cuenta' => ['id', 'email', 'rol', 'persona']]]);
        $this->assertSinHash($ok);
    }

    public function test_el_hash_no_aparece_en_ninguna_respuesta(): void
    {
        $cliente = Cuenta::factory()->create(['rol' => RolPersona::Cliente, 'password' => self::CLAVE]);
        Cliente::factory()->create(['persona_id' => $cliente->persona_id]);
        $conductor = Cuenta::factory()->create(['rol' => RolPersona::Conductor, 'password' => self::CLAVE]);
        Conductor::factory()->create(['persona_id' => $conductor->persona_id]);
        $viaje = Viaje::factory()->create([
            'cliente_id' => $cliente->persona_id,
            'conductor_id' => $conductor->persona_id,
            'estado' => EstadoViaje::Aceptado,
        ]);
        $admin = $this->admin();

        // Un 422 de registro no devuelve la contraseña enviada.
        $this->assertSinHash($this->postJson('/api/v1/auth/register', [
            'dni' => '1', 'nombre' => 'X', 'apellido' => 'Y', 'email' => 'no-es-email',
            'password' => self::CLAVE, 'password_confirmation' => 'distinta',
        ])->assertUnprocessable());

        foreach ([[$cliente, '/api/v1/auth/me'], [$conductor, '/api/v1/auth/me'], [$cliente, "/api/v1/viajes/{$viaje->id}"],
            [$conductor, "/api/v1/viajes/{$viaje->id}"], [$admin, "/api/v1/viajes/{$viaje->id}"], [$admin, '/api/v1/viajes'],
            [$admin, '/api/v1/admin/conductores'], [$admin, "/api/v1/admin/conductores/{$conductor->persona_id}"],
            [$admin, '/api/v1/admin/clientes'], [$admin, "/api/v1/admin/clientes/{$cliente->persona_id}"]] as [$quien, $ruta]) {
            $this->assertSinHash($this->actingAs($quien)->getJson($ruta)->assertOk());
        }

        $this->assertArrayNotHasKey('password', $cliente->fresh()->toArray());
    }

    public function test_sec18_el_hash_senuelo_del_login_se_calcula_una_sola_vez(): void
    {
        Cache::flush();

        $this->postJson('/api/v1/auth/login', ['email' => 'nadie@example.com', 'password' => 'x'])->assertUnauthorized();
        $clave = 'auth:hash-senuelo:'.hash('xxh128', (string) json_encode(config('hashing')));
        $primero = Cache::get($clave);

        $this->assertIsString($primero);
        $this->assertTrue(Hash::isHashed($primero));

        $this->postJson('/api/v1/auth/login', ['email' => 'otro@example.com', 'password' => 'x'])->assertUnauthorized();
        $this->assertSame($primero, Cache::get($clave), 'Se volvió a calcular el señuelo en otro pedido.');
    }

    public function test_sec18_el_login_hace_exactamente_un_bcrypt_exista_o_no_el_email(): void
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Cliente, 'password' => self::CLAVE]);
        // Señuelo ya calculado, como en cualquier pedido después del primero.
        $this->postJson('/api/v1/auth/login', ['email' => 'calentar@example.com', 'password' => 'x'])->assertUnauthorized();

        $real = $this->app->make('hash');

        foreach (['nadie@example.com', $cuenta->email] as $email) {
            // Proxy sobre la instancia real: cuenta las llamadas y las deja pasar.
            $hash = \Mockery::mock($real);
            $hash->shouldReceive('check')->once()->passthru();
            $hash->shouldReceive('make')->never();
            Hash::swap($hash);

            $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'incorrecta'])->assertUnauthorized();

            \Mockery::close();
            Hash::swap($real);
        }
    }

    public function test_sec17_los_datos_demo_no_se_cargan_en_produccion(): void
    {
        $antes = Cuenta::query()->count();
        $this->app->detectEnvironment(fn (): string => 'production');

        try {
            $this->app->make(DemoDataSeeder::class)->run();
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
        }

        $this->assertSame($antes, Cuenta::query()->count());
        $this->assertSame(0, Viaje::query()->count());
    }

    // --- 5.2 Asignación masiva y autorización --------------------------------

    public function test_el_registro_ignora_el_rol_enviado(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'dni' => '40111333',
            'nombre' => 'Eva',
            'apellido' => 'Ruiz',
            'email' => 'eva@example.com',
            'password' => self::CLAVE,
            'password_confirmation' => self::CLAVE,
            'rol' => 'administrador',
        ])->assertCreated()->assertJsonPath('data.cuenta.rol', 'cliente');

        $this->assertDatabaseHas('cuentas', ['email' => 'eva@example.com', 'rol' => RolPersona::Cliente->value]);
    }

    public function test_el_cliente_no_puede_fijar_precio_estado_ni_conductor_al_solicitar(): void
    {
        Tarifa::factory()->create(['precio_base' => 1500, 'precio_por_km' => 350]);
        $this->app->instance(ProveedorDistancia::class, new class implements ProveedorDistancia
        {
            public function calcularRuta(Coordinate $origen, Coordinate $destino): Ruta
            {
                return new Ruta(3000, 420, 'fake');
            }
        });
        $otroConductor = $this->conductor();

        $id = $this->actingAs($this->cliente())->postJson('/api/v1/cliente/viajes/solicitar', [
            'origen_lat' => -34.9214, 'origen_lng' => -57.9544, 'destino_lat' => -34.9055, 'destino_lng' => -57.9325,
            'metodo_pago' => 'efectivo', 'origen_calle' => 'Calle 7', 'destino_calle' => 'Calle 50',
            'costo' => '1.00', 'costo_final' => '1.00', 'estado' => 'finalizado',
            'conductor_id' => $otroConductor->persona_id, 'calificacion' => 5,
        ])->assertCreated()->json('data.id');

        $viaje = Viaje::query()->findOrFail($id);
        $this->assertSame('2550.00', $viaje->costo);
        $this->assertNull($viaje->costo_final);
        $this->assertNotSame(EstadoViaje::Finalizado, $viaje->estado);
        $this->assertNotSame($otroConductor->persona_id, $viaje->conductor_id);
        $this->assertNull($viaje->calificacion);
    }

    public function test_un_cliente_no_puede_calificar_un_viaje_ajeno(): void
    {
        $viaje = Viaje::factory()->finalizado()->create(['calificacion' => null]);

        $this->actingAs($this->cliente())->patchJson("/api/v1/cliente/viajes/{$viaje->id}/calificar", ['calificacion' => 1])
            ->assertForbidden();
        $this->assertNull($viaje->fresh()->calificacion);
    }

    public function test_un_conductor_no_puede_iniciar_el_viaje_de_otro_conductor(): void
    {
        $asignado = $this->conductor();
        $viaje = Viaje::factory()->create(['conductor_id' => $asignado->persona_id, 'estado' => EstadoViaje::Aceptado]);

        $this->actingAs($this->conductor())->patchJson("/api/v1/conductor/viajes/{$viaje->id}/iniciar")->assertForbidden();
        $this->assertSame(EstadoViaje::Aceptado, $viaje->fresh()->estado);
    }

    public function test_un_cliente_no_puede_cobrar_ni_pagar_un_viaje_ajeno(): void
    {
        $viaje = Viaje::factory()->finalizado()->create();
        $intruso = $this->cliente();

        $this->actingAs($intruso)->postJson("/api/v1/viajes/{$viaje->id}/pago/mercadopago")->assertForbidden();
        $this->actingAs($intruso)->postJson("/api/v1/cliente/viajes/{$viaje->id}/pago/tarjeta", [
            'medio_pago_id' => 1,
            'token' => str_repeat('a', 32),
        ])->assertForbidden();
        $this->assertDatabaseMissing('pagos', ['viaje_id' => $viaje->id, 'proveedor' => 'mercadopago']);
    }

    public function test_un_tercero_no_puede_marcar_leidos_los_mensajes_de_un_viaje_ajeno(): void
    {
        $viaje = Viaje::factory()->create(['estado' => EstadoViaje::Aceptado]);

        $this->actingAs($this->cliente())->patchJson("/api/v1/viajes/{$viaje->id}/mensajes/marcar-leidos")->assertForbidden();
        $this->actingAs($this->conductor())->patchJson("/api/v1/viajes/{$viaje->id}/mensajes/marcar-leidos")->assertForbidden();
    }

    // --- 5.3 SQL crudo ---------------------------------------------------------

    public function test_el_wkt_que_se_embebe_en_el_sql_solo_contiene_numeros(): void
    {
        $casos = [
            new Coordinate(-34.9214, -57.9544),
            new Coordinate(90, 180),
            new Coordinate(-1e-12, 1e15),
            Coordinate::fromArray(['lat' => "1'); DROP TABLE viajes; --", 'lng' => '2 OR 1=1']),
        ];

        foreach ($casos as $coordenada) {
            $this->assertMatchesRegularExpression('/^POINT\(-?\d+\.\d+ -?\d+\.\d+\)$/', $coordenada->toWkt());
        }

        // Y el cast lo persiste correctamente.
        $persona = Persona::factory()->create();
        Conductor::factory()->create(['persona_id' => $persona->id, 'ubicacion_actual' => $casos[3], 'ubicacion_actualizada_en' => now()]);
        $this->assertSame(1.0, Conductor::query()->findOrFail($persona->id)->ubicacion_actual->lat);
        $this->assertTrue(Schema::hasTable('viajes'));
    }
}
