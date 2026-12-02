<?php

namespace App\Http\Controllers;

use App\Http\Requests\SalvarDividaRequest;
use App\Models\Divida;
use App\Models\Pessoa;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * O que ele deve a alguém. Fica na página da pessoa.
 */
class DividaController extends Controller
{
    public function store(SalvarDividaRequest $request, Pessoa $pessoa): RedirectResponse
    {
        $pessoa->dividas()->create($request->dadosDaDivida());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Dívida anotada.']);

        return to_route('pessoas.show', $pessoa);
    }

    /**
     * Marca como paga (ligando à saída com que ele pagou) ou volta a deixar em aberto.
     */
    public function update(Request $request, Divida $divida): RedirectResponse
    {
        $dados = $request->validate([
            'pagamento_id' => ['nullable', 'integer',
                Rule::exists('lancamentos', 'id')->where(fn (Builder $query) => $query->where('valor', '<', 0)),
                Rule::unique('dividas', 'pagamento_id')->ignore($divida)],
        ], [
            'pagamento_id.exists' => 'Escolha uma saída.',
            'pagamento_id.unique' => 'Essa saída já paga outra dívida.',
        ]);

        $divida->update(['pagamento_id' => $dados['pagamento_id'] ?? null]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $divida->pagamento_id === null ? 'Dívida em aberto de novo.' : 'Dívida paga.']);

        return to_route('pessoas.show', $divida->pessoa_id);
    }

    public function destroy(Divida $divida): RedirectResponse
    {
        $divida->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Dívida excluída.']);

        return to_route('pessoas.show', $divida->pessoa_id);
    }
}
