<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\EstadoConductor;
use App\Enums\EstadoVehiculo;
use App\Enums\RolPersona;
use App\Models\Cliente;
use App\Models\Conductor;
use App\Models\Cuenta;
use App\Models\Marca;
use App\Models\Persona;
use App\Models\Tarifa;
use App\Models\Vehiculo;
use App\Models\ZonaTarifaria;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Datos para la demo pública (docs/DEPLOY_DEMO_GRATIS.md).
 *
 * A diferencia de DemoDataSeeder (contraseña conocida "password" y Faker,
 * que no está en la imagen de producción), este seeder:
 * - solo corre con DEMO_DATOS_PERMITIDOS=true (config remiseria.demo);
 * - genera una contraseña aleatoria por cuenta y la muestra UNA sola vez;
 * - usa datos ficticios fijos (emails de example.com, DNI 90.000.00x);
 * - es idempotente: no duplica ni cambia lo que ya existe.
 *
 * Además carga lo mínimo para operar si falta: marcas, una tarifa vigente
 * y zonas tarifarias de contingencia de ejemplo.
 */
class DemoSeguroSeeder extends Seeder
{
    /** @var list<array{nombre: string, apellido: string, email: string, dni: string, telefono: string}> */
    private const PASAJEROS = [
        ['nombre' => 'Lucía', 'apellido' => 'Demo', 'email' => 'pasajero1@example.com', 'dni' => '90000001', 'telefono' => '2210000001'],
        ['nombre' => 'Martín', 'apellido' => 'Demo', 'email' => 'pasajero2@example.com', 'dni' => '90000002', 'telefono' => '2210000002'],
    ];

    /** @var list<array{nombre: string, apellido: string, email: string, dni: string, telefono: string, cuil: string, marca: string, modelo: string, patente: string, color: string}> */
    private const CONDUCTORES = [
        ['nombre' => 'Carla', 'apellido' => 'Demo', 'email' => 'conductor1@example.com', 'dni' => '90000011', 'telefono' => '2210000011', 'cuil' => '27-90000011-0', 'marca' => 'Chevrolet', 'modelo' => 'Onix', 'patente' => 'DEMO001', 'color' => 'Blanco'],
        ['nombre' => 'Jorge', 'apellido' => 'Demo', 'email' => 'conductor2@example.com', 'dni' => '90000012', 'telefono' => '2210000012', 'cuil' => '20-90000012-0', 'marca' => 'Volkswagen', 'modelo' => 'Gol', 'patente' => 'DEMO002', 'color' => 'Gris'],
        ['nombre' => 'Sofía', 'apellido' => 'Demo', 'email' => 'conductor3@example.com', 'dni' => '90000013', 'telefono' => '2210000013', 'cuil' => '27-90000013-0', 'marca' => 'Fiat', 'modelo' => 'Cronos', 'patente' => 'DEMO003', 'color' => 'Negro'],
    ];

    /** Zonas de contingencia de ejemplo (montos ficticios, editables desde el panel). */
    private const ZONAS = [
        ['nombre' => 'Demo hasta 3 km', 'distancia_max_km' => 3, 'monto' => 2500],
        ['nombre' => 'Demo hasta 6 km', 'distancia_max_km' => 6, 'monto' => 3600],
        ['nombre' => 'Demo hasta 10 km', 'distancia_max_km' => 10, 'monto' => 5000],
        ['nombre' => 'Demo hasta 20 km', 'distancia_max_km' => 20, 'monto' => 8500],
    ];

