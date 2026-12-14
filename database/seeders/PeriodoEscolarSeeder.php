<?php

namespace Database\Seeders;

use App\Models\PeriodoEscolar;
use Illuminate\Database\Seeder;

class PeriodoEscolarSeeder extends Seeder
{
    /**
     * Solo en una base vacía: el periodo activo lo administra la escuela desde
     * Catálogos, así que volver a sembrar no lo toca (ni abre uno de más).
     * Fechas del calendario oficial COBACH 2026/2027, semestre 2026-A.
     */
    public function run(): void
    {
        if (PeriodoEscolar::exists()) {
            return;
        }
        PeriodoEscolar::create([
            'nombre' => '2026-A',
            'fecha_inicio' => '2026-08-31',
            'fecha_fin' => '2026-12-18',
            'estado' => 'activo',
        ]);
    }
}
