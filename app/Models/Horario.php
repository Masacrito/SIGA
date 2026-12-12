<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Horario extends Model
{
    protected $table = 'horarios';

    public $timestamps = false;

    protected $fillable = [
        'grupo_id',
        'materia_id',
        'docente_id',
        'dia_semana',
        'hora_inicio',
        'hora_fin',
    ];

    protected function casts(): array
    {
        return [
            'dia_semana' => 'integer',
        ];
    }

    /** Forma HorarioAdmin de openapi.yaml (requiere grupo.grado, materia, docente.usuario y sesiones_count). */
    public function aApiAdmin(): array
    {
        return [
            'id' => $this->id,
            'grupo' => $this->grupo->aApi(),
            'materia' => $this->materia->only(['id', 'clave', 'nombre']),
            'docente' => [
                'id' => $this->docente->id,
                'usuario_id' => $this->docente->usuario_id,
                'nombre' => $this->docente->usuario->nombre,
            ],
            'dia_semana' => $this->dia_semana,
            'hora_inicio' => substr($this->hora_inicio, 0, 5),
            'hora_fin' => substr($this->hora_fin, 0, 5),
            'listas_capturadas' => (int) $this->sesiones_count,
        ];
    }

    /** ¿La fecha (Y-m-d) cae en el día de la semana de este horario? 1=lunes ... 7=domingo */
    public function correspondeA(string $fecha): bool
    {
        return Carbon::parse($fecha)->dayOfWeekIso === $this->dia_semana;
    }

    /** IDs de los alumnos de este horario, de entre los dados: inscritos en el grupo o que recursan aquí la materia. */
    public function alumnosInscritos(array $alumnoIds): array
    {
        return Inscripcion::where('grupo_id', $this->grupo_id)->whereIn('alumno_id', $alumnoIds)->pluck('alumno_id')
            ->merge(Recursamiento::where('grupo_id', $this->grupo_id)->where('materia_id', $this->materia_id)
                ->whereIn('alumno_id', $alumnoIds)->pluck('alumno_id'))
            ->all();
    }

    public function grupo(): BelongsTo
    {
        return $this->belongsTo(Grupo::class, 'grupo_id');
    }

    public function materia(): BelongsTo
    {
        return $this->belongsTo(Materia::class, 'materia_id');
    }

    public function docente(): BelongsTo
    {
        return $this->belongsTo(Docente::class, 'docente_id');
    }

    public function sesiones(): HasMany
    {
        return $this->hasMany(SesionClase::class, 'horario_id');
    }
}
