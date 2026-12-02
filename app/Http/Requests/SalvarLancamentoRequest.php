<?php

namespace App\Http\Requests;

use App\Enums\TipoCategoria;
use App\Models\Lancamento;
use App\Support\Dinheiro;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SalvarLancamentoRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'direcao' => ['required', Rule::in(['entrada', 'saida']), function (string $atributo, mixed $valor, Closure $falhar) {
                if ($valor === 'entrada' && $this->lancamentoEditado()?->reembolsos()->exists()) {
                    $falhar('Este gasto tem reembolso ligado a ele: continua saída. Desfaça o vínculo no reembolso antes.');
                }
            }],
            'valor' => ['required', 'string', function (string $atributo, mixed $valor, Closure $falhar) {
                $centavos = Dinheiro::paraCentavos((string) $valor);

                if ($centavos === null) {
                    $falhar('Informe o valor no formato 1.234,56.');
                } elseif ($centavos < 1) {
                    $falhar('O valor deve ser maior que zero.');
                }
            }],
            'data' => ['required', 'date_format:Y-m-d'],
            'descricao' => ['required', 'string', 'max:255'],
            // Conta arquivada não recebe lançamento novo, mas o que já é dela continua editável.
            'conta_id' => ['required', 'integer', Rule::exists('contas', 'id')->where(fn (Builder $query) => $query
                ->where('arquivada', false)
                ->when($this->lancamentoEditado(), fn (Builder $query, Lancamento $editado) => $query
                    ->orWhere('id', $editado->conta_id)))],
            // Saída só com categoria de despesa; entrada, de receita; transferência, as duas.
            'categoria_id' => ['nullable', 'integer', Rule::exists('categorias', 'id')
                ->whereIn('tipo', array_map(
                    fn (TipoCategoria $tipo) => $tipo->value,
                    TipoCategoria::daDirecao((string) $this->input('direcao')),
                ))],
            // Só entrada devolve gasto; na saída o campo é ignorado.
            'reembolso_de_id' => ['exclude_unless:direcao,entrada', 'nullable', 'integer',
                Rule::exists('lancamentos', 'id')->where(fn (Builder $query) => $query->where('valor', '<', 0)),
                function (string $atributo, mixed $valor, Closure $falhar) {
                    $gasto = Lancamento::query()->find((int) $valor);
                    $editado = $this->lancamentoEditado();

                    if ($gasto === null || $editado?->is($gasto)) {
                        return;
                    }

                    $jaVoltou = (int) $gasto->reembolsos()->when($editado, fn ($query, Lancamento $e) => $query->whereKeyNot($e->id))->sum('valor');
                    $falta = abs($gasto->valor) - $jaVoltou;

                    if ((int) Dinheiro::paraCentavos($this->string('valor')->toString()) > $falta) {
                        $falhar('O reembolso passa do que falta voltar desse gasto: R$ '.Dinheiro::paraTexto(max(0, $falta)).'.');
                    }
                }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'conta_id.exists' => 'Escolha uma conta ativa.',
            'categoria_id.exists' => 'Use categoria de despesa para saídas e de receita para entradas (transferência serve para as duas).',
            'data.date_format' => 'Informe uma data válida.',
            'reembolso_de_id.exists' => 'Escolha um gasto (uma saída) para este reembolso.',
        ];
    }

    /**
     * O lançamento da rota, na edição; null na criação.
     */
    private function lancamentoEditado(): ?Lancamento
    {
        $lancamento = $this->route('lancamento');

        return $lancamento instanceof Lancamento ? $lancamento : null;
    }

    /**
     * Os campos do lançamento, com o valor em centavos e o sinal da direção.
     *
     * @return array{conta_id: int, categoria_id: int|null, data: string, descricao: string, valor: int, reembolso_de_id: int|null}
     */
    public function dadosDoLancamento(): array
    {
        $centavos = (int) Dinheiro::paraCentavos($this->string('valor')->toString());

        return [
            'conta_id' => $this->integer('conta_id'),
            'categoria_id' => $this->filled('categoria_id') ? $this->integer('categoria_id') : null,
            'data' => $this->string('data')->toString(),
            'descricao' => $this->string('descricao')->trim()->toString(),
            'valor' => $this->input('direcao') === 'entrada' ? $centavos : -$centavos,
            'reembolso_de_id' => $this->input('direcao') === 'entrada' && $this->filled('reembolso_de_id') ? $this->integer('reembolso_de_id') : null,
        ];
    }
}
