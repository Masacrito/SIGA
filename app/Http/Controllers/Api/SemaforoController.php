<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Grupo;
use App\Models\Inscripcion;
use App\Models\PeriodoEscolar;
use App\Models\Recursamiento;
use App\Support\Semaforo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SemaforoController extends Controller
{
    /**
     * CU-06: alumnos activos de los grupos que ve el usuario, del más al menos
     * faltista. Las bajas no aparecen. Los que recursan una materia en esos
     * grupos salen como recursador (una vez; si también se ve su grupo, con su grupo).
     */
    public function index(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'grupo_id' => ['nullable', 'integer', 'exists:grupos,id'],
            'nivel' => ['nullable', 'in:bajo,medio,alto'],
        ]);
        $periodo = PeriodoEscolar::activo();
        abort_unless($periodo, 422, 'No hay un periodo escolar activo.');

        $grupos = Grupo::visiblesPara($request->user())->where('periodo_id', $periodo->id)->with('grado')->get()->keyBy('id');
        if (isset($datos['grupo_id'])) {
            abort_unless($grupos->has($datos['grupo_id']), 403, 'No tienes permiso para realizar esta acción.');
            $grupos = $grupos->only([$datos['grupo_id']]);
        }

        $inscripciones = Inscripcion::with('alumno')
            ->where('periodo_id', $periodo->id)
            ->whereIn('grupo_id', $grupos->keys())
            ->whereRelation('alumno', 'activo', true)
            ->get();
        $recursan = Recursamiento::with('alumno')
            ->whereIn('grupo_id', $grupos->keys())
            ->whereNotIn('alumno_id', $inscripciones->pluck('alumno_id'))
            ->whereRelation('alumno', 'activo', true)
            ->get()->unique('alumno_id');
        $lista = $inscripciones->toBase()->map(fn (Inscripcion $i) => [$i->alumno, $i->grupo_id, $i->situacion_academica])
            ->merge($recursan->map(fn (Recursamiento $r) => [$r->alumno, $r->grupo_id, 'recursador']));
        $riesgo = Semaforo::calcular($lista->map(fn ($f) => $f[0]->id)->all(), $periodo->id);

        $filas = $lista
            ->map(fn ($f) => [
                'alumno' => $f[0]->only(['id', 'matricula', 'nombre', 'activo']) + ['situacion_academica' => $f[2]],
                'grupo' => $grupos[$f[1]]->aApi(),
            ] + $riesgo[$f[0]->id])
            ->when($datos['nivel'] ?? null, fn ($c, $nivel) => $c->where('nivel_riesgo', $nivel))
            ->sortBy([['porcentaje_inasistencia', 'desc'], ['alumno.nombre', 'asc']])
            ->values();

        return response()->json($filas);
    }
}
