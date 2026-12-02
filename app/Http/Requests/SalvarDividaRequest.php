<?php

namespace App\Http\Requests;

use App\Support\Dinheiro;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class SalvarDividaRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'descricao' => ['required', 'string', 'max:255'],
            'valor' => ['required', 'string', function (string $atributo, mixed $valor, Closure $falhar) {
                if ((Dinheiro::paraCentavos((string) $valor) ?? 0) < 1) {
                    $falhar('Informe o valor no formato 1.234,56, maior que zero.');
                }
            }],
            'data' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'descricao.required' => 'Diga do que é a dívida.',
            'data.date_format' => 'Informe uma data válida.',
        ];
    }

    /**
     * @return array{descricao: string, valor: int, data: string}
     */
    public function dadosDaDivida(): array
    {
        return [
            'descricao' => $this->string('descricao')->trim()->toString(),
            'valor' => (int) Dinheiro::paraCentavos($this->string('valor')->toString()),
            'data' => $this->string('data')->toString(),
        ];
    }
}
