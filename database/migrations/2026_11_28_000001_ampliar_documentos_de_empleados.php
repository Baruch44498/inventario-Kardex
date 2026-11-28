<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empleados', function (Blueprint $table): void {
            $table->string('tipo_documento', 12)->default('DNI');
            $table->string('dni', 30)->change();
            $table->unique(['tipo_documento', 'dni'], 'empleados_tipo_documento_dni_unique');
            $table->dropUnique(['dni']);
        });

        Schema::table('notas_salida', function (Blueprint $table): void {
            $table->string('recibido_por_tipo_documento', 12)->nullable();
            $table->string('entregado_por_tipo_documento', 12)->nullable();
            $table->string('recibido_por_dni', 30)->nullable()->change();
            $table->string('entregado_por_dni', 30)->nullable()->change();
        });

        Schema::table('notas_ingreso', function (Blueprint $table): void {
            $table->string('devuelto_por_tipo_documento', 12)->nullable();
            $table->string('devuelto_por_dni', 30)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('empleados')->where('tipo_documento', '!=', 'DNI')->exists()
            || DB::table('notas_salida')->where('recibido_por_tipo_documento', '!=', 'DNI')->exists()
            || DB::table('notas_salida')->where('entregado_por_tipo_documento', '!=', 'DNI')->exists()
            || DB::table('notas_ingreso')->where('devuelto_por_tipo_documento', '!=', 'DNI')->exists()) {
            throw new RuntimeException('No se puede volver al formato DNI mientras haya documentos de otro tipo registrados.');
        }

        Schema::table('notas_ingreso', function (Blueprint $table): void {
            $table->char('devuelto_por_dni', 8)->nullable()->change();
            $table->dropColumn('devuelto_por_tipo_documento');
        });

        Schema::table('notas_salida', function (Blueprint $table): void {
            $table->char('recibido_por_dni', 8)->nullable()->change();
            $table->char('entregado_por_dni', 8)->nullable()->change();
            $table->dropColumn(['recibido_por_tipo_documento', 'entregado_por_tipo_documento']);
        });

        Schema::table('empleados', function (Blueprint $table): void {
            $table->char('dni', 8)->change();
            $table->unique('dni');
            $table->dropUnique('empleados_tipo_documento_dni_unique');
        });

        Schema::table('empleados', function (Blueprint $table): void {
            $table->dropColumn('tipo_documento');
        });
    }
};
