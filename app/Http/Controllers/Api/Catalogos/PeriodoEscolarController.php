<?php

namespace App\Http\Controllers\Api\Catalogos;

use App\Http\Controllers\Controller;
use App\Models\PeriodoEscolar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * CU-11. Siempre hay un solo periodo activo: activar uno cierra el anterior, y el
 * activo no se cierra ni se elimina directamente (pasar lista, el semáforo y las
 * plantillas trabajan sobre él).
 */
class PeriodoEscolarController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(PeriodoEscolar::orderByDesc('fecha_inicio')->orderByDesc('id')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $this->validar($request) + ['estado' => 'activo'];

        return response()->json($this->guardar(new PeriodoEscolar, $datos), 201);
    }

    public function update(Request $request, PeriodoEscolar $periodo): JsonResponse
    {
        $datos = $this->validar($request, $periodo);
        if ($periodo->estado === 'activo' && ($datos['estado'] ?? 'activo') === 'cerrado') {
            throw ValidationException::withMessages(['estado' => 'Este es el periodo activo. Para cerrarlo, activa otro.']);
        }

        return response()->json($this->guardar($periodo, $datos));
    }

    public function destroy(PeriodoEscolar $periodo): JsonResponse
    {
        abort_if($periodo->estado === 'activo', 409, 'El periodo activo no se puede eliminar.');

        return $this->eliminarSiNoSeUsa($periodo, 'El periodo tiene grupos, inscripciones o calificaciones; no se puede eliminar.');
    }

    private function guardar(PeriodoEscolar $periodo, array $datos): PeriodoEscolar
    {
        return DB::transaction(function () use ($periodo, $datos) {
            if (($datos['estado'] ?? null) === 'activo') {
                PeriodoEscolar::where('estado', 'activo')->whereKeyNot($periodo->id)->update(['estado' => 'cerrado']);
            }
            $periodo->fill($datos)->save();

            return $periodo;
        });
    }

    private function validar(Request $request, ?PeriodoEscolar $periodo = null): array
    {
        return $request->validate([
            'nombre' => ['required', 'string', 'max:20', Rule::unique('periodos_escolares', 'nombre')->ignore($periodo)],
            'fecha_inicio' => ['nullable', 'date'],
            'fecha_fin' => ['nullable', 'date', 'after:fecha_inicio'],
            'estado' => ['sometimes', 'in:activo,cerrado'],
        ]);
    }
}
