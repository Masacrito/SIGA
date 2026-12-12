<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Materia que el alumno recursa en otro grupo: aparece en la lista de ese horario como recursador. */
class Recursamiento extends Model
{
    protected $table = 'recursamientos';

    public $timestamps = false;

    protected $fillable = ['alumno_id', 'grupo_id', 'materia_id'];

    /** Forma Recursamiento de openapi.yaml (requiere grupo.grado y materia). */
    public function aApi(): array
    {
        return [
            'id' => $this->id,
            'grupo' => $this->grupo->aApi(),
            'materia' => $this->materia->only(['id', 'clave', 'nombre']),
        ];
    }

    public function alumno(): BelongsTo
    {
        return $this->belongsTo(Alumno::class, 'alumno_id');
    }

    public function grupo(): BelongsTo
    {
        return $this->belongsTo(Grupo::class, 'grupo_id');
    }

    public function materia(): BelongsTo
    {
        return $this->belongsTo(Materia::class, 'materia_id');
    }
}
