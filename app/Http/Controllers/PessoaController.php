<?php

namespace App\Http\Controllers;

use App\Acertos\Acertos;
use App\Http\Requests\SalvarPessoaRequest;
use App\Models\Divida;
use App\Models\Lancamento;
use App\Models\Parte;
use App\Models\Pessoa;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Quem me deve": as pessoas com quem ele divide gastos, o que cada uma deve a ele e o que ele
 * deve a cada uma. As contas são da classe Acertos.
 */
class PessoaController extends Controller
{
    public function index(Acertos $acertos): Response
    {
        $partes = $acertos->partes();
        $dividas = Divida::query()->whereNull('pagamento_id')->get();

        $pessoas = Pessoa::query()->orderBy('nome')->get()->map(fn (Pessoa $pessoa) => [
            'id' => $pessoa->id,
            'nome' => $pessoa->nome,
            'teDeve' => (int) $partes->filter(fn (array $situacao) => $situacao['parte']->pessoa_id === $pessoa->id)->sum('falta'),
            'voceDeve' => (int) $dividas->where('pessoa_id', $pessoa->id)->sum('valor'),
        ]);

        return Inertia::render('pessoas/Index', [
            'pessoas' => $pessoas,
            'totais' => [
                'teDevem' => (int) $pessoas->sum('teDeve'),
                'voceDeve' => (int) $pessoas->sum('voceDeve'),
            ],
            'sugestoes' => array_map(fn (array $sugestao) => [
                'entrada' => $this->resumo($sugestao['entrada']),
                'parteId' => $sugestao['parte']->id,
                'pessoa' => ['id' => $sugestao['parte']->pessoa->id, 'nome' => $sugestao['parte']->pessoa->nome],
                'gasto' => $this->resumo($sugestao['parte']->lancamento),
                'falta' => $sugestao['falta'],
            ], $acertos->sugestoes()),
        ]);
    }

    public function store(SalvarPessoaRequest $request): RedirectResponse
    {
        $pessoa = Pessoa::query()->create($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pessoa cadastrada.']);

        return to_route('pessoas.show', $pessoa);
    }

    public function show(Pessoa $pessoa, Acertos $acertos): Response
    {
        $partes = $acertos->partes($pessoa);
        $dividas = $pessoa->dividas()->with('pagamento')->orderByDesc('data')->orderByDesc('id')->get();

        return Inertia::render('pessoas/Show', [
            'pessoa' => ['id' => $pessoa->id, 'nome' => $pessoa->nome, 'apelidos' => $pessoa->apelidos],
            'totais' => [
                'teDeve' => (int) $partes->sum('falta'),
                'voceDeve' => (int) $dividas->whereNull('pagamento_id')->sum('valor'),
            ],
            'partes' => $partes->map(fn (array $situacao) => [
                'id' => $situacao['parte']->id,
                'gasto' => $this->resumo($situacao['parte']->lancamento),
                'valor' => $situacao['parte']->valor,
                'pago' => $situacao['pago'],
                'falta' => $situacao['falta'],
            ]),
            'pagamentos' => $pessoa->pagamentos()->with('reembolsoDe')->orderByDesc('data')->orderByDesc('id')->get()
                ->map(fn (Lancamento $pagamento) => [
                    ...$this->resumo($pagamento),
                    'gasto' => $pagamento->reembolsoDe?->descricao,
                ]),
            'dividas' => $dividas->map(fn (Divida $divida) => [
                'id' => $divida->id,
                'descricao' => $divida->descricao,
                'data' => $divida->data->toDateString(),
                'valor' => $divida->valor,
                'pagamento' => $divida->pagamento === null ? null : $this->resumo($divida->pagamento),
            ]),
            'saidas' => $this->saidasPara($pessoa),
        ]);
    }

    public function update(SalvarPessoaRequest $request, Pessoa $pessoa): RedirectResponse
    {
        $pessoa->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pessoa atualizada.']);

        return to_route('pessoas.show', $pessoa);
    }

    public function destroy(Pessoa $pessoa): RedirectResponse
    {
        // As partes e as dívidas vão junto; os reembolsos ficam, ligados ao gasto, sem a pessoa.
        $pessoa->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pessoa excluída.']);

        return to_route('pessoas.index');
    }

    /**
     * Liga uma entrada solta à parte da pessoa: vira reembolso do gasto, pago por ela.
     */
    public function receber(Request $request, Pessoa $pessoa): RedirectResponse
    {
        $request->validate([
            'lancamento_id' => ['required', 'integer', Rule::exists('lancamentos', 'id')],
            'parte_id' => ['required', 'integer', Rule::exists('partes', 'id')->where(fn (Builder $query) => $query->where('pessoa_id', $pessoa->id))],
        ], ['parte_id.exists' => 'Essa parte não é dessa pessoa.']);

        $entrada = Lancamento::query()->findOrFail($request->integer('lancamento_id'));
        $gasto = Parte::query()->findOrFail($request->integer('parte_id'))->lancamento;

        if ($entrada->valor <= 0 || $entrada->reembolso_de_id !== null) {
            throw ValidationException::withMessages(['lancamento_id' => 'Só uma entrada que ainda não é reembolso de nada pode pagar a parte.']);
        }

        $falta = abs($gasto->valor) - (int) $gasto->reembolsos()->sum('valor');

        if ($entrada->valor > $falta) {
            throw ValidationException::withMessages(['lancamento_id' => 'Esse PIX passa do que falta voltar desse gasto.']);
        }

        $entrada->update(['reembolso_de_id' => $gasto->id, 'pessoa_id' => $pessoa->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Pagamento de {$pessoa->nome} ligado a {$gasto->descricao}."]);

        return back();
    }

    /**
     * As saídas com o nome da pessoa que ainda não pagam outra dívida: os PIX com que ele pode ter
     * pagado o que devia a ela.
     *
     * @return list<array{id: int, data: string, descricao: string, valor: int}>
     */
    private function saidasPara(Pessoa $pessoa): array
    {
        $usadas = Divida::query()->whereNotNull('pagamento_id')->pluck('pagamento_id');

        return array_values(Lancamento::query()
            ->where('valor', '<', 0)
            ->whereNotIn('id', $usadas)
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Lancamento $saida) => $pessoa->apareceEm($saida->descricao))
            ->take(50)
            ->map(fn (Lancamento $saida) => $this->resumo($saida))
            ->all());
    }

    /**
     * @return array{id: int, data: string, descricao: string, valor: int}
     */
    private function resumo(Lancamento $lancamento): array
    {
        return [
            'id' => $lancamento->id,
            'data' => $lancamento->data->toDateString(),
            'descricao' => $lancamento->descricao,
            'valor' => $lancamento->valor,
        ];
    }
}
