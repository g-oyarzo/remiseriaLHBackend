<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Persona;
use App\OpenApi\Schemas\ClienteSchema;
use App\OpenApi\Schemas\ErrorResponse;
use App\OpenApi\Schemas\PaginationMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;

class ClienteController extends Controller
{
    /**
     * GET /api/v1/admin/clientes
     */
    #[OA\Get(
        path: '/admin/clientes',
        summary: 'Listar clientes',
        tags: ['Admin - Clientes'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'per_page', in: 'query', required: false, description: 'Entre 1 y 100.', schema: new OA\Schema(type: 'integer', default: 15, minimum: 1, maximum: 100))],
        responses: [
            new OA\Response(
                response: 200,
                description: 'OK.',
                content: new OA\JsonContent(
                    allOf: [
                        new OA\Schema(ref: PaginationMeta::class),
                        new OA\Schema(properties: [
                            new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: ClienteSchema::class)),
                        ]),
                    ],
                ),
            ),
            new OA\Response(response: 403, description: 'La cuenta autenticada no tiene rol "administrador".', content: new OA\JsonContent(ref: ErrorResponse::class)),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        // BACK-007 (2026-12-01, aditivo): búsqueda parcial por nombre,
        // apellido, DNI o teléfono. Comodines de LIKE escapados.
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $query = Cliente::query()->with('persona.cuenta');

        if (! empty($validated['q'])) {
            $texto = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->whereHas('persona', function ($q) use ($texto): void {
                $q->where(function ($q) use ($texto): void {
                    $q->where('nombre', 'like', $texto)
                        ->orWhere('apellido', 'like', $texto)
                        ->orWhere('dni', 'like', $texto)
                        ->orWhere('telefono', 'like', $texto);
                });
            });
        }

        $clientes = $query->orderBy('persona_id')->paginate($this->porPagina($request));

        return response()->json($clientes);
    }

    /**
     * POST /api/v1/admin/clientes
     *
     * BACK-007 (2026-12-01): alta de un cliente sin cuenta (por ejemplo, el
     * que llama por teléfono). No crea credenciales: la cuenta la crea el
     * propio cliente al registrarse en la app.
     */
    #[OA\Post(
        path: '/admin/clientes',
        summary: 'Dar de alta un cliente (sin cuenta)',
        tags: ['Admin - Clientes'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['dni', 'nombre', 'apellido'], properties: [
            new OA\Property(property: 'dni', type: 'string', example: '30111222'),
            new OA\Property(property: 'nombre', type: 'string'),
            new OA\Property(property: 'apellido', type: 'string'),
            new OA\Property(property: 'telefono', type: 'string', nullable: true),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'Cliente creado.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: ClienteSchema::class)])),
            new OA\Response(response: 422, description: 'Error de validación (DNI ya registrado, etc.).'),
        ],
    )]
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->reglas(null));

        $cliente = DB::transaction(function () use ($validated): Cliente {
            $persona = Persona::query()->create([
                'dni' => $validated['dni'],
                'nombre' => $validated['nombre'],
                'apellido' => $validated['apellido'],
                'telefono' => $validated['telefono'] ?? null,
            ]);

            return Cliente::query()->create(['persona_id' => $persona->id]);
        });

        return response()->json([
            'message' => 'Cliente creado exitosamente.',
            'data' => $cliente->load('persona.cuenta'),
        ], Response::HTTP_CREATED);
    }

    /**
     * PUT /api/v1/admin/clientes/{cliente}
     *
     * BACK-007: corrige nombre, apellido, DNI y teléfono. No toca la cuenta
     * (email y contraseña son del cliente).
     */
    #[OA\Put(
        path: '/admin/clientes/{cliente}',
        summary: 'Actualizar los datos personales de un cliente',
        tags: ['Admin - Clientes'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'cliente', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Cliente actualizado.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: ClienteSchema::class)])),
            new OA\Response(response: 422, description: 'Error de validación.'),
        ],
    )]
    public function update(Request $request, Cliente $cliente): JsonResponse
    {
        $validated = $request->validate($this->reglas($cliente->persona_id));

        $cliente->persona()->update([
            'dni' => $validated['dni'],
            'nombre' => $validated['nombre'],
            'apellido' => $validated['apellido'],
            'telefono' => $validated['telefono'] ?? null,
        ]);

        return response()->json([
            'message' => 'Cliente actualizado exitosamente.',
            'data' => $cliente->fresh(['persona.cuenta']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function reglas(?int $personaId): array
    {
        return [
            'dni' => ['required', 'string', 'regex:/^\d{7,8}$/', Rule::unique('personas', 'dni')->ignore($personaId)],
            'nombre' => ['required', 'string', 'max:100'],
            'apellido' => ['required', 'string', 'max:100'],
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^\+?[\d\s\-()]{6,30}$/'],
        ];
    }

    /**
     * GET /api/v1/admin/clientes/{cliente}
     */
    #[OA\Get(
        path: '/admin/clientes/{cliente}',
        summary: 'Detalle de un cliente',
        description: 'Incluye sus últimos 5 viajes (por fecha_viaje).',
        tags: ['Admin - Clientes'],
        security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'cliente', in: 'path', required: true, description: 'persona_id del cliente.', schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'OK.', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: ClienteSchema::class)])),
            new OA\Response(response: 403, description: 'La cuenta autenticada no tiene rol "administrador".', content: new OA\JsonContent(ref: ErrorResponse::class)),
            new OA\Response(response: 404, description: 'Cliente inexistente.', content: new OA\JsonContent(ref: ErrorResponse::class)),
        ],
    )]
    public function show(Cliente $cliente): JsonResponse
    {
        $cliente->load(['persona.cuenta', 'viajes' => function ($query) {
            $query->latest('fecha_viaje')->limit(5);
        }]);

        return response()->json(['data' => $cliente]);
    }
}
