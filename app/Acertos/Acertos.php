<?php

namespace App\Acertos;

use App\Enums\TipoCategoria;
use App\Models\Lancamento;
use App\Models\Parte;
use App\Models\Pessoa;
use Illuminate\Support\Collection;

/**
 * Quem deve quanto, num lugar só (como o relatório, ADR 0014). A parte de uma pessoa num gasto é
 * paga pelos reembolsos que ela mandou para esse gasto: entrada com reembolso_de_id no gasto e
 * pessoa_id nela. O que passa da parte não vira crédito para outro gasto.
 */
final class Acertos
{
    /**
     * As partes, da mais recente para a mais antiga, com quanto já voltou e quanto falta.
     *
     * @return Collection<int, array{parte: Parte, pago: int, falta: int}>
     */
    public function partes(?Pessoa $pessoa = null): Collection
    {
        $partes = Parte::query()
            ->with(['lancamento', 'pessoa'])
            ->when($pessoa, fn ($query, Pessoa $pessoa) => $query->where('pessoa_id', $pessoa->id))
            ->get();

        $pagos = Lancamento::query()
            ->whereNotNull('reembolso_de_id')
            ->whereNotNull('pessoa_id')
            ->when($pessoa, fn ($query, Pessoa $pessoa) => $query->where('pessoa_id', $pessoa->id))
            ->groupBy('reembolso_de_id', 'pessoa_id')
            ->selectRaw('reembolso_de_id, pessoa_id, sum(valor) as total')
            ->get()
            ->mapWithKeys(fn (Lancamento $pago) => [$pago->reembolso_de_id.'|'.$pago->pessoa_id => (int) $pago->getAttribute('total')]);

        return $partes
            ->map(function (Parte $parte) use ($pagos) {
                $pago = $pagos[$parte->lancamento_id.'|'.$parte->pessoa_id] ?? 0;

                return ['parte' => $parte, 'pago' => $pago, 'falta' => max(0, $parte->valor - $pago)];
            })
            ->sortByDesc(fn (array $situacao) => [$situacao['parte']->lancamento->data->toDateString(), $situacao['parte']->id])
            ->values();
    }

    /**
     * Entradas soltas (não ligadas a gasto nenhum) com o nome de quem tem parte em aberto: o PIX
     * que provavelmente paga essa parte. Para cada uma, a parte em que ela cabe e que mais se
     * aproxima do valor; no empate, a do gasto mais recente.
     *
     * @return list<array{entrada: Lancamento, parte: Parte, falta: int}>
     */
    public function sugestoes(): array
    {
        $abertas = $this->partes()->filter(fn (array $situacao) => $situacao['falta'] > 0);

        if ($abertas->isEmpty()) {
            return [];
        }

        $pessoas = Pessoa::query()->whereIn('id', $abertas->map(fn (array $situacao) => $situacao['parte']->pessoa_id)->unique())->get();
        $gastos = $abertas->map(fn (array $situacao) => $situacao['parte']->lancamento_id)->unique();
        $jaVoltou = Lancamento::query()
            ->whereIn('reembolso_de_id', $gastos)
            ->groupBy('reembolso_de_id')
            ->selectRaw('reembolso_de_id, sum(valor) as total')
            ->pluck('total', 'reembolso_de_id');

        $entradas = Lancamento::query()
            ->where('valor', '>', 0)
            ->whereNull('reembolso_de_id')
            ->whereDoesntHave('categoria', fn ($query) => $query->where('tipo', TipoCategoria::Transferencia))
            ->where('data', '>=', $abertas->min(fn (array $situacao) => $situacao['parte']->lancamento->data->toDateString()))
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        $sugestoes = [];

        foreach ($entradas as $entrada) {
            $pessoa = $pessoas->first(fn (Pessoa $pessoa) => $pessoa->apareceEm($entrada->descricao));

            if ($pessoa === null) {
                continue;
            }

            $candidatas = $abertas
                ->filter(function (array $situacao) use ($pessoa, $entrada, $jaVoltou) {
                    $gasto = $situacao['parte']->lancamento;

                    return $situacao['parte']->pessoa_id === $pessoa->id
                        && $gasto->data <= $entrada->data
                        && abs($gasto->valor) - (int) ($jaVoltou[$gasto->id] ?? 0) >= $entrada->valor;
                })
                ->all();

            usort($candidatas, fn (array $a, array $b) => [abs($a['falta'] - $entrada->valor), $b['parte']->lancamento->data]
                <=> [abs($b['falta'] - $entrada->valor), $a['parte']->lancamento->data]);

            if ($candidatas !== []) {
                $sugestoes[] = ['entrada' => $entrada, 'parte' => $candidatas[0]['parte'], 'falta' => $candidatas[0]['falta']];
            }
        }

        return $sugestoes;
    }
}
