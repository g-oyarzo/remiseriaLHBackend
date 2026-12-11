<?php

declare(strict_types=1);

namespace Tests\Feature\Seguridad;

use App\Enums\RolPersona;
use App\Events\UbicacionConductorActualizada;
use App\Models\Cliente;
use App\Models\Conductor;
use App\Models\Cuenta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Límites de paginación y de frecuencia de solicitudes.
 */
class LimitesDeUsoTest extends TestCase
{
    use RefreshDatabase;

    public function test_per_page_se_acota_a_100(): void
    {
        $admin = Cuenta::factory()->create(['rol' => RolPersona::Administrador]);

        $this->actingAs($admin)
            ->getJson('/api/v1/viajes?per_page=100000')
            ->assertOk()
            ->assertJsonPath('per_page', 100);
    }

    public function test_los_pings_de_gps_tienen_limite_de_frecuencia(): void
    {
        Event::fake([UbicacionConductorActualizada::class]);
        config(['remiseria.rate_limits.ubicacion' => 2]);
        $conductorCuenta = Cuenta::factory()->create(['rol' => RolPersona::Conductor]);
        Conductor::factory()->create(['persona_id' => $conductorCuenta->persona_id]);

        $payload = ['lat' => -34.9214, 'lng' => -57.9544];

        $this->actingAs($conductorCuenta)->patchJson('/api/v1/conductor/ubicacion', $payload)->assertOk();
        $this->actingAs($conductorCuenta)->patchJson('/api/v1/conductor/ubicacion', $payload)->assertOk();
        $this->actingAs($conductorCuenta)->patchJson('/api/v1/conductor/ubicacion', $payload)->assertStatus(429);
    }

    // Los límites de las rutas de cuenta tienen contadores propios. Antes se
    // escribían como número (throttle:6,1 y throttle:10,60) y Laravel los
    // guardaba todos bajo la misma clave (IP o usuario): pedir recuperación
    // de contraseña bloqueaba el login, y registrar el push bloqueaba la baja.

    public function test_pedir_recuperacion_de_contrasena_no_bloquea_el_login(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->postJson('/api/v1/auth/password/olvide', ['email' => "persona{$i}@example.test"])->assertAccepted();
        }

        $estado = $this->postJson('/api/v1/auth/login', ['email' => 'nadie@example.test', 'password' => 'incorrecta'])->status();

        $this->assertNotSame(429, $estado, 'El login quedó bloqueado por los pedidos de recuperación.');
    }

    public function test_registrar_el_push_no_bloquea_la_baja_de_cuenta(): void
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Cliente]);
        Cliente::factory()->create(['persona_id' => $cuenta->persona_id]);

        for ($i = 1; $i <= 6; $i++) {
            $this->actingAs($cuenta)->postJson('/api/v1/dispositivos', ['token' => 'invalido', 'plataforma' => 'android'])->assertUnprocessable();
        }

        $estado = $this->actingAs($cuenta)->deleteJson('/api/v1/auth/me', ['password_actual' => 'incorrecta'])->status();

        $this->assertNotSame(429, $estado, 'La baja de cuenta quedó bloqueada por los registros de push.');
    }

    public function test_el_login_sigue_limitado_a_6_por_minuto_por_ip(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->assertNotSame(429, $this->postJson('/api/v1/auth/login', ['email' => "persona{$i}@example.test", 'password' => 'incorrecta'])->status());
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'persona7@example.test', 'password' => 'incorrecta'])->assertStatus(429);
    }

    public function test_la_recuperacion_de_contrasena_sigue_limitada_a_10_por_hora_por_ip(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/v1/auth/password/olvide', ['email' => "persona{$i}@example.test"])->assertAccepted();
        }

        $this->postJson('/api/v1/auth/password/olvide', ['email' => 'persona11@example.test'])->assertStatus(429);
        $this->travel(59)->minutes();
        $this->postJson('/api/v1/auth/password/olvide', ['email' => 'persona12@example.test'])->assertStatus(429);
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/password/olvide', ['email' => 'persona13@example.test'])->assertAccepted();
    }

    public function test_el_registro_de_push_sigue_limitado_a_10_por_hora_por_usuario(): void
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Cliente]);
        Cliente::factory()->create(['persona_id' => $cuenta->persona_id]);

        for ($i = 1; $i <= 10; $i++) {
            $this->actingAs($cuenta)->postJson('/api/v1/dispositivos', ['token' => 'invalido', 'plataforma' => 'android'])->assertUnprocessable();
        }

        $this->actingAs($cuenta)->postJson('/api/v1/dispositivos', ['token' => 'invalido', 'plataforma' => 'android'])->assertStatus(429);
    }
}
