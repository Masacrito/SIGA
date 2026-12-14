<?php

namespace App\Http\Controllers\Api\Catalogos;

use App\Http\Controllers\Controller;
use App\Models\Plantel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** CU-11 */
class PlantelController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Plantel::orderBy('nombre')->get());
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(Plantel::create($this->validar($request)), 201);
    }

    public function update(Request $request, Plantel $plantel): JsonResponse
    {
        $plantel->update($this->validar($request, $plantel));

        return response()->json($plantel);
    }

    public function destroy(Plantel $plantel): JsonResponse
    {
        return $this->eliminarSiNoSeUsa($plantel, 'El plantel tiene grupos; no se puede eliminar.');
    }

    private function validar(Request $request, ?Plantel $plantel = null): array
    {
        return $request->validate([
            'clave' => ['required', 'string', 'max:20', Rule::unique('planteles', 'clave')->ignore($plantel)],
            'nombre' => ['required', 'string', 'max:150'],
        ]);
    }
}
