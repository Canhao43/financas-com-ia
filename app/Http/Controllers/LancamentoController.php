<?php

namespace App\Http\Controllers;

use App\Enums\TipoCategoria;
use App\Http\Requests\SalvarLancamentoRequest;
use App\Models\Categoria;
use App\Models\Conta;
use App\Models\Lancamento;
use App\Models\Parte;
use App\Models\Pessoa;
use App\Support\Dinheiro;
use App\Support\Mes;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class LancamentoController extends Controller
{
    public function index(Request $request): Response
    {
        $mes = Mes::doTexto($request->string('mes')->toString());
        $contaId = $request->integer('conta') ?: null;
        // Vem do relatório: o id da categoria, ou "sem" para os lançamentos sem categoria.
        $filtro = $request->string('categoria')->toString();
        $categoria = ctype_digit($filtro) ? Categoria::query()->find((int) $filtro) : null;
        $semCategoria = $filtro === 'sem';

        $lancamentos = Lancamento::query()
            ->with(['conta:id,nome', 'categoria:id,nome', 'reembolsoDe:id,descricao,data'])
            ->withSum('reembolsos', 'valor')
            ->withSum('partes', 'valor')
            ->doMes($mes)
            ->when($contaId, fn ($query) => $query->where('conta_id', $contaId))
            ->when($categoria, fn ($query, Categoria $categoria) => $query->where('categoria_id', $categoria->id))
            ->when($semCategoria, fn ($query) => $query->whereNull('categoria_id'))
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->get();

        return Inertia::render('lancamentos/Index', [
            'mes' => $mes->format('Y-m'),
            'mesAnterior' => $mes->subMonthNoOverflow()->format('Y-m'),
            'mesSeguinte' => $mes->addMonthNoOverflow()->format('Y-m'),
            'contaId' => $contaId,
            'categoria' => match (true) {
                $categoria !== null => ['filtro' => (string) $categoria->id, 'nome' => $categoria->nome],
                $semCategoria => ['filtro' => 'sem', 'nome' => 'Sem categoria'],
                default => null,
            },
            'contas' => Conta::query()->orderBy('nome')->get(['id', 'nome']),
            'lancamentos' => $lancamentos->map(fn (Lancamento $lancamento) => [
                'id' => $lancamento->id,
                'data' => $lancamento->data->toDateString(),
                'descricao' => $lancamento->descricao,
                'valor' => $lancamento->valor,
                'conta' => $lancamento->conta->nome,
                'categoria' => $lancamento->categoria?->nome,
                'reembolsoDe' => $lancamento->reembolsoDe === null ? null : [
                    'descricao' => $lancamento->reembolsoDe->descricao,
                    'data' => $lancamento->reembolsoDe->data->toDateString(),
                ],
                // Quanto deste gasto já voltou em reembolsos.
                'reembolsado' => (int) ($lancamento->getAttribute('reembolsos_sum_valor') ?? 0),
                // O que as pessoas ainda devem deste gasto: as partes menos o que já voltou.
                'aReceber' => max(0, (int) ($lancamento->getAttribute('partes_sum_valor') ?? 0) - (int) ($lancamento->getAttribute('reembolsos_sum_valor') ?? 0)),
            ]),
            // Totais calculados aqui e testados — nunca no front, nunca por IA.
            'totais' => [
                'entradas' => (int) $lancamentos->where('valor', '>', 0)->sum('valor'),
                'saidas' => (int) $lancamentos->where('valor', '<', 0)->sum('valor'),
                'saldo' => (int) $lancamentos->sum('valor'),
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('lancamentos/Form', [
            ...$this->opcoes(),
            'lancamento' => null,
            'padrao' => ['data' => CarbonImmutable::today()->toDateString()],
        ]);
    }

    public function store(SalvarLancamentoRequest $request): RedirectResponse
    {
        $lancamento = DB::transaction(function () use ($request) {
            $lancamento = Lancamento::query()->create($request->dadosDoLancamento());
            $lancamento->partes()->createMany($request->partes());

            return $lancamento;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lançamento salvo.']);

        return to_route('lancamentos.index', ['mes' => $lancamento->data->format('Y-m')]);
    }

    public function edit(Lancamento $lancamento): Response
    {
        return Inertia::render('lancamentos/Form', [
            ...$this->opcoes($lancamento),
            'lancamento' => [
                'id' => $lancamento->id,
                'direcao' => $lancamento->ehEntrada() ? 'entrada' : 'saida',
                'valor' => Dinheiro::paraTexto(abs($lancamento->valor)),
                'data' => $lancamento->data->toDateString(),
                'descricao' => $lancamento->descricao,
                'conta_id' => $lancamento->conta_id,
                'categoria_id' => $lancamento->categoria_id,
                'reembolso_de_id' => $lancamento->reembolso_de_id,
                'pessoa_id' => $lancamento->pessoa_id,
                'partes' => $lancamento->partes()->orderBy('id')->get()->map(fn (Parte $parte) => [
                    'pessoa_id' => $parte->pessoa_id,
                    'valor' => Dinheiro::paraTexto($parte->valor),
                ]),
            ],
            'padrao' => null,
        ]);
    }

    public function update(SalvarLancamentoRequest $request, Lancamento $lancamento): RedirectResponse
    {
        DB::transaction(function () use ($request, $lancamento) {
            $lancamento->update($request->dadosDoLancamento());
            // O formulário manda todas as partes: as que não vieram saíram.
            $lancamento->partes()->delete();
            $lancamento->partes()->createMany($request->partes());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lançamento atualizado.']);

        return to_route('lancamentos.index', ['mes' => $lancamento->data->format('Y-m')]);
    }

    public function destroy(Lancamento $lancamento): RedirectResponse
    {
        $mes = $lancamento->data->format('Y-m');
        $lancamento->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lançamento excluído.']);

        return to_route('lancamentos.index', ['mes' => $mes]);
    }

    /**
     * @return array{gastos: mixed, pessoas: mixed, contas: mixed, categorias: mixed}
     */
    private function opcoes(?Lancamento $lancamento = null): array
    {
        return [
            'gastos' => $this->gastosParaReembolso($lancamento),
            'pessoas' => Pessoa::query()->orderBy('nome')->get(['id', 'nome']),
            // Arquivadas ficam de fora, exceto a do próprio lançamento em edição.
            'contas' => Conta::query()
                ->where(fn ($query) => $query
                    ->where('arquivada', false)
                    ->when($lancamento, fn ($query, Lancamento $editado) => $query->orWhere('id', $editado->conta_id)))
                ->orderBy('nome')
                ->get(['id', 'nome']),
            'categorias' => Categoria::query()->orderBy('nome')->get(['id', 'nome', 'tipo'])
                ->map(fn (Categoria $categoria) => [
                    'id' => $categoria->id,
                    'nome' => $categoria->nome,
                    'direcoes' => $categoria->tipo->direcoes(),
                ]),
        ];
    }

    /**
     * Os gastos que este lançamento pode estar devolvendo: saídas dos 60 dias até a data dele (o
     * amigo paga depois), sem transferência, do mais próximo para o mais antigo. Na edição de um
     * reembolso, só os gastos que cabem nele; o gasto já ligado sempre aparece.
     *
     * @return list<array{id: int, data: string, descricao: string, valor: int, categoria: string|null}>
     */
    private function gastosParaReembolso(?Lancamento $lancamento): array
    {
        $ate = $lancamento === null ? CarbonImmutable::today() : $lancamento->data;

        $gastos = Lancamento::query()
            ->with('categoria:id,nome')
            ->where('valor', '<', 0)
            ->noPeriodo($ate->subDays(60), $ate)
            ->whereDoesntHave('categoria', fn ($query) => $query->where('tipo', TipoCategoria::Transferencia))
            ->when($lancamento?->ehEntrada(), fn ($query) => $query->where('valor', '<=', -($lancamento->valor ?? 0)))
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $ligado = $lancamento?->reembolsoDe;
        if ($ligado !== null && ! $gastos->contains($ligado)) {
            $gastos->prepend($ligado->load('categoria:id,nome'));
        }

        return array_values($gastos->map(fn (Lancamento $gasto) => [
            'id' => $gasto->id,
            'data' => $gasto->data->toDateString(),
            'descricao' => $gasto->descricao,
            'valor' => $gasto->valor,
            'categoria' => $gasto->categoria?->nome,
        ])->all());
    }
}
