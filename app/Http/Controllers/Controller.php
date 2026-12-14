<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;

abstract class Controller
{
    /**
     * Respuesta de los endpoints que ya están declarados (y protegidos) pero
     * todavía sin lógica. Mientras tanto, móvil y web usan el mock de Prism.
     */
    protected function noImplementado(): JsonResponse
    {
        return response()->json([
            'message' => 'Endpoint no implementado todavía.',
            'endpoint' => request()->method().' /'.request()->path(),
        ], 501);
    }

    /**
     * Baja de un registro de catálogo: si algo lo usa (llave foránea RESTRICT),
     * responde 409 en vez de 500. SQLSTATE 23000 = violación de integridad (MySQL y SQLite).
     */
    protected function eliminarSiNoSeUsa(Model $registro, string $enUso): JsonResponse
    {
        try {
            $registro->delete();
        } catch (QueryException $e) {
            abort_unless($e->getCode() === '23000', 500, $e->getMessage());
            abort(409, $enUso);
        }

        return response()->json(null, 204);
    }
}
