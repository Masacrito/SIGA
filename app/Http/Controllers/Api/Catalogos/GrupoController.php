<?php

namespace App\Http\Controllers\Api\Catalogos;

use App\Http\Controllers\Controller;
use App\Models\Grupo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** CU-11 */
class GrupoController extends Controller
{
    /** ?periodo_id= filtra; sin él, todos los periodos. */
    public function index(Request $request): JsonResponse
    {
        $grupos = Grupo::with('grado')
            ->when($request->integer('periodo_id'), fn ($q, $id) => $q->where('periodo_id', $id))
            ->get()
            ->sortBy(fn (Grupo $g) => [$g->periodo_id, $g->grado->nombre, $g->letra, $g->turno]);

        return response()->json($grupos->map->aApi()->values());
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $this->validar($request, [
            'plantel_id' => ['required', 'integer', 'exists:planteles,id'],
            'periodo_id' => ['required', 'integer', 'exists:periodos_escolares,id'],
        ]);
        abort_if(Grupo::where($datos)->exists(), 409, 'Ese grupo ya existe en el periodo.');

        return response()->json(Grupo::create($datos)->load('grado')->aApi(), 201);
    }

    /**
     * Corrige grado, letra o turno. El periodo y el plantel no cambian: sus
     * inscripciones y horarios son de ese periodo.
     */
    public function update(Request $request, Grupo $grupo): JsonResponse
    {
        $datos = $this->validar($request);
        abort_if(Grupo::where($datos + $grupo->only('plantel_id', 'periodo_id'))->whereKeyNot($grupo->id)->exists(),
            409, 'Ese grupo ya existe en el periodo.');
        $grupo->update($datos);

        return response()->json($grupo->load('grado')->aApi());
    }

    public function destroy(Grupo $grupo): JsonResponse
    {
        return $this->eliminarSiNoSeUsa($grupo, 'El grupo tiene alumnos, horarios o recursadores; no se puede eliminar.');
    }

    private function validar(Request $request, array $extra = []): array
    {
        $datos = $request->validate([
            'grado_id' => ['required', 'integer', 'exists:grados,id'],
            'letra' => ['required', 'string', 'size:1', 'alpha'],
            'turno' => ['required', 'in:matutino,vespertino'],
        ] + $extra);
        $datos['letra'] = mb_strtoupper($datos['letra']);

        return $datos;
    }
}
