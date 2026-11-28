<?php

namespace App\Services\Inventario;

use App\Models\Empleado;
use App\Models\Inventario;
use App\Models\MovimientoInventario;
use App\Models\NotaSalida;
use App\Models\OrdenOperacion;
use App\Models\Proforma;
use App\Models\ProformaDetalle;
use App\Models\User;
use App\Services\Documentos\GenerarCodigoDocumentoService;
use App\Services\Ordenes\AreasTrabajoOrdenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegistrarNotaSalidaService
{
    public function __construct(
        private GenerarCodigoDocumentoService $codigos,
        private ReservaMaterialService $reservas,
        private AreasTrabajoOrdenService $areasTrabajo
    ) {}

    public function registrarYConfirmar(array $datos, User $usuario): NotaSalida
    {
        $usuario->loadMissing('empleado');

        return $this->codigos->usarSiguiente(
            'notas_salida',
            'NS',
            $datos['fecha_salida'],
            function (string $codigo) use ($datos, $usuario): NotaSalida {
                return DB::transaction(function () use ($datos, $usuario, $codigo): NotaSalida {
                    $motivo = $datos['motivo_salida'];
                    $orden = null;
                    $proforma = null;
                    $empleadoReceptor = null;
                    $areaTrabajo = null;
                    $ordenArea = null;

                    if ($motivo === 'ORDEN_OPERACION') {
                        $orden = OrdenOperacion::query()
                            ->lockForUpdate()
                            ->findOrFail($datos['orden_operacion_id']);

                        if (in_array($orden->estado, ['ANULADA', 'CERRADA'], true)) {
                            throw ValidationException::withMessages([
                                'orden_operacion_id' =>
                                'No se pueden registrar salidas para una orden anulada o cerrada.',
                            ]);
                        }

                        $areaId = isset($datos['orden_area_id']) ? (int) $datos['orden_area_id'] : null;
                        $ordenArea = $this->areasTrabajo->resolverRegistro($orden, $datos['area_trabajo'] ?? null, $areaId);
                        $areaTrabajo = $ordenArea?->nombre_normalizado
                            ?? ($areaId || $orden->todasLasAreas()->exists()
                                ? null : $this->areasTrabajo->resolver($orden, $datos['area_trabajo'] ?? null));
                        if (! $areaTrabajo) {
                            throw ValidationException::withMessages([
                                'area_trabajo' => 'El área seleccionada no pertenece a la orden.',
                            ]);
                        }
                    }

                    if (in_array($motivo, ['ORDEN_OPERACION', 'USO_INTERNO'], true)) {
                        $receptorId = $datos['recibido_por_empleado_id'] ?? null;

                        if ($receptorId) {
                            $empleadoReceptor = Empleado::query()->activos()->lockForUpdate()->find($receptorId);
                        }

                        if (! $empleadoReceptor && ($receptorId || Empleado::query()->activos()->exists())) {
                            throw ValidationException::withMessages([
                                'recibido_por_empleado_id' => 'Selecciona un empleado activo como receptor.',
                            ]);
                        }
                    }

                    if ($motivo === 'PROFORMA') {
                        $proforma = Proforma::query()
                            ->lockForUpdate()
                            ->findOrFail($datos['proforma_id']);

                        if ($proforma->estado === 'ANULADA') {
                            throw ValidationException::withMessages([
                                'proforma_id' => 'No se puede despachar una Proforma anulada.',
                            ]);
                        }
                    }

                    if (empty($datos['detalles'])) {
                        throw ValidationException::withMessages([
                            'detalles' => 'La nota de salida debe contener al menos un detalle.',
                        ]);
                    }

                    $nota = NotaSalida::create([
                        'orden_operacion_id' => $orden?->id,
                        'orden_area_id' => $ordenArea?->id,
                        'area_trabajo' => $areaTrabajo,
                        'motivo_salida' => $motivo,
                        'proforma_id' => $proforma?->id,
                        'codigo' => $codigo,
                        'fecha_salida' => $datos['fecha_salida'],
                        'entregado_a' => $empleadoReceptor?->nombre_completo
                            ?: ($datos['entregado_a'] ?? null),
                        'recibido_por_empleado_id' => $empleadoReceptor?->id,
                        'recibido_por_nombre' => $empleadoReceptor?->nombre_completo
                            ?: ($datos['entregado_a'] ?? null),
                        'recibido_por_dni' => $empleadoReceptor?->dni,
                        'recibido_por_tipo_documento' => $empleadoReceptor?->tipo_documento,
                        'entregado_por_nombre' => $usuario->empleado?->nombre_completo,
                        'entregado_por_dni' => $usuario->empleado?->dni,
                        'entregado_por_tipo_documento' => $usuario->empleado?->tipo_documento,
                        'observacion' => $datos['observacion'] ?? null,
                        'estado' => 'CONFIRMADA',
                        'registrado_por' => $usuario->id,
                        'confirmado_por' => $usuario->id,
                        'confirmado_en' => now(),
                    ]);

                    $cantidadProforma = [];
                    $consumoNuevaNota = [];
                    $planArea = $orden && $areaTrabajo
                        ? $this->areasTrabajo->materialesPlanificados($orden, $areaTrabajo, $ordenArea?->id)
                        : collect();

                    foreach ($datos['detalles'] as $item) {
                        $cantidad = round((float) $item['cantidad'], 3);
                        if ($cantidad <= 0) {
                            throw ValidationException::withMessages([
                                'cantidad' => 'La cantidad de salida debe ser mayor que cero.',
                            ]);
                        }

                        $inventario = Inventario::query()
                            ->where('producto_id', $item['producto_id'])
                            ->where('repisa_id', $item['repisa_id'])
                            ->lockForUpdate()
                            ->first();

                        if (! $inventario) {
                            throw ValidationException::withMessages([
                                'inventario' =>
                                'No existe inventario para el producto y la repisa indicados.',
                            ]);
                        }

                        $stockAnterior = round((float) $inventario->stock_actual, 3);
                        if ($cantidad > $stockAnterior) {
                            throw ValidationException::withMessages([
                                'cantidad' => "Stock físico insuficiente. Disponible: {$stockAnterior}.",
                            ]);
                        }

                        $tratamiento = $item['tratamiento'];
                        $proformaDetalle = null;

                        if ($motivo === 'PROFORMA') {
                            $proformaDetalle = ProformaDetalle::query()
                                ->whereKey($item['proforma_detalle_id'])
                                ->where('proforma_id', $proforma->id)
                                ->where('producto_id', $item['producto_id'])
                                ->lockForUpdate()
                                ->firstOrFail();

                            $esperado = $proformaDetalle->tratamiento === 'PRESTAMO'
                                ? 'PRESTAMO_EXTERNO'
                                : 'VENTA_DIRECTA';

                            if ($tratamiento !== $esperado) {
                                throw ValidationException::withMessages([
                                    'tratamiento' =>
                                    'El tratamiento de salida no coincide con la Proforma.',
                                ]);
                            }

                            $cantidadProforma[$proformaDetalle->id] = round(
                                ($cantidadProforma[$proformaDetalle->id] ?? 0) + $cantidad,
                                3
                            );
                        } elseif (! in_array($tratamiento, ['CONSUMO', 'USO_TEMPORAL'], true)) {
                            throw ValidationException::withMessages([
                                'tratamiento' =>
                                'Las salidas internas solo admiten Consumo o Uso temporal.',
                            ]);
                        }

                        $aplicacionReserva = ['reserva_id' => null, 'aplicada' => 0.0];
                        $cantidadPlanificada = null;
                        $cantidadExcedente = null;
                        $motivoExcedente = null;
                        if ($orden && $tratamiento === 'CONSUMO') {
                            $productoId = (int) $item['producto_id'];
                            $consumoPrevio = $this->consumoNetoAnterior(
                                $orden->id,
                                $ordenArea?->id,
                                $areaTrabajo,
                                $productoId
                            ) + (float) ($consumoNuevaNota[$productoId] ?? 0);
                            $previsto = (float) ($planArea->get($productoId) ?? 0);
                            $saldoPlan = max(0, round($previsto - $consumoPrevio, 3));
                            $cantidadPlanificada = min($cantidad, $saldoPlan);
                            $cantidadExcedente = max(0, round($cantidad - $cantidadPlanificada, 3));
                            $motivoExcedente = $cantidadExcedente > 0.0001
                                ? ($item['motivo_excedente'] ?? null)
                                : null;

                            if ($cantidadExcedente > 0.0001 && ! in_array(
                                $motivoExcedente,
                                ['NECESIDAD_OPERATIVA', 'REPOSICION_MALOGRADO'],
                                true
                            )) {
                                if ($empleadoReceptor) {
                                    throw ValidationException::withMessages([
                                        'detalles' => 'Indica el motivo de la cantidad que supera lo planificado.',
                                    ]);
                                }
                                $motivoExcedente = 'NECESIDAD_OPERATIVA';
                            }

                            $consumoNuevaNota[$productoId] = round(
                                (float) ($consumoNuevaNota[$productoId] ?? 0) + $cantidad,
                                3
                            );

                            $aplicacionReserva = $this->reservas->aplicarSalida(
                                $orden,
                                (int) $item['producto_id'],
                                $cantidad,
                                $usuario
                            );
                        }

                        $costoPromedio = round((float) $inventario->costo_promedio_soles, 4);
                        $stockPosterior = round($stockAnterior - $cantidad, 3);

                        $detalle = $nota->detalles()->create([
                            'proforma_detalle_id' => $proformaDetalle?->id,
                            'reserva_material_orden_id' => $aplicacionReserva['reserva_id'],
                            'producto_id' => $item['producto_id'],
                            'repisa_id' => $item['repisa_id'],
                            'cantidad' => $cantidad,
                            'cantidad_planificada_aplicada' => $cantidadPlanificada,
                            'cantidad_excedente' => $cantidadExcedente,
                            'motivo_excedente' => $motivoExcedente,
                            'cantidad_aplicada_reserva' => $aplicacionReserva['aplicada'],
                            'tratamiento' => $tratamiento,
                            'costo_unitario_promedio' => $costoPromedio,
                            'subtotal' => round($cantidad * $costoPromedio, 4),
                            'observacion' => $item['observacion'] ?? null,
                        ]);

                        $inventario->update(['stock_actual' => $stockPosterior]);

                        MovimientoInventario::create([
                            'inventario_id' => $inventario->id,
                            'producto_id' => $item['producto_id'],
                            'repisa_id' => $item['repisa_id'],
                            'tipo_movimiento' => 'SALIDA',
                            'motivo' => $this->motivoMovimiento($motivo, $tratamiento),
                            'origen_tipo' => 'NOTA_SALIDA',
                            'origen_id' => $nota->id,
                            'origen_detalle_id' => $detalle->id,
                            'cantidad' => $cantidad,
                            'stock_anterior' => $stockAnterior,
                            'stock_posterior' => $stockPosterior,
                            'costo_unitario' => $costoPromedio,
                            'costo_promedio_anterior' => $costoPromedio,
                            'costo_promedio_nuevo' => $costoPromedio,
                            'fecha_movimiento' => now(),
                            'observacion' => $item['observacion'] ?? null,
                            'registrado_por' => $usuario->id,
                        ]);

                        app(EvaluarAlertasStockService::class)
                            ->evaluarInventario($inventario->refresh(), $usuario);
                    }

                    if ($proforma) {
                        foreach ($cantidadProforma as $detalleId => $cantidadNueva) {
                            $detalle = ProformaDetalle::query()->lockForUpdate()->findOrFail($detalleId);
                            $yaDespachado = (float) $detalle->notasSalidaDetalles()
                                ->whereHas('notaSalida', fn($query) => $query
                                    ->where('estado', 'CONFIRMADA')
                                    ->where('id', '!=', $nota->id))
                                ->sum('cantidad');
                            $pendiente = max(0, round((float) $detalle->cantidad - $yaDespachado, 3));

                            if ($cantidadNueva > $pendiente + 0.0001) {
                                throw ValidationException::withMessages([
                                    'detalles' =>
                                    "La salida supera el pendiente de {$pendiente} de la Proforma.",
                                ]);
                            }
                        }
                    }

                    if ($orden && $orden->estado === 'ABIERTA') {
                        $orden->update(['estado' => 'EN_PROCESO']);
                    }

                    return $nota->load([
                        'ordenOperacion.tipoOrden',
                        'ordenOperacion.cliente',
                        'ordenOperacion.vehiculo',
                        'proforma.cliente',
                        'registrador',
                        'confirmador',
                        'detalles.producto',
                        'detalles.repisa',
                        'detalles.proformaDetalle',
                    ]);
                });
            }
        );
    }

    private function motivoMovimiento(string $motivo, string $tratamiento): string
    {
        if ($motivo === 'PROFORMA') {
            return $tratamiento === 'PRESTAMO_EXTERNO'
                ? 'PRESTAMO_EXTERNO'
                : 'VENTA_DIRECTA';
        }

        if ($tratamiento === 'USO_TEMPORAL') {
            return 'HERRAMIENTA_EN_USO';
        }

        return $motivo === 'ORDEN_OPERACION'
            ? 'CONSUMO_ORDEN'
            : ($motivo === 'USO_INTERNO' ? 'USO_INTERNO' : 'OTRA_SALIDA');
    }

    private function consumoNetoAnterior(
        int $ordenId,
        ?int $ordenAreaId,
        string $area,
        int $productoId
    ): float {
        $consultaSalidas = DB::table('nota_salida_detalles as d')
            ->join('notas_salida as n', 'n.id', '=', 'd.nota_salida_id')
            ->where('n.orden_operacion_id', $ordenId)
            ->where('n.estado', 'CONFIRMADA')
            ->where('d.producto_id', $productoId)
            ->where('d.tratamiento', 'CONSUMO');
        $ordenAreaId
            ? $consultaSalidas->where('n.orden_area_id', $ordenAreaId)
            : $consultaSalidas->where('n.area_trabajo', $area);
        $salidas = (float) $consultaSalidas->sum('d.cantidad');

        $consultaRetornos = DB::table('nota_ingreso_detalles as d')
            ->join('notas_ingreso as i', 'i.id', '=', 'd.nota_ingreso_id')
            ->join('nota_salida_detalles as sd', 'sd.id', '=', 'd.nota_salida_detalle_id')
            ->join('notas_salida as s', 's.id', '=', 'sd.nota_salida_id')
            ->where('s.orden_operacion_id', $ordenId)
            ->where('s.estado', 'CONFIRMADA')
            ->where('sd.tratamiento', 'CONSUMO')
            ->where('i.estado', 'CONFIRMADA')
            ->where('i.motivo_ingreso', 'RETORNO_MATERIAL')
            ->where('d.producto_id', $productoId)
            ->where('d.afecta_stock', true);
        $ordenAreaId
            ? $consultaRetornos->where('s.orden_area_id', $ordenAreaId)
            : $consultaRetornos->where('s.area_trabajo', $area);
        $retornosUtilizables = (float) $consultaRetornos->sum('d.cantidad');

        return max(0, round($salidas - $retornosUtilizables, 3));
    }
}