    public function run(): void
    {
        if (! config('remiseria.demo.datos_permitidos')) {
            $this->command?->warn('DemoSeguroSeeder: DEMO_DATOS_PERMITIDOS no está activo; no se cargan datos de demostración.');

            return;
        }

        $this->call(MarcaSeeder::class);

        if (! Tarifa::query()->where('activa', true)->exists()) {
            $this->call(TarifaSeeder::class);
        }

        if (! ZonaTarifaria::query()->exists()) {
            foreach (self::ZONAS as $zona) {
                ZonaTarifaria::query()->create($zona + ['activa' => true]);
            }
        }

        $creadas = [];

        foreach (self::PASAJEROS as $datos) {
            if ($password = $this->crearPasajero($datos)) {
                $creadas[] = ['pasajero', $datos['email'], $password];
            }
        }

        foreach (self::CONDUCTORES as $datos) {
            if ($password = $this->crearConductor($datos)) {
                $creadas[] = ['conductor', $datos['email'], $password];
            }
        }

        if ($creadas === []) {
            $this->command?->info('DemoSeguroSeeder: las cuentas de demostración ya existían; no se cambió nada.');

            return;
        }

        $this->command?->warn('Cuentas de demostración creadas. Guardá estas contraseñas ahora: no se vuelven a mostrar.');
        $this->command?->table(['Rol', 'Email', 'Contraseña'], $creadas);
    }

    /**
     * @param  array{nombre: string, apellido: string, email: string, dni: string, telefono: string}  $datos
     */
    private function crearPasajero(array $datos): ?string
    {
        if ($this->existe($datos)) {
            return null;
        }

        $password = $this->password();

        DB::transaction(function () use ($datos, $password): void {
            $persona = $this->persona($datos);
            Cliente::query()->create(['persona_id' => $persona->id]);
            $this->cuenta($persona, $datos['email'], $password, RolPersona::Cliente);
        });

        return $password;
    }

    /**
     * @param  array{nombre: string, apellido: string, email: string, dni: string, telefono: string, cuil: string, marca: string, modelo: string, patente: string, color: string}  $datos
     */
    private function crearConductor(array $datos): ?string
    {
        if ($this->existe($datos) || Vehiculo::query()->where('patente', $datos['patente'])->exists()) {
            return null;
        }

        $password = $this->password();

        DB::transaction(function () use ($datos, $password): void {
            $vehiculo = Vehiculo::query()->create([
                'marca_id' => Marca::query()->firstOrCreate(['nombre' => $datos['marca']])->id,
                'modelo' => $datos['modelo'],
                'patente' => $datos['patente'],
                'color' => $datos['color'],
                'anio' => 2022,
                'estado' => EstadoVehiculo::Operando,
            ]);

            $persona = $this->persona($datos);

            Conductor::query()->create([
                'persona_id' => $persona->id,
                'cuil' => $datos['cuil'],
                'fecha_nacimiento' => '1990-01-01',
                'domicilio_localidad' => 'La Plata',
                'domicilio_calle' => 'Calle Demo',
                'domicilio_numero' => '100',
                'estado' => EstadoConductor::Activo,
                'en_servicio' => false,
                'vehiculo_id' => $vehiculo->id,
            ]);

            $this->cuenta($persona, $datos['email'], $password, RolPersona::Conductor);
        });

        return $password;
    }

    /**
     * @param  array{email: string, dni: string}  $datos
     */
    private function existe(array $datos): bool
    {
        return Cuenta::query()->where('email', $datos['email'])->exists()
            || Persona::query()->where('dni', $datos['dni'])->exists();
    }

    /**
     * @param  array{nombre: string, apellido: string, dni: string, telefono: string}  $datos
     */
    private function persona(array $datos): Persona
    {
        return Persona::query()->create([
            'dni' => $datos['dni'],
            'nombre' => $datos['nombre'],
            'apellido' => $datos['apellido'],
            'telefono' => $datos['telefono'],
        ]);
    }

    private function cuenta(Persona $persona, string $email, string $password, RolPersona $rol): void
    {
        $cuenta = new Cuenta([
            'persona_id' => $persona->id,
            'email' => $email,
            'password' => $password, // cast "hashed" del modelo
            'rol' => $rol,
        ]);
        $cuenta->email_verified_at = now();
        $cuenta->save();
    }

    /** 16 caracteres sin símbolos: fácil de tipear en el teléfono durante la demo. */
    private function password(): string
    {
        return Str::password(16, symbols: false);
    }
}
