<?php

namespace App\Regras;

use App\Enums\TipoCategoria;
use App\Models\Categoria;
use App\Models\Lancamento;
use App\Models\Regra;
use App\Support\Texto;
use Carbon\CarbonInterface;

/**
 * Escolhe a categoria de um lançamento pelas regras. Não grava nada: quem chama decide.
 */
final class Categorizador
{
    public const SALARIO = 'Salário';

    public const DECIMO_TERCEIRO = '13º salário';

    /** @var list<Regra>|null */
    private ?array $regras = null;

    /**
     * A categoria da regra cujo texto aparece na descrição. Só vale regra da direção do valor:
     * "UBER → Transporte" é despesa e não categoriza o estorno da corrida, que é entrada.
     *
     * Com a conta e a data, o salário de dezembro pode virar 13º: ver decimoTerceiro().
     */
    public function categoriaPara(string $descricao, int $valor, ?int $contaId = null, ?CarbonInterface $data = null): ?Categoria
    {
        $descricao = Texto::normalizar($descricao);
        $direcao = $valor > 0 ? 'entrada' : 'saida';

        foreach ($this->regras() as $regra) {
            if (in_array($direcao, $regra->categoria->tipo->direcoes(), true) && str_contains($descricao, $regra->texto)) {
                return $contaId !== null && $data !== null
                    ? $this->decimoTerceiro($regra->categoria, $contaId, $data)
                    : $regra->categoria;
            }
        }

        return null;
    }

    /**
     * O banco descreve o 13º igual ao salário ("CREDITO DE SALARIO"), então a regra de texto não
     * separa os dois. Separa a data: o crédito de salário de 01/12 a 20/12 é 13º (a 1ª parcela
     * pode cair no comecinho de dezembro, a 2ª vai até o dia 20). A exceção é o salário de
     * novembro pago com atraso: nos primeiros 5 dias de dezembro, se a conta não recebeu salário
     * nos 10 dias anteriores, o crédito é o salário. Sem a categoria "13º salário", nada muda.
     */
    private function decimoTerceiro(Categoria $categoria, int $contaId, CarbonInterface $data): Categoria
    {
        if ($categoria->nome !== self::SALARIO || $data->month !== 12 || $data->day > 20) {
            return $categoria;
        }

        if ($data->day <= 5 && ! $this->recebeuSalarioAntes($contaId, $data)) {
            return $categoria;
        }

        return Categoria::query()->where('nome', self::DECIMO_TERCEIRO)->where('tipo', TipoCategoria::Receita)->first() ?? $categoria;
    }

    /**
     * Nos 10 dias antes da data, sem contar o próprio dia.
     */
    private function recebeuSalarioAntes(int $contaId, CarbonInterface $data): bool
    {
        return Lancamento::query()
            ->where('conta_id', $contaId)
            ->where('valor', '>', 0)
            ->where('data', '>=', $data->copy()->subDays(10)->toDateString())
            ->where('data', '<', $data->toDateString())
            ->whereHas('categoria', fn ($q) => $q->where('nome', self::SALARIO))
            ->exists();
    }

    /**
     * Carregadas uma vez por uso. A mais longa primeiro: "UBER EATS" é mais específica que "UBER"
     * e precisa vencer sem a pessoa ter que ordenar regra à mão. No empate, a mais antiga.
     *
     * @return list<Regra>
     */
    private function regras(): array
    {
        return $this->regras ??= array_values(Regra::query()->with('categoria')->get()
            ->sortBy([
                fn (Regra $a, Regra $b) => strlen($b->texto) <=> strlen($a->texto),
                fn (Regra $a, Regra $b) => $a->id <=> $b->id,
            ])
            ->all());
    }
}
