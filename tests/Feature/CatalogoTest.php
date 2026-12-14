<?php

namespace Tests\Feature;

use App\Models\Grado;
use App\Models\Grupo;
use App\Models\Materia;
use App\Models\PeriodoEscolar;
use App\Models\Plantel;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Edición y baja de catálogos (v1.11.0). Datos del PruebasSeeder. */
class CatalogoTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(Usuario::where('username', 'admin')->firstOrFail());
    }

    private function grupo(string $grado, string $letra): Grupo
    {
        return Grupo::where('letra', $letra)->whereHas('grado', fn ($q) => $q->where('nombre', $grado))->firstOrFail();
    }

    public function test_solo_quien_gestiona_catalogos(): void
    {
        $this->actingAs(Usuario::where('username', 'docente1')->firstOrFail());
        $this->putJson('/api/catalogos/grados/'.Grado::first()->id, ['nombre' => '9'])->assertForbidden();
        $this->deleteJson('/api/catalogos/grados/'.Grado::first()->id)->assertForbidden();
    }

    public function test_periodo_se_corrige_y_siempre_queda_uno_activo(): void
    {
        $activo = PeriodoEscolar::activo();
        $this->assertSame('2026-A', $activo->nombre);

        // Corregir nombre y fechas del activo
        $this->putJson("/api/catalogos/periodos-escolares/{$activo->id}", [
            'nombre' => '2026-A', 'fecha_inicio' => '2026-08-31', 'fecha_fin' => '2026-12-18',
        ])->assertOk()->assertJson(['estado' => 'activo']);

        // El activo no se cierra ni se elimina directamente
        $this->putJson("/api/catalogos/periodos-escolares/{$activo->id}", ['nombre' => '2026-A', 'estado' => 'cerrado'])
            ->assertUnprocessable()->assertJsonValidationErrors('estado');
        $this->deleteJson("/api/catalogos/periodos-escolares/{$activo->id}")->assertStatus(409);

        // Uno nuevo cerrado, luego se activa: cierra el anterior
        $nuevo = $this->postJson('/api/catalogos/periodos-escolares', [
            'nombre' => '2027-B', 'fecha_inicio' => '2027-02-15', 'fecha_fin' => '2027-07-16', 'estado' => 'cerrado',
        ])->assertCreated()->json('id');
        $this->assertTrue($activo->fresh()->estado === 'activo');
        $this->putJson("/api/catalogos/periodos-escolares/{$nuevo}", ['nombre' => '2027-B', 'estado' => 'activo'])->assertOk();
        $this->assertSame('cerrado', $activo->fresh()->estado);
        $this->assertSame(1, PeriodoEscolar::where('estado', 'activo')->count());

        // Nombre repetido y fechas al revés
        $this->putJson("/api/catalogos/periodos-escolares/{$nuevo}", ['nombre' => '2026-A'])->assertJsonValidationErrors('nombre');
        $this->putJson("/api/catalogos/periodos-escolares/{$nuevo}", ['nombre' => '2027-B', 'fecha_inicio' => '2027-07-16', 'fecha_fin' => '2027-02-15'])
            ->assertJsonValidationErrors('fecha_fin');

        // El 2026-A (ya cerrado) tiene grupos: no se elimina. Uno vacío y cerrado sí.
        $this->deleteJson("/api/catalogos/periodos-escolares/{$activo->id}")->assertStatus(409);
        $vacio = PeriodoEscolar::create(['nombre' => 'X', 'estado' => 'cerrado']);
        $this->deleteJson("/api/catalogos/periodos-escolares/{$vacio->id}")->assertNoContent();
    }

    public function test_grupo_se_corrige_sin_cambiar_periodo(): void
    {
        $g = $this->grupo('1', 'B');
        $dosId = Grado::where('nombre', '2')->value('id') ?? Grado::create(['nombre' => '2'])->id;

        $this->putJson("/api/catalogos/grupos/{$g->id}", ['grado_id' => $dosId, 'letra' => 'c', 'turno' => 'vespertino', 'periodo_id' => 999])
            ->assertOk()->assertJson(['grado' => '2', 'letra' => 'C', 'turno' => 'vespertino', 'periodo_id' => $g->periodo_id]);

        // Igual a otro grupo del periodo → 409
        $a = $this->grupo('1', 'A');
        $this->putJson("/api/catalogos/grupos/{$g->id}", ['grado_id' => $a->grado_id, 'letra' => 'A', 'turno' => $a->turno])->assertStatus(409);

        // Con alumnos no se elimina; uno vacío sí (y se le quita al orientador)
        $this->deleteJson("/api/catalogos/grupos/{$a->id}")->assertStatus(409)
            ->assertJson(['message' => 'El grupo tiene alumnos, horarios o recursadores; no se puede eliminar.']);
        $vacio = Grupo::create(['grado_id' => $a->grado_id, 'plantel_id' => $a->plantel_id, 'periodo_id' => $a->periodo_id, 'letra' => 'Z', 'turno' => 'matutino']);
        Usuario::where('username', 'orientador1')->first()->gruposOrientados()->attach($vacio->id);
        $this->deleteJson("/api/catalogos/grupos/{$vacio->id}")->assertNoContent();
        $this->assertDatabaseMissing('orientador_grupo', ['grupo_id' => $vacio->id]);
    }

    public function test_materia_no_cambia_de_tipo_si_tiene_calificaciones(): void
    {
        $conCalif = Materia::where('clave', 'A0021')->firstOrFail();
        $this->putJson("/api/catalogos/materias/{$conCalif->id}", ['clave' => 'A0021', 'nombre' => 'Matemáticas I (corregida)'])
            ->assertOk()->assertJson(['nombre' => 'Matemáticas I (corregida)', 'tipo_evaluacion' => 'numerica']);
        $this->putJson("/api/catalogos/materias/{$conCalif->id}", ['clave' => 'A0021', 'nombre' => 'X', 'tipo_evaluacion' => 'alfanumerica'])
            ->assertJsonValidationErrors('tipo_evaluacion');
        $this->putJson("/api/catalogos/materias/{$conCalif->id}", ['clave' => 'A0022', 'nombre' => 'X'])->assertJsonValidationErrors('clave');
        $this->deleteJson("/api/catalogos/materias/{$conCalif->id}")->assertStatus(409);

        $nueva = Materia::create(['clave' => 'Z9', 'nombre' => 'Sin uso', 'tipo_evaluacion' => 'numerica']);
        $this->putJson("/api/catalogos/materias/{$nueva->id}", ['clave' => 'Z9', 'nombre' => 'Sin uso', 'tipo_evaluacion' => 'alfanumerica'])
            ->assertOk()->assertJson(['tipo_evaluacion' => 'alfanumerica']);
        $this->deleteJson("/api/catalogos/materias/{$nueva->id}")->assertNoContent();
    }

    public function test_plantel_y_grado(): void
    {
        $plantel = Plantel::firstOrFail();
        $this->putJson("/api/catalogos/planteles/{$plantel->id}", ['clave' => $plantel->clave, 'nombre' => 'COBACH Plantel 35 Tuxtla'])
            ->assertOk()->assertJson(['nombre' => 'COBACH Plantel 35 Tuxtla']);
        $this->deleteJson("/api/catalogos/planteles/{$plantel->id}")->assertStatus(409);

        $uno = Grado::where('nombre', '1')->firstOrFail();
        $this->putJson("/api/catalogos/grados/{$uno->id}", ['nombre' => '3'])->assertJsonValidationErrors('nombre');
        $this->deleteJson("/api/catalogos/grados/{$uno->id}")->assertStatus(409);
        $suelto = Grado::create(['nombre' => '9']);
        $this->deleteJson("/api/catalogos/grados/{$suelto->id}")->assertNoContent();
        $this->deleteJson("/api/catalogos/grados/{$suelto->id}")->assertNotFound();
    }

    /** Las reglas que usa la API responden en español (antes required_without salía en inglés). */
    public function test_mensajes_de_validacion_en_espanol(): void
    {
        $this->getJson('/api/horarios')->assertUnprocessable()
            ->assertJsonPath('errors.grupo_id.0', 'El campo grupo es obligatorio cuando no se indica docente.');
        $this->getJson('/api/asistencias/historial?alumno_id=1&fecha_inicio=2026-10-10&fecha_fin=2026-10-01')
            ->assertJsonPath('errors.fecha_fin.0', 'El campo fecha de fin debe ser una fecha igual o posterior a fecha de inicio.');
    }
}
