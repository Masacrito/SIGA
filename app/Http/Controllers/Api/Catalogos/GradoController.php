<?php

namespace App\Http\Controllers\Api\Catalogos;

use App\Http\Controllers\Controller;
use App\Models\Grado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** CU-11 */
class GradoController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Grado::orderBy('nombre')->get());
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(Grado::create($this->validar($request)), 201);
    }

    public function update(Request $request, Grado $grado): JsonResponse
    {
        $grado->update($this->validar($request, $grado));

        return response()->json($grado);
    }

    public function destroy(Grado $grado): JsonResponse
    {
        return $this->eliminarSiNoSeUsa($grado, 'El grado tiene grupos; no se puede eliminar.');
    }

    private function validar(Request $request, ?Grado $grado = null): array
    {
        return $request->validate([
            'nombre' => ['required', 'string', 'max:10', Rule::unique('grados', 'nombre')->ignore($grado)],
        ]);
    }
}
