<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Empleado extends Model
{
    use HasFactory;

    public const TIPOS_DOCUMENTO = [
        'DNI' => 'DNI',
        'CE' => 'Carné de extranjería',
        'CPP' => 'Carné de Permiso Temporal de Permanencia',
        'PASAPORTE' => 'Pasaporte',
    ];

    protected $fillable = [
        'nombre_completo',
        'tipo_documento',
        // La columna histórica conserva el número de cualquier tipo de documento.
        'dni',
        'estado',
        'registrado_por',
        'actualizado_por',
    ];

    protected function casts(): array
    {
        return [
            'estado' => 'boolean',
        ];
    }

    public function documentoVisible(): string
    {
        return self::mostrarDocumento($this->tipo_documento, $this->dni);
    }

    public static function mostrarDocumento(?string $tipo, ?string $numero): string
    {
        if ($numero === null || $numero === '') {
            return '';
        }

        $etiqueta = $tipo === 'PASAPORTE' ? 'Pasaporte' : ($tipo ?? 'DNI');

        return $etiqueta.' '.$numero;
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function actualizadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actualizado_por');
    }

    public function usuario(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('estado', true);
    }
}
