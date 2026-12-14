<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Alumno;
use App\Models\Grupo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GrupoController extends Controller
{
    /**
     * Lista para pasar asistencia. La pertenencia la revisa la ruta (can:ver-grupo). Incluye bajas con activo=false.
     * Con ?materia_id se agregan al final, como recursador, los que recursan esa materia en este grupo.
     */
    public function alumnos(Request $request, Grupo $grupo): JsonResponse
    {
        $request->validate(['materia_id' => ['nullable', 'integer']]);
        $fila = fn (Alumno $a, string $situacion) => $a->only(['id', 'matricula', 'nombre']) + [
            'activo' => (bool) $a->activo,
            'situacion_academica' => $situacion,
        ];

        $lista = $grupo->alumnos()->orderBy('nombre')->get()->toBase()->map(fn ($a) => $fila($a, $a->pivot->situacion_academica));
        if ($materiaId = $request->integer('materia_id')) {
            $lista = $lista->merge(Alumno::whereHas('recursamientos', fn ($q) => $q
                ->where('grupo_id', $grupo->id)->where('materia_id', $materiaId))
                ->orderBy('nombre')->get()->map(fn ($a) => $fila($a, 'recursador')));
        }

        return response()->json($lista);
    }
}
