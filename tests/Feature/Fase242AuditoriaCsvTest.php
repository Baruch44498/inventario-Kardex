<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Fase242AuditoriaCsvTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_conserva_filtros_exporta_todas_las_paginas_y_neutraliza_formulas(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28T17:01:06Z'));
        $admin = $this->usuario('ADMINISTRADOR', 'admin-audit-csv');
        $this->actingAs($admin);

        for ($numero = 1; $numero <= 31; $numero++) {
            DB::table('auditoria_eventos')->insert([
                'usuario_id' => $admin->id, 'entidad' => 'Producto',
                'entidad_id' => $numero, 'etiqueta' => $numero === 31 ? '=SUM(1+1)' : 'PRODUCTO-'.$numero,
                'accion' => 'ACTUALIZADO', 'campos' => json_encode(['descripcion']),
                'estado_anterior' => null, 'estado_nuevo' => null, 'created_at' => now(),
            ]);
        }
        DB::table('auditoria_eventos')->insert([
            'usuario_id' => $admin->id, 'entidad' => 'Producto',
            'entidad_id' => 40, 'etiqueta' => 'FUERA-DEL-RANGO',
            'accion' => 'ACTUALIZADO', 'campos' => null,
            'created_at' => now()->subDay(),
        ]);

        $filtros = [
            'entidad' => 'Producto', 'accion' => 'ACTUALIZADO',
            'desde' => today()->toDateString(), 'hasta' => today()->toDateString(),
        ];
        $this->get(route('auditoria.index', $filtros))
            ->assertOk()->assertSee('Descargar CSV')->assertDontSee('PRODUCTO-1 <small>');

        $respuesta = $this->get(route('auditoria.csv', $filtros))->assertOk();
        $directivasCache = array_map('trim', explode(',', $respuesta->headers->get('Cache-Control', '')));
        $this->assertContains('private', $directivasCache);
        $this->assertContains('no-store', $directivasCache);
        $csv = $respuesta->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('PRODUCTO-1', $csv);
        $this->assertStringContainsString("'=SUM(1+1)", $csv);
        $this->assertStringNotContainsString('FUERA-DEL-RANGO', $csv);
        $this->assertCount(32, array_filter(explode("\n", trim($csv))));
    }

    public function test_auditoria_muestra_y_filtra_por_dia_de_peru_en_pantalla_y_csv(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29T02:00:00Z'));
        $admin = $this->usuario('ADMINISTRADOR', 'admin-audit-peru');
        $this->actingAs($admin);

        foreach ([
            'ANTERIOR' => '2026-11-28 04:59:59',
            'INICIO' => '2026-11-28 05:00:00',
            'ULTIMO' => '2026-11-29 04:59:59',
            'SIGUIENTE' => '2026-11-29 05:00:00',
        ] as $etiqueta => $fecha) {
            DB::table('auditoria_eventos')->insert([
                'usuario_id' => $admin->id,
                'entidad' => 'Producto',
                'entidad_id' => 1,
                'etiqueta' => $etiqueta,
                'accion' => 'ACTUALIZADO',
                'created_at' => $fecha,
            ]);
        }

        $filtros = ['entidad' => 'Producto', 'desde' => '2026-11-28', 'hasta' => '2026-11-28'];
        $this->get(route('auditoria.index', $filtros))
            ->assertOk()
            ->assertSee('28/11/2026 00:00:00')
            ->assertSee('28/11/2026 23:59:59')
            ->assertSee('datetime="2026-11-28T23:59:59-05:00"', false)
            ->assertDontSee('ANTERIOR')
            ->assertDontSee('SIGUIENTE');

        $respuesta = $this->get(route('auditoria.csv', $filtros))->assertOk();
        $this->assertStringContainsString('AUDITORIA_OPERACIONES_20261128_210000.csv', $respuesta->headers->get('Content-Disposition'));
        $csv = $respuesta->streamedContent();
        $this->assertStringContainsString('Fecha y hora (Perú)', $csv);
        $this->assertStringContainsString('2026-11-28 00:00:00', $csv);
        $this->assertStringContainsString('2026-11-28 23:59:59', $csv);
        $this->assertStringNotContainsString('ANTERIOR', $csv);
        $this->assertStringNotContainsString('SIGUIENTE', $csv);
    }

    public function test_csv_no_expone_valores_de_contrasena_y_exige_permiso(): void
    {
        $this->get(route('auditoria.csv'))->assertRedirect(route('login'));
        $almacen = $this->usuario('ALMACEN', 'almacen-audit-csv');
        $this->actingAs($almacen)->get(route('auditoria.csv'))->assertForbidden();

        $admin = $this->usuario('ADMINISTRADOR', 'admin-seguro-csv');
        $this->actingAs($admin);
        $almacen->update(['password' => 'CLAVE_PRIVADA_CSV_242']);

        $csv = $this->get(route('auditoria.csv', [
            'entidad' => 'User', 'accion' => 'ACTUALIZADO',
        ]))->assertOk()->streamedContent();
        $this->assertStringContainsString('password', $csv);
        $this->assertStringNotContainsString('CLAVE_PRIVADA_CSV_242', $csv);

        $this->get(route('auditoria.csv', [
            'desde' => today()->toDateString(), 'hasta' => today()->subDay()->toDateString(),
        ]))->assertSessionHasErrors('hasta');
    }

    private function usuario(string $rolCodigo, string $nombre): User
    {
        $rol = Role::query()->firstOrCreate(['codigo' => $rolCodigo], [
            'nombre' => $rolCodigo, 'estado' => true,
        ]);

        return User::query()->create([
            'role_id' => $rol->id, 'username' => $nombre,
            'email' => $nombre.'@example.com', 'password' => 'clave-inicial',
            'estado' => true, 'fecha_creacion' => now(),
        ]);
    }
}
