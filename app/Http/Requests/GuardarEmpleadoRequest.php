<?php

namespace App\Http\Requests;

use App\Models\Empleado;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarEmpleadoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $nombre = preg_replace(
            '/\s+/u',
            ' ',
            trim((string) $this->input('nombre_completo'))
        );

        $empleado = $this->route('empleado');
        $tipo = $empleado instanceof Empleado ? $empleado->tipo_documento : 'DNI';
        $numero = $this->input('dni');

        $this->mergeIfMissing(['tipo_documento' => $tipo]);
        $this->merge([
            'nombre_completo' => $nombre,
            'dni' => is_string($numero) || is_int($numero) ? strtoupper(trim((string) $numero)) : $numero,
            'estado' => $this->boolean('estado'),
        ]);
    }

    public function rules(): array
    {
        $empleado = $this->route('empleado');
        $empleadoId = is_object($empleado) ? $empleado->id : $empleado;
        $tipo = $this->input('tipo_documento');
        $tipoValido = is_string($tipo) && array_key_exists($tipo, Empleado::TIPOS_DOCUMENTO);
        $documentoUnico = Rule::unique('empleados', 'dni')
            ->where('tipo_documento', $tipoValido ? $tipo : 'DNI')
            ->ignore($empleadoId);

        return [
            'nombre_completo' => [
                'required',
                'string',
                'min:3',
                'max:150',
            ],
            'tipo_documento' => ['required', 'string', Rule::in(array_keys(Empleado::TIPOS_DOCUMENTO))],
            'dni' => [
                'bail',
                'required',
                'string',
                'max:30',
                $tipo === 'DNI' ? 'digits:8' : 'regex:/\A[A-Z0-9]+(?:-[A-Z0-9]+)*\z/',
                $documentoUnico,
            ],
            'estado' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre_completo.required' => 'Ingresa el nombre completo del empleado.',
            'nombre_completo.min' => 'El nombre completo debe tener al menos 3 caracteres.',
            'tipo_documento.required' => 'Selecciona el tipo de documento.',
            'tipo_documento.in' => 'Selecciona un tipo de documento válido.',
            'dni.required' => 'Ingresa el número de documento del empleado.',
            'dni.digits' => 'El DNI debe contener exactamente 8 números.',
            'dni.regex' => 'El número de documento debe contener letras, números o guiones entre ellos.',
            'dni.max' => 'El número de documento no puede superar los 30 caracteres.',
            'dni.unique' => 'Ese tipo y número de documento ya están registrados en otro empleado.',
        ];
    }
}
