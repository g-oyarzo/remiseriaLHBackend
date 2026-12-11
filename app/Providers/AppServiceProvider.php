<?php

namespace App\Providers;

use App\Events\Contracts\DifusionEnTiempoReal;
use App\Services\Clima\OpenMeteoProveedorClima;
use App\Services\Clima\ProveedorClima;
use App\Services\Clima\SinProveedorClima;
use App\Services\Mapas\GoogleRoutesProveedorDistancia;
use App\Services\Mapas\OpenRouteServiceProveedorDistancia;
use App\Services\Mapas\OsrmProveedorDistancia;
use App\Services\Mapas\ProveedorDistancia;
use App\Services\Mapas\SinProveedorDistancia;
use App\Services\Push\ExpoPushProveedor;
use App\Services\Push\LogPushProveedor;
use App\Services\Push\NullPushProveedor;
use App\Services\Push\ProveedorPush;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // BK-09 / BACK-001: proveedor de push según PUSH_DRIVER.
        $this->app->bind(ProveedorPush::class, fn (): ProveedorPush => match (config('services.push.driver')) {
            'expo' => new ExpoPushProveedor(
                (string) config('services.push.expo.url'),
                config('services.push.expo.access_token'),
                (float) config('services.push.expo.timeout_segundos', 5),
            ),
            'log' => new LogPushProveedor,
            default => new NullPushProveedor,
        });

        $this->app->bind(ProveedorClima::class, fn (): ProveedorClima => config('services.clima.driver') === 'openmeteo'
            ? new OpenMeteoProveedorClima(config('services.clima.openmeteo.url'), config('services.clima.openmeteo.api_key'))
            : new SinProveedorClima);

        // Una configuración incompleta no debe dejar sin cotizaciones a la
        // operación: se registra el error y se usa la contingencia por zonas.
        $this->app->bind(ProveedorDistancia::class, function (): ProveedorDistancia {
            $config = config('services.mapas');

            $proveedor = match ($config['driver']) {
                'osrm' => filled($config['osrm']['url'] ?? null)
                    ? new OsrmProveedorDistancia($config['osrm']['url'])
                    : 'falta MAPAS_OSRM_URL',
                'ors' => filled($config['ors']['api_key'] ?? null)
                    ? new OpenRouteServiceProveedorDistancia($config['ors']['api_key'], $config['ors']['url'], $config['ors']['perfil'] ?? 'driving-car')
                    : 'falta ORS_API_KEY',
                'google' => filled($config['google']['api_key'] ?? null)
                    ? new GoogleRoutesProveedorDistancia($config['google']['api_key'], $config['google']['url'])
                    : 'falta GOOGLE_MAPS_API_KEY',
                'ninguno', 'zonas' => new SinProveedorDistancia,
                default => 'driver desconocido',
            };

            if (is_string($proveedor)) {
                Log::error('Servicio de mapas mal configurado; se usa la contingencia por zonas.', [
                    'driver' => $config['driver'],
                    'motivo' => $proveedor,
                ]);

                return new SinProveedorDistancia;
            }

            return $proveedor;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurarLimitesDeFrecuencia();
        $this->advertirConfiguracionInsegura();

        if (filled($conexion = config('remiseria.difusion.conexion_cola'))) {
            Queue::route(DifusionEnTiempoReal::class, connection: $conexion);
        }
    }

    /**
     * BACK-019 (2026-12-01): en producción, avisa (sin impedir el arranque)
     * si CORS quedó abierto a cualquier origen, el push no envía nada o no
     * hay difusión en tiempo real.
     */
    private function advertirConfiguracionInsegura(): void
    {
        if (! $this->app->isProduction() || $this->app->runningUnitTests()) {
            return;
        }

        $origenes = (array) config('cors.allowed_origins');
        if ($origenes === [] || in_array('*', $origenes, true)) {
            Log::critical('CORS_ALLOWED_ORIGINS no está definido o permite cualquier origen en producción.');
        }

        if (config('services.push.driver') === 'null') {
            Log::warning('PUSH_DRIVER=null en producción: los conductores no reciben ofertas con la app en segundo plano.');
        }

        // Sin BROADCAST_CONNECTION el valor por defecto es "null" (para que
        // composer install funcione antes de crear el .env), y en producción
        // eso apaga el tiempo real: ofertas, estados y ubicación en vivo.
        if (config('broadcasting.default') === 'null') {
            Log::critical('BROADCAST_CONNECTION no está definido en producción: no se difunden eventos en tiempo real.');
        }
    }

    /**
     * Límites por usuario autenticado (o por IP si no hay sesión). Los
     * valores por defecto contemplan el uso normal: un ping GPS cada 2-4 s
     * (RNF02) entra holgado en 60/min, y un chat activo rara vez supera un
     * mensaje cada pocos segundos.
     */
    private function configurarLimitesDeFrecuencia(): void
    {
        foreach (array_keys(config('remiseria.rate_limits')) as $nombre) {
            RateLimiter::for($nombre, fn (Request $request): Limit => Limit::perMinute((int) config("remiseria.rate_limits.{$nombre}"))
                ->by(($request->user()?->getAuthIdentifier() ?? $request->ip()).'|'.$nombre));
        }

        // Rutas de cuenta con ventanas propias: [intentos, minutos]. Cada una
        // necesita un limitador con nombre; escritos como número
        // (throttle:6,1) compartían un único contador por IP o por usuario,
        // y pedir recuperación de contraseña bloqueaba el login.
        $limitesDeCuenta = [
            'autenticacion' => [6, 1],     // login y registro, por IP
            'recuperacion' => [10, 60],    // olvidé / restablecer contraseña, por IP
            'baja-cuenta' => [6, 1],       // DELETE /auth/me, por usuario
            'dispositivos' => [10, 60],    // registro del token push, por usuario
        ];

        foreach ($limitesDeCuenta as $nombre => [$intentos, $minutos]) {
            RateLimiter::for($nombre, fn (Request $request): Limit => Limit::perMinutes($minutos, $intentos)
                ->by(($request->user()?->getAuthIdentifier() ?? $request->ip()).'|'.$nombre));
        }
    }
}
