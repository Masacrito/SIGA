<?php

namespace App\Models;

use Database\Factories\UsuarioFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Usuario extends Authenticatable
{
    /** @use HasFactory<UsuarioFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $table = 'usuarios';

    protected $fillable = [
        'rol_id',
        'nombre',
        'username',
        'password',
        'correo',
        'activo',
    ];

    /** es_super_admin no es asignable en masa: solo lo pone SuperAdminSeeder. */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'es_super_admin' => 'boolean',
            'activo' => 'boolean',
            'debe_cambiar_password' => 'boolean',
        ];
    }

    public function rol(): BelongsTo
    {
        return $this->belongsTo(Rol::class, 'rol_id');
    }

    public function docente(): HasOne
    {
        return $this->hasOne(Docente::class, 'usuario_id');
    }

    /** Grupos asignados a un orientador (CU-18). */
    public function gruposOrientados(): BelongsToMany
    {
        return $this->belongsToMany(Grupo::class, 'orientador_grupo', 'usuario_id', 'grupo_id');
    }

    /**
     * Docente u orientador → su fila en docentes (los horarios cuelgan de ella; los
     * orientadores también dan clase). Si cambia de rol la fila se queda, sus horarios
     * la referencian. Si deja de ser orientador pierde sus grupos: si no, seguiría
     * viendo a sus alumnos. Sin numero_empleado en $datos se conserva el que tenía.
     */
    public function sincronizarRol(array $datos): void
    {
        $rol = Rol::whereKey($this->rol_id)->value('nombre');

        if ($rol !== 'orientador') {
            $this->gruposOrientados()->detach();
        }
        if (in_array($rol, Rol::FRENTE_A_GRUPO, true)) {
            $this->docente()->updateOrCreate([], array_intersect_key($datos, ['numero_empleado' => true]));
        }
    }

    public function dispositivos(): HasMany
    {
        return $this->hasMany(Dispositivo::class, 'usuario_id');
    }

    /** Slugs de permiso efectivos del usuario (vacío = ninguno). */
    public function permisos(): array
    {
        return $this->rol?->permisos->pluck('nombre')->all() ?? [];
    }

    /** El súper admin pasa cualquier verificación de permiso. */
    public function tienePermiso(string $permiso): bool
    {
        return $this->es_super_admin || in_array($permiso, $this->permisos(), true);
    }

    /**
     * Pertenencia (el "sobre quién" del permiso): el docente ve los grupos
     * donde tiene horario y el orientador los que tiene asignados.
     * Quien tenga ver_todos_los_grupos (administrador) ve cualquiera.
     */
    public function puedeVerGrupo(Grupo $grupo): bool
    {
        return $this->tienePermiso('ver_todos_los_grupos')
            || $this->gruposOrientados()->whereKey($grupo->id)->exists()
            || $grupo->horarios()->whereHas('docente', fn ($q) => $q->where('usuario_id', $this->id))->exists();
    }

    /**
     * Un alumno es visible si su grupo del periodo activo lo es, o uno donde
     * recursa una materia (expediente, observaciones, calificaciones). Sin
     * inscripción activa solo lo ve quien ve todo.
     */
    public function puedeVerAlumno(Alumno $alumno): bool
    {
        return $this->tienePermiso('ver_todos_los_grupos')
            || $this->veAlgunGrupo($alumno->gruposDelPeriodo(PeriodoEscolar::activo()?->id));
    }

    /** @param  int[]  $grupoIds */
    public function veAlgunGrupo(array $grupoIds): bool
    {
        return $grupoIds && Grupo::visiblesPara($this)->whereKey($grupoIds)->exists();
    }

    /** Pasar lista en un horario: el docente dueño, o quien ve todos los grupos (suplencias). */
    public function puedeUsarHorario(Horario $horario): bool
    {
        return $this->tienePermiso('ver_todos_los_grupos')
            || ($this->docente && $this->docente->id === $horario->docente_id);
    }
}
