<?php

namespace App\Relatorios;

use App\Enums\TipoCategoria;
use App\Models\Categoria;
use App\Models\Lancamento;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Despesas ou receitas de um período qualquer, de uma categoria ou de todas. Mesma regra do
 * relatório do mês: transferência entre contas não é despesa nem receita.
 */
final class TotalDoPeriodo
{
    /**
     * @param  'despesas'|'receitas'  $tipo
     * @param  Categoria|'sem'|null  $categoria  null: todas; "sem": só os lançamentos sem categoria.
     * @return array{total: int, quantidade: int}
     */
    public function calcular(CarbonImmutable $de, CarbonImmutable $ate, string $tipo, Categoria|string|null $categoria = null): array
    {
        // Reembolso de gasto abate a despesa, com a data e a categoria do gasto (como no relatório).
        $consulta = Lancamento::query()
            ->comReembolsoNoGasto($de, $ate)
            ->whereRaw($tipo === 'despesas' ? Lancamento::SAIDA : Lancamento::ENTRADA)
            ->when($categoria === 'sem', fn (Builder $q) => $q->whereNull('categorias.id'))
            ->when($categoria instanceof Categoria, fn (Builder $q) => $q->where('categorias.id', $categoria instanceof Categoria ? $categoria->id : null))
            ->when($categoria === null, fn (Builder $q) => $q->where(fn (Builder $c) => $c
                ->whereNull('categorias.tipo')
                ->orWhere('categorias.tipo', '!=', TipoCategoria::Transferencia->value)));

        return [
            'total' => (int) (clone $consulta)->sum('lancamentos.valor'),
            'quantidade' => (clone $consulta)->count('lancamentos.id'),
        ];
    }
}
