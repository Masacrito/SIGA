<?php

namespace App\Http\Controllers\Api\Catalogos;

use App\Http\Controllers\Controller;
use App\Models\Calificacion;
use App\Models\Materia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** CU-11 */
class MateriaController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Materia::orderBy('nombre')->get());
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(Materia::create($this->validar($request) + ['tipo_evaluacion' => 'numerica']), 201);
    }

    /** El tipo de evaluación no cambia si ya hay calificaciones: dejaría números donde va A/NA (o al revés). */
    public function update(Request $request, Materia $materia): JsonResponse
    {
        $datos = $this->validar($request, $materia);

        if (isset($datos['tipo_evaluacion']) && $datos['tipo_evaluacion'] !== $materia->tipo_evaluacion
            && Calificacion::where('materia_id', $materia->id)->exists()) {
            throw ValidationException::withMessages(['tipo_evaluacion' => 'La materia ya tiene calificaciones; no se puede cambiar su tipo de evaluación.']);
        }
        $materia->update($datos);

        return response()->json($materia);
    }

    public function destroy(Materia $materia): JsonResponse
    {
        return $this->eliminarSiNoSeUsa($materia, 'La materia tiene horarios o calificaciones; no se puede eliminar.');
    }

    private function validar(Request $request, ?Materia $materia = null): array
    {
        return $request->validate([
            'clave' => ['required', 'string', 'max:10', Rule::unique('materias', 'clave')->ignore($materia)],
            'nombre' => ['required', 'string', 'max:200'],
            'tipo_evaluacion' => ['sometimes', 'in:numerica,alfanumerica'],
        ]);
    }
}
