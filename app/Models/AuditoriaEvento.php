<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditoriaEvento extends Model
{
    public const ZONA_HORARIA = 'America/Lima';

    public $timestamps = false;

    protected $table = 'auditoria_eventos';

    protected function casts(): array
    {
        return ['campos' => 'array', 'created_at' => 'datetime'];
    }

    public function fechaHoraPeru(): ?CarbonInterface
    {
        return $this->created_at?->copy()->setTimezone(self::ZONA_HORARIA);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
