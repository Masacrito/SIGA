<?php

namespace Tests\Feature;

use App\Models\Grupo;
use App\Models\Horario;
use App\Models\Inscripcion;
use App\Models\Materia;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Recursador: va normal en su grupo y recursa una materia con otro grupo (contraturno). Datos del PruebasSeeder. */
class RecursamientoTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function como(string $username): static
    {
        return $this->actingAs(Usuario::where('username', $username)->firstOrFail());
    }

    private function grupo(string $grado, string $letra): Grupo
    {
        return Grupo::whereRelation('grado', 'nombre', $grado)->where('letra', $letra)->firstOrFail();
    }

    public function test_recursa_una_materia_en_otro_grupo_y_sale_solo_en_esa_lista(): void
    {
        $b1 = $this->grupo('1', 'B');
        $a3 = $this->grupo('3', 'A'); // vespertino; docente2 da A0023 los lunes
        $tlr = Materia::where('clave', 'A0023')->value('id');
        $alumnoId = Inscripcion::where('grupo_id', $b1->id)->value('alumno_id');
        $url = "/api/alumnos/{$alumnoId}/recursamientos";

        $this->como('admin');
        $this->postJson($url, ['grupo_id' => $b1->id, 'materia_id' => $tlr])->assertUnprocessable()->assertJsonValidationErrors('grupo_id');
        $this->postJson($url, ['grupo_id' => $a3->id, 'materia_id' => Materia::where('clave', 'A0021')->value('id')])
            ->assertUnprocessable()->assertJsonValidationErrors('materia_id');
        $r = $this->postJson($url, ['grupo_id' => $a3->id, 'materia_id' => $tlr])->assertCreated()
            ->assertJson(['grupo' => ['id' => $a3->id], 'materia' => ['clave' => 'A0023']])->json();
        $this->postJson($url, ['grupo_id' => $a3->id, 'materia_id' => $tlr])->assertUnprocessable();
        $antes = $this->getJson("/api/alumnos/{$alumnoId}")->assertOk()
            ->assertJsonCount(1, 'recursamientos')->assertJsonPath('grupo.id', $b1->id)->json('riesgo.clases');

        // Lista de 3° A: con la materia sale al final como recursador; sin ella, no
        $this->como('docente2');
        $this->getJson("/api/grupos/{$a3->id}/alumnos?materia_id={$tlr}")->assertOk()
            ->assertJsonPath('25.id', $alumnoId)->assertJsonPath('25.situacion_academica', 'recursador');
        $this->getJson("/api/grupos/{$a3->id}/alumnos")->assertOk()->assertJsonMissing(['id' => $alumnoId]);

        // Se le pasa lista en esa clase y cuenta en su semáforo
        $horario = Horario::where(['grupo_id' => $a3->id, 'materia_id' => $tlr, 'dia_semana' => 1])->first();
        $sesion = $this->postJson('/api/sesiones-clase', [
            'horario_id' => $horario->id, 'fecha' => Carbon::today()->next(Carbon::MONDAY)->toDateString(),
        ])->assertCreated()->json('id');
        $this->postJson('/api/asistencias/lote', ['sesion_clase_id' => $sesion, 'registros' => [
            ['alumno_id' => $alumnoId, 'estado' => 'ausente'],
        ]])->assertCreated()->assertJson(['creadas' => 1, 'errores' => []]);
        $this->como('admin')->getJson("/api/alumnos/{$alumnoId}")->assertJsonPath('riesgo.clases', $antes + 1);

        // El orientador de 3° A lo ve en su semáforo, su expediente e historial y en el reporte del grupo
        $fila = collect($this->como('orientador2')->getJson('/api/semaforo-riesgo')->assertOk()->json())
            ->firstWhere('alumno.id', $alumnoId);
        $this->assertSame(['recursador', $a3->id, $antes + 1], [$fila['alumno']['situacion_academica'], $fila['grupo']['id'], $fila['clases']]);
        $this->getJson("/api/alumnos/{$alumnoId}")->assertOk();
        $this->getJson("/api/asistencias/historial?alumno_id={$alumnoId}")->assertOk();
        $pdf = $this->get("/api/reportes?grupo_id={$a3->id}")->assertOk()->getContent();
        $this->assertStringContainsString('Recursa A0023', $pdf);
        // Con su propio grupo también visible sale una sola vez, con su grupo
        $filas = collect($this->como('admin')->getJson('/api/semaforo-riesgo')->assertOk()->json())->where('alumno.id', $alumnoId);
        $this->assertSame([$b1->id], $filas->pluck('grupo.id')->values()->all());

        // Quitarlo: deja de salir en la lista; con el id de otro alumno, 404
        $otro = Inscripcion::where('grupo_id', $b1->id)->where('alumno_id', '!=', $alumnoId)->value('alumno_id');
        $this->deleteJson("/api/alumnos/{$otro}/recursamientos/{$r['id']}")->assertNotFound();
        $this->deleteJson("{$url}/{$r['id']}")->assertNoContent();
        $this->como('docente2')->getJson("/api/grupos/{$a3->id}/alumnos?materia_id={$tlr}")->assertOk()
            ->assertJsonMissing(['id' => $alumnoId]);
        $this->como('orientador2')->getJson("/api/alumnos/{$alumnoId}")->assertForbidden();
    }

    /** Grupo sin alumnos propios (inicio de semestre) pero con un recursador: la lista y el semáforo no truenan. */
    public function test_grupo_solo_con_recursadores(): void
    {
        $a3 = $this->grupo('3', 'A');
        $tlr = Materia::where('clave', 'A0023')->value('id');
        $alumnoId = Inscripcion::where('grupo_id', $this->grupo('1', 'B')->id)->value('alumno_id');
        $this->como('admin')->postJson("/api/alumnos/{$alumnoId}/recursamientos", ['grupo_id' => $a3->id, 'materia_id' => $tlr])->assertCreated();
        Inscripcion::where('grupo_id', $a3->id)->delete(); // 3° A se queda sin alumnos propios

        $this->como('docente2')->getJson("/api/grupos/{$a3->id}/alumnos?materia_id={$tlr}")->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.situacion_academica', 'recursador');

        $this->como('orientador2')->getJson('/api/semaforo-riesgo')->assertOk()
            ->assertJsonPath('0.alumno.id', $alumnoId);
    }
}
