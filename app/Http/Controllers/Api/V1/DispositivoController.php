<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DispositivoPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;

/**
 * BK-09 / BACK-001 (2026-12-01): registro de tokens de push del dispositivo.
 */
class DispositivoController extends Controller
{
    /** Formato de un token de Expo: ExponentPushToken[...] o ExpoPushToken[...]. */
    private const FORMATO_EXPO = '/^Expo(nent)?PushToken\[[A-Za-z0-9_\-]{10,200}\]$/';

    #[OA\Post(
        path: '/dispositivos',
        summary: 'Registrar el token de push del dispositivo',
        description: 'Idempotente por token. Si el token estaba asociado a otra cuenta (el teléfono cambió de usuario), se reasigna a la cuenta actual.',
        tags: ['Notificaciones'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['token', 'plataforma'], properties: [
            new OA\Property(property: 'token', type: 'string', example: 'ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]'),
            new OA\Property(property: 'plataforma', type: 'string', enum: ['android', 'ios']),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'Dispositivo registrado.'),
            new OA\Response(response: 200, description: 'Ya estaba registrado.'),
            new OA\Response(response: 422, description: 'Token o plataforma inválidos.'),
        ],
    )]
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:255', 'regex:'.self::FORMATO_EXPO],
            'plataforma' => ['required', 'string', 'in:android,ios'],
        ]);

        $cuentaId = (int) $request->user()->getAuthIdentifier();

        $creado = DB::transaction(function () use ($validated, $cuentaId): bool {
            $existente = DispositivoPush::query()->where('token', $validated['token'])->lockForUpdate()->first();

            if ($existente === null) {
                DispositivoPush::query()->create([
                    'cuenta_id' => $cuentaId,
                    'plataforma' => $validated['plataforma'],
                    'proveedor' => 'expo',
                    'token' => $validated['token'],
                ]);

                return true;
            }

            $existente->update([
                'cuenta_id' => $cuentaId,
                'plataforma' => $validated['plataforma'],
                'invalidado_en' => null,
            ]);

            return false;
        });

        return response()->json(
            ['message' => $creado ? 'Dispositivo registrado.' : 'El dispositivo ya estaba registrado.'],
            $creado ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    #[OA\Delete(
        path: '/dispositivos',
        summary: 'Dar de baja el token de push del dispositivo',
        description: 'Solo borra el token si pertenece a la cuenta autenticada. Siempre 200 (no revela tokens ajenos).',
        tags: ['Notificaciones'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['token'], properties: [
            new OA\Property(property: 'token', type: 'string'),
        ])),
        responses: [new OA\Response(response: 200, description: 'Dispositivo dado de baja.')],
    )]
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['token' => ['required', 'string', 'max:255']]);

        DispositivoPush::query()
            ->where('token', $validated['token'])
            ->where('cuenta_id', $request->user()->getAuthIdentifier())
            ->delete();

        return response()->json(['message' => 'Dispositivo dado de baja.']);
    }
}
