<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Materia que un alumno recursa en otro grupo (contraturno). El alumno sigue
 * inscrito en su grupo; esto solo lo agrega a la lista de esa materia en ese grupo.
 * El periodo es el del grupo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recursamientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alumno_id')->constrained('alumnos')->onDelete('cascade');
            $table->foreignId('grupo_id')->constrained('grupos')->onDelete('restrict');
            $table->foreignId('materia_id')->constrained('materias')->onDelete('restrict');
            $table->unique(['alumno_id', 'grupo_id', 'materia_id'], 'uq_recursamientos_alumno_grupo_materia');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recursamientos');
    }
};
