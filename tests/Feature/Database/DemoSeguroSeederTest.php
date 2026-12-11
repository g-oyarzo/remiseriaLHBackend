<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\EstadoConductor;
use App\Enums\RolPersona;
use App\Models\Conductor;
use App\Models\Cuenta;
use App\Models\Tarifa;
use App\Models\ZonaTarifaria;
use Database\Seeders\DemoSeguroSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Datos de la demo pública (docs/DEPLOY_DEMO_GRATIS.md): sin contraseñas
 * conocidas, solo con la opción explícita y sin duplicar al repetirlo.
 */
class DemoSeguroSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_sin_la_opcion_explicita_no_crea_nada(): void
    {
        config(['remiseria.demo.datos_permitidos' => false]);

        $this->sembrar();

        $this->assertSame(0, Cuenta::query()->count());
        $this->assertSame(0, ZonaTarifaria::query()->count());
    }

    public function test_crea_cuentas_operables_con_contrasenas_aleatorias(): void
    {
        config(['remiseria.demo.datos_permitidos' => true]);

        $salida = $this->sembrar();

        $this->assertSame(2, Cuenta::query()->where('rol', RolPersona::Cliente)->count());
        $this->assertSame(3, Cuenta::query()->where('rol', RolPersona::Conductor)->count());
        $this->assertSame(3, Conductor::query()->where('estado', EstadoConductor::Activo)->whereNotNull('vehiculo_id')->count());
        $this->assertNotNull(Tarifa::vigente());
        $this->assertSame(4, ZonaTarifaria::query()->where('activa', true)->count());

        foreach (Cuenta::all() as $cuenta) {
            $this->assertFalse(Hash::check('password', $cuenta->password), "{$cuenta->email} tiene la contraseña conocida.");
        }

        // La contraseña impresa (una sola vez) sirve para iniciar sesión.
        $this->assertSame(1, preg_match('/conductor1@example\.com\s*\|\s*(\S{16})\s*\|/', $salida, $m), $salida);
        $this->postJson('/api/v1/auth/login', ['email' => 'conductor1@example.com', 'password' => $m[1]])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_repetirlo_no_duplica_ni_cambia_contrasenas(): void
    {
        config(['remiseria.demo.datos_permitidos' => true]);
        $this->sembrar();
        $hashes = Cuenta::query()->pluck('password', 'email');
        $tarifas = Tarifa::query()->count();

        $salida = $this->sembrar();

        $this->assertSame(5, Cuenta::query()->count());
        $this->assertSame($tarifas, Tarifa::query()->count());
        $this->assertSame(4, ZonaTarifaria::query()->count());
        $this->assertEquals($hashes, Cuenta::query()->pluck('password', 'email'));
        $this->assertStringContainsString('ya existían', $salida);
    }

    public function test_respeta_la_tarifa_y_las_zonas_ya_cargadas(): void
    {
        config(['remiseria.demo.datos_permitidos' => true]);
        $tarifa = Tarifa::factory()->create(['activa' => true]);
        ZonaTarifaria::query()->create(['nombre' => 'Propia', 'distancia_max_km' => 5, 'monto' => 1000, 'activa' => true]);

        $this->sembrar();

        $this->assertSame($tarifa->id, Tarifa::query()->where('activa', true)->sole()->id);
        $this->assertSame(['Propia'], ZonaTarifaria::query()->pluck('nombre')->all());
    }

    private function sembrar(): string
    {
        $buffer = new BufferedOutput;
        $comando = new Command;
        $comando->setLaravel($this->app);
        $comando->setOutput(new OutputStyle(new ArrayInput([]), $buffer));

        (new DemoSeguroSeeder)->setContainer($this->app)->setCommand($comando)->__invoke();

        return $buffer->fetch();
    }
}
