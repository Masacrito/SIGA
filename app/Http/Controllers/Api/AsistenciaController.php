<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Alumno;
use App\Models\Asistencia;
use App\Models\Grupo;
use App\Models\Horario;
use App\Models\PeriodoEscolar;
use App\Models\SesionClase;
use App\Models\Usuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AsistenciaController extends Controller
{
    private const ESTADOS = ['presente', 'ausente', 'retardo', 'justificado'];

    private const NO_PERTENECE = 'no pertenece al grupo de este horario';

    /** CU-03 online, un alumno. La sesión debe estar abierta (POST /sesiones-clase). */
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'sesion_clase_id' => ['required', 'integer', 'exists:sesiones_clase,id'],
            'alumno_id' => ['required', 'integer'],
            'estado' => ['required', Rule::in(self::ESTADOS)],
        ]);

        $sesion = $this->sesionAbierta($datos['sesion_clase_id']);

        if (! $sesion->horario->alumnosInscritos([$datos['alumno_id']])) {
            throw ValidationException::withMessages(['alumno_id' => 'El alumno '.self::NO_PERTENECE.'.']);
        }

        if ($sesion->asistencias()->where('alumno_id', $datos['alumno_id'])->exists()) {
            return response()->json(['message' => 'Ya existe un registro de este alumno en esta sesión.'], 409);
        }

        return response()->json($this->crearOnline($sesion, $datos['alumno_id'], $datos['estado'], $request), 201);
    }

    /** CU-03 online, todo el grupo. Errores por fila, sin abortar el resto. */
    public function lote(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'sesion_clase_id' => ['required', 'integer', 'exists:sesiones_clase,id'],
            'registros' => ['required', 'array', 'min:1'],
            'registros.*.alumno_id' => ['required', 'integer', 'distinct'],
            'registros.*.estado' => ['required', Rule::in(self::ESTADOS)],
        ]);

        $sesion = $this->sesionAbierta($datos['sesion_clase_id']);
        $registros = collect($datos['registros']);
        $inscritos = $sesion->horario->alumnosInscritos($registros->pluck('alumno_id')->all());
        $yaRegistrados = $sesion->asistencias()->pluck('alumno_id')->all();

        $asistencias = [];
        $errores = [];
        foreach ($registros as $r) {
            $motivo = match (true) {
                ! in_array($r['alumno_id'], $inscritos) => self::NO_PERTENECE,
                in_array($r['alumno_id'], $yaRegistrados) => 'ya tiene registro en esta sesión',
                default => null,
            };
            $motivo
                ? $errores[] = ['alumno_id' => $r['alumno_id'], 'motivo' => $motivo]
                : $asistencias[] = $this->crearOnline($sesion, $r['alumno_id'], $r['estado'], $request);
        }

        return response()->json(['creadas' => count($asistencias), 'errores' => $errores, 'asistencias' => $asistencias], 201);
    }

    /**
     * CU-04 offline. Idempotente por uuid_local: reintentar el mismo envío es seguro.
     * Si ya hay registro de ese alumno en esa sesión (otro uuid_local o captura en línea),
     * decide resolverConflicto().
     */
    public function sincronizar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'listas' => ['required', 'array', 'min:1'],
            'listas.*.horario_id' => ['required', 'integer'],
            'listas.*.fecha' => ['required', 'date_format:Y-m-d'],
            'listas.*.registros' => ['required', 'array', 'min:1'],
            'listas.*.registros.*.uuid_local' => ['required', 'uuid'],
            'listas.*.registros.*.alumno_id' => ['required', 'integer'],
            'listas.*.registros.*.estado' => ['required', Rule::in(self::ESTADOS)],
            'listas.*.registros.*.capturada_en' => ['required', 'date'],
        ]);

        $resultados = [];
        foreach ($datos['listas'] as $lista) {
            $horario = Horario::find($lista['horario_id']);
            $motivoLista = match (true) {
                ! $horario => 'el horario no existe',
                ! $request->user()->can('usar-horario', $horario) => 'el horario no está asignado a este usuario',
                ! $horario->correspondeA($lista['fecha']) => 'la fecha no corresponde al día de este horario',
                default => null,
            };
            $sesion = $motivoLista ? null : SesionClase::abrir($horario->id, $lista['fecha']);
            if ($sesion?->cancelada) {
                $motivoLista = 'la sesión de clase está cancelada';
            }
            $inscritos = $motivoLista ? [] : $horario->alumnosInscritos(array_column($lista['registros'], 'alumno_id'));

            foreach ($lista['registros'] as $r) {
                $capturada = Carbon::parse($r['capturada_en'])->setTimezone(config('app.timezone'));
                // ponytail: sin bloqueo; si dos envíos iguales llegan a la vez, el segundo choca con el unique y la app reintenta
                $porUuid = Asistencia::firstWhere('uuid_local', $r['uuid_local']);
                $existente = $sesion?->asistencias()->firstWhere('alumno_id', $r['alumno_id']);
                $resultados[] = ['uuid_local' => $r['uuid_local']] + match (true) {
                    (bool) $porUuid => ['estado_sync' => 'duplicado', 'asistencia_id' => $porUuid->id],
                    (bool) $motivoLista => ['estado_sync' => 'error', 'asistencia_id' => null, 'motivo' => $motivoLista],
                    ! in_array($r['alumno_id'], $inscritos) => ['estado_sync' => 'error', 'asistencia_id' => null, 'motivo' => 'alumno_id '.self::NO_PERTENECE],
                    (bool) $existente => $this->resolverConflicto($existente, $r, $capturada, $request->user()),
                    default => ['estado_sync' => 'creado', 'asistencia_id' => $sesion->asistencias()->create([
                        'alumno_id' => $r['alumno_id'],
                        'registrado_por' => $request->user()->id,
                        'estado' => $r['estado'],
                        'uuid_local' => $r['uuid_local'],
                        'capturada_en' => $capturada,
                        'origen' => 'offline',
                        'sincronizada_en' => now(),
                    ])->id],
                };
            }
        }

        return response()->json(['resultados' => $resultados]);
    }

    /**
     * Política de conflicto (Kevin, 2026-12-13, opción c): gana la captura más reciente
     * del mismo usuario ("actualizado"). Se conserva lo guardado ("conflicto", la app solo
     * avisa) si ya está justificada, si la capturó otra persona (suplencia) o si lo guardado
     * es más reciente.
     */
    private function resolverConflicto(Asistencia $existente, array $r, Carbon $capturada, Usuario $usuario): array
    {
        $motivo = match (true) {
            $existente->estado === 'justificado' => 'la falta ya está justificada',
            (int) $existente->registrado_por !== $usuario->id => "la capturó {$existente->registradoPor->nombre}",
            $capturada->lte($existente->capturada_en) => 'ya hay una captura más reciente',
            default => null,
        };
        if ($motivo) {
            return ['estado_sync' => 'conflicto', 'asistencia_id' => $existente->id, 'motivo' => "no se aplicó: {$motivo}"];
        }

        $existente->update([
            'estado' => $r['estado'],
            'uuid_local' => $r['uuid_local'],
            'capturada_en' => $capturada,
            'origen' => 'offline',
            'sincronizada_en' => now(),
        ]);

        return ['estado_sync' => 'actualizado', 'asistencia_id' => $existente->id];
    }

    /**
     * CU-05: asistencias de un alumno (todo el periodo, aunque haya cambiado de
     * grupo) o de un grupo. Se pide uno de los dos: sin filtro serían decenas de miles.
     */
    public function historial(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'alumno_id' => ['required_without:grupo_id', 'nullable', 'integer', 'exists:alumnos,id'],
            'grupo_id' => ['required_without:alumno_id', 'nullable', 'integer', 'exists:grupos,id'],
            'periodo_id' => ['nullable', 'integer', 'exists:periodos_escolares,id'],
            'materia_id' => ['nullable', 'integer'],
            'fecha_inicio' => ['nullable', 'date'],
            'fecha_fin' => ['nullable', 'date', 'after_or_equal:fecha_inicio'],
        ]);
        $periodoId = $datos['periodo_id'] ?? PeriodoEscolar::activo()?->id;

        // Pertenencia: el grupo pedido, o el del alumno (o donde recursa), debe ser visible
        $grupos = isset($datos['grupo_id']) ? [$datos['grupo_id']] : Alumno::find($datos['alumno_id'])->gruposDelPeriodo($periodoId);
        abort_unless($request->user()->veAlgunGrupo($grupos), 403, 'No tienes permiso para realizar esta acción.');

        $filas = Asistencia::query()
            ->with(['alumno:id,matricula,nombre', 'sesion.horario.materia:id,clave,nombre', 'sesion.horario.grupo.grado', 'justificacion:id,asistencia_id,motivo'])
            ->join('sesiones_clase as s', 's.id', '=', 'asistencias.sesion_clase_id')
            ->join('horarios as h', 'h.id', '=', 's.horario_id')
            ->join('grupos as g', 'g.id', '=', 'h.grupo_id')
            ->join('alumnos as al', 'al.id', '=', 'asistencias.alumno_id')
            ->where('g.periodo_id', $periodoId)
            ->when($datos['alumno_id'] ?? null, fn ($q, $id) => $q->where('asistencias.alumno_id', $id))
            ->when($datos['grupo_id'] ?? null, fn ($q, $id) => $q->where('h.grupo_id', $id))
            ->when($datos['materia_id'] ?? null, fn ($q, $id) => $q->where('h.materia_id', $id))
            ->when($datos['fecha_inicio'] ?? null, fn ($q, $f) => $q->whereDate('s.fecha', '>=', $f))
            ->when($datos['fecha_fin'] ?? null, fn ($q, $f) => $q->whereDate('s.fecha', '<=', $f))
            ->orderByDesc('s.fecha')->orderByDesc('h.hora_inicio')->orderBy('al.nombre')
            ->select('asistencias.*')
            ->get();

        return response()->json($filas->map(fn (Asistencia $a) => [
            'id' => $a->id,
            'fecha' => $a->sesion->fecha->toDateString(),
            'hora_inicio' => substr($a->sesion->horario->hora_inicio, 0, 5),
            'estado' => $a->estado,
            'origen' => $a->origen,
            'capturada_en' => $a->capturada_en?->toIso8601String(),
            'alumno' => $a->alumno->only(['id', 'matricula', 'nombre']),
            'materia' => $a->sesion->horario->materia->only(['id', 'clave', 'nombre']),
            'grupo' => $a->sesion->horario->grupo->aApi(),
            'motivo_justificacion' => $a->justificacion?->motivo,
        ]));
    }

    /** Sesión del docente y no cancelada; si no, 403 / 409. */
    private function sesionAbierta(int $id): SesionClase
    {
        $sesion = SesionClase::with('horario')->findOrFail($id);
        Gate::authorize('usar-horario', $sesion->horario);
        abort_if($sesion->cancelada, 409, "La sesión de clase está cancelada: {$sesion->motivo_cancelacion}");

        return $sesion;
    }

    private function crearOnline(SesionClase $sesion, int $alumnoId, string $estado, Request $request): Asistencia
    {
        return $sesion->asistencias()->create([
            'alumno_id' => $alumnoId,
            'registrado_por' => $request->user()->id,
            'estado' => $estado,
            'capturada_en' => now(),
            'origen' => 'online',
        ]);
    }
}
