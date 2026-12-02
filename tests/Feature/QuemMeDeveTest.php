<?php

namespace Tests\Feature;

use App\Models\Conta;
use App\Models\Divida;
use App\Models\Lancamento;
use App\Models\Parte;
use App\Models\Pessoa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class QuemMeDeveTest extends TestCase
{
    use RefreshDatabase;

    private Conta $conta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        $this->travelTo('2026-12-02 12:00:00');
        $this->conta = Conta::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $campos
     * @return array<string, mixed>
     */
    private function gasto(array $campos = []): array
    {
        return [
            'direcao' => 'saida',
            'valor' => '569,99',
            'data' => '2026-07-02',
            'descricao' => 'Presente do Lucas',
            'conta_id' => $this->conta->id,
            ...$campos,
        ];
    }

    private function pix(string $data, int $centavos, string $descricao, ?Lancamento $gasto = null, ?Pessoa $pessoa = null): Lancamento
    {
        return Lancamento::factory()->for($this->conta)->entrada($centavos)->create([
            'data' => $data, 'descricao' => $descricao, 'reembolso_de_id' => $gasto?->id, 'pessoa_id' => $pessoa?->id,
        ]);
    }

    public function test_o_gasto_guarda_quanto_cada_pessoa_deve_e_zero_e_sem_cobranca(): void
    {
        [$daniel, $mae] = Pessoa::factory()->count(2)->create();

        $this->post(route('lancamentos.store'), $this->gasto(['partes' => [
            ['pessoa_id' => $daniel->id, 'valor' => '95,00'],
            ['pessoa_id' => $mae->id, 'valor' => '0'],
        ]]))->assertRedirect();

        $gasto = Lancamento::query()->sole();
        $this->assertSame([[$daniel->id, 9500], [$mae->id, 0]], $gasto->partes()->orderBy('id')->get()->map(fn (Parte $p) => [$p->pessoa_id, $p->valor])->all());

        // Editar troca as partes pelas que vieram no formulário.
        $this->put(route('lancamentos.update', $gasto), $this->gasto(['partes' => [['pessoa_id' => $mae->id, 'valor' => '10,00']]]))->assertRedirect();
        $this->assertSame([[$mae->id, 1000]], $gasto->partes()->get()->map(fn (Parte $p) => [$p->pessoa_id, $p->valor])->all());

        $this->get(route('lancamentos.edit', $gasto))->assertInertia(fn (Assert $page) => $page
            ->where('lancamento.partes', [['pessoa_id' => $mae->id, 'valor' => '10,00']])
            ->has('pessoas', 2));
    }

    public function test_as_partes_nao_passam_do_gasto_nem_repetem_pessoa(): void
    {
        $daniel = Pessoa::factory()->create();

        $this->post(route('lancamentos.store'), $this->gasto(['valor' => '100,00', 'partes' => [
            ['pessoa_id' => $daniel->id, 'valor' => '60,00'],
            ['pessoa_id' => $daniel->id, 'valor' => '50,00'],
        ]]))->assertSessionHasErrors(['partes', 'partes.0.pessoa_id']);

        $this->post(route('lancamentos.store'), $this->gasto(['partes' => [['pessoa_id' => $daniel->id, 'valor' => 'abc']]]))
            ->assertSessionHasErrors('partes.0.valor');

        $this->assertSame(0, Lancamento::query()->count());
    }

    public function test_entrada_nao_tem_parte_e_quem_pagou_so_vale_no_reembolso(): void
    {
        $daniel = Pessoa::factory()->create();
        $gasto = Lancamento::factory()->for($this->conta)->saida(56999)->create(['data' => '2026-07-02']);

        $this->post(route('lancamentos.store'), [
            ...$this->gasto(['direcao' => 'entrada', 'valor' => '95,00', 'data' => '2026-07-04', 'descricao' => 'PIX RECEBIDO Daniel']),
            'reembolso_de_id' => $gasto->id,
            'pessoa_id' => $daniel->id,
            'partes' => [['pessoa_id' => $daniel->id, 'valor' => '1,00']],
        ])->assertRedirect();

        $pix = Lancamento::query()->where('valor', '>', 0)->sole();
        $this->assertSame($daniel->id, $pix->pessoa_id);
        $this->assertSame(0, $pix->partes()->count());

        // Sem gasto, não há de quem baixar a parte.
        $this->put(route('lancamentos.update', $pix), [
            ...$this->gasto(['direcao' => 'entrada', 'valor' => '95,00', 'data' => '2026-07-04', 'descricao' => 'PIX RECEBIDO Daniel']),
            'pessoa_id' => $daniel->id,
        ])->assertRedirect();
        $this->assertNull($pix->refresh()->pessoa_id);
    }

    public function test_quem_me_deve_soma_o_que_falta_de_cada_parte_e_o_que_eu_devo(): void
    {
        $daniel = Pessoa::factory()->create(['nome' => 'Daniel']);
        $victor = Pessoa::factory()->create(['nome' => 'Victor']);
        $presente = Lancamento::factory()->for($this->conta)->saida(56999)->create(['data' => '2026-07-02', 'descricao' => 'Presente']);
        $pizza = Lancamento::factory()->for($this->conta)->saida(24200)->create(['data' => '2026-11-27', 'descricao' => 'Pizza']);
        $presente->partes()->createMany([['pessoa_id' => $daniel->id, 'valor' => 9500], ['pessoa_id' => $victor->id, 'valor' => 9500]]);
        $pizza->partes()->createMany([['pessoa_id' => $daniel->id, 'valor' => 4135], ['pessoa_id' => $victor->id, 'valor' => 6601]]);

        // Daniel pagou o presente inteiro e a pizza a mais: o que passa não vira crédito.
        $this->pix('2026-07-04', 9500, 'PIX Daniel', $presente, $daniel);
        $this->pix('2026-11-28', 4200, 'PIX Daniel', $pizza, $daniel);
        // Reembolso sem pessoa não baixa parte de ninguém.
        $this->pix('2026-07-05', 1000, 'PIX Victor', $presente);

        $victor->dividas()->create(['descricao' => 'Presente da Ayumi', 'valor' => 8500, 'data' => '2026-06-18']);
        $victor->dividas()->create(['descricao' => 'Paga', 'valor' => 5000, 'data' => '2026-05-05',
            'pagamento_id' => Lancamento::factory()->for($this->conta)->saida(5000)->create()->id]);

        $this->get(route('pessoas.index'))->assertInertia(fn (Assert $page) => $page
            ->component('pessoas/Index')
            ->where('pessoas.0.nome', 'Daniel')
            ->where('pessoas.0.teDeve', 0)
            ->where('pessoas.1.teDeve', 16101)
            ->where('pessoas.1.voceDeve', 8500)
            ->where('totais.teDevem', 16101)
            ->where('totais.voceDeve', 8500));

        $this->get(route('pessoas.show', $victor))->assertInertia(fn (Assert $page) => $page
            ->component('pessoas/Show')
            ->where('totais.teDeve', 16101)
            ->has('partes', 2)
            ->where('partes.0.gasto.descricao', 'Pizza')
            ->where('partes.0.falta', 6601)
            ->where('partes.1.pago', 0)
            ->has('dividas', 2));
    }

    public function test_sugere_o_pix_com_o_nome_da_pessoa_para_a_parte_mais_proxima_e_liga(): void
    {
        $ayumi = Pessoa::factory()->create(['nome' => 'Ayumi', 'apelidos' => "Ayumi Mizuta\nAYU"]);
        $julho = Lancamento::factory()->for($this->conta)->saida(56999)->create(['data' => '2026-07-02']);
        $novembro = Lancamento::factory()->for($this->conta)->saida(52163)->create(['data' => '2026-11-16']);
        $julho->partes()->create(['pessoa_id' => $ayumi->id, 'valor' => 9500]);
        $parte = $novembro->partes()->create(['pessoa_id' => $ayumi->id, 'valor' => 7343]);

        $pix = $this->pix('2026-11-23', 7343, 'PIX RECEBIDO AYUMI  MIZUTÁ');
        // Antes do gasto de novembro, só pode ser do de julho, mesmo com o valor exato do de novembro.
        $this->pix('2026-07-03', 7343, 'PIX RECEBIDO Ayumi Mizuta');
        // Nome que não é de ninguém fica de fora, e apelido curto demais ("AYU") não casa com nada.
        $this->pix('2026-11-23', 5000, 'PIX RECEBIDO Fulano de Tal');
        $this->pix('2026-11-24', 5000, 'PIX RECEBIDO PAYU PAGAMENTOS');

        $this->get(route('pessoas.index'))->assertInertia(fn (Assert $page) => $page
            ->has('sugestoes', 2)
            ->where('sugestoes.0.entrada.id', $pix->id)
            ->where('sugestoes.0.parteId', $parte->id)
            ->where('sugestoes.0.falta', 7343)
            ->where('sugestoes.1.gasto.id', $julho->id));

        $this->post(route('pessoas.receber', $ayumi), ['lancamento_id' => $pix->id, 'parte_id' => $parte->id])->assertRedirect();

        $this->assertSame([$novembro->id, $ayumi->id], [$pix->refresh()->reembolso_de_id, $pix->pessoa_id]);
        $this->get(route('pessoas.index'))->assertInertia(fn (Assert $page) => $page->has('sugestoes', 1));
    }

    public function test_receber_recusa_o_que_nao_e_entrada_solta_o_que_passa_do_gasto_e_parte_de_outra_pessoa(): void
    {
        [$ayumi, $outra] = Pessoa::factory()->count(2)->create();
        $gasto = Lancamento::factory()->for($this->conta)->saida(10000)->create(['data' => '2026-11-01']);
        $parte = $gasto->partes()->create(['pessoa_id' => $ayumi->id, 'valor' => 5000]);
        $this->pix('2026-11-02', 8000, 'Outro reembolso', $gasto);

        $grande = $this->pix('2026-11-03', 3000, 'PIX grande');
        $saida = Lancamento::factory()->for($this->conta)->saida(1000)->create();

        $this->post(route('pessoas.receber', $ayumi), ['lancamento_id' => $grande->id, 'parte_id' => $parte->id])->assertSessionHasErrors('lancamento_id');
        $this->post(route('pessoas.receber', $ayumi), ['lancamento_id' => $saida->id, 'parte_id' => $parte->id])->assertSessionHasErrors('lancamento_id');
        $this->post(route('pessoas.receber', $outra), ['lancamento_id' => $grande->id, 'parte_id' => $parte->id])->assertSessionHasErrors('parte_id');

        $this->assertNull($grande->refresh()->reembolso_de_id);
    }

    public function test_cadastra_edita_e_exclui_pessoa_sem_perder_o_reembolso(): void
    {
        $this->post(route('pessoas.store'), ['nome' => ' Sinnara ', 'apelidos' => "SINNARA MARTINS\n"])->assertRedirect();
        $pessoa = Pessoa::query()->sole();
        $this->assertSame(['Sinnara', 'SINNARA MARTINS'], [$pessoa->nome, $pessoa->apelidos]);

        $this->post(route('pessoas.store'), ['nome' => 'Sinnara'])->assertSessionHasErrors('nome');
        $this->put(route('pessoas.update', $pessoa), ['nome' => 'Sinnara S.', 'apelidos' => ''])->assertRedirect();
        $this->assertNull($pessoa->refresh()->apelidos);

        $emprestimo = Lancamento::factory()->for($this->conta)->saida(15000)->create();
        $emprestimo->partes()->create(['pessoa_id' => $pessoa->id, 'valor' => 15000]);
        $pix = $this->pix('2026-11-01', 1000, 'Devolveu um pouco', $emprestimo, $pessoa);
        $pessoa->dividas()->create(['descricao' => 'x', 'valor' => 100, 'data' => '2026-11-01']);

        $this->delete(route('pessoas.destroy', $pessoa))->assertRedirect(route('pessoas.index'));

        $this->assertSame([0, 0], [Parte::query()->count(), Divida::query()->count()]);
        $this->assertSame([$emprestimo->id, null], [$pix->refresh()->reembolso_de_id, $pix->pessoa_id]);
    }

    public function test_divida_e_anotada_paga_com_uma_saida_e_reaberta(): void
    {
        $daniel = Pessoa::factory()->create(['nome' => 'Daniel', 'apelidos' => 'DANIEL MORAES']);
        $pix = Lancamento::factory()->for($this->conta)->saida(8500)->create(['data' => '2026-06-18', 'descricao' => 'PIX ENVIADO DANIEL MORAES FAGUNDES']);
        Lancamento::factory()->for($this->conta)->saida(1000)->create(['descricao' => 'Padaria']);

        $this->post(route('dividas.store', $daniel), ['descricao' => 'Presente da Ayumi', 'valor' => '85,00', 'data' => '2026-06-10'])->assertRedirect();
        $this->post(route('dividas.store', $daniel), ['descricao' => '', 'valor' => '0', 'data' => 'ontem'])->assertSessionHasErrors(['descricao', 'valor', 'data']);
        $divida = Divida::query()->sole();
        $this->assertSame(8500, $divida->valor);

        // Para pagar, a página sugere as saídas com o nome dele.
        $this->get(route('pessoas.show', $daniel))->assertInertia(fn (Assert $page) => $page
            ->has('saidas', 1)
            ->where('saidas.0.id', $pix->id)
            ->where('totais.voceDeve', 8500));

        $this->put(route('dividas.update', $divida), ['pagamento_id' => $pix->id])->assertRedirect();
        $this->assertSame($pix->id, $divida->refresh()->pagamento_id);

        // A mesma saída não paga duas dívidas, e entrada não paga nada.
        $outra = $daniel->dividas()->create(['descricao' => 'Outra', 'valor' => 100, 'data' => '2026-06-11']);
        $this->put(route('dividas.update', $outra), ['pagamento_id' => $pix->id])->assertSessionHasErrors('pagamento_id');
        $this->put(route('dividas.update', $outra), ['pagamento_id' => $this->pix('2026-06-01', 100, 'Entrada')->id])->assertSessionHasErrors('pagamento_id');

        $this->put(route('dividas.update', $divida), ['pagamento_id' => null])->assertRedirect();
        $this->assertNull($divida->refresh()->pagamento_id);

        $this->delete(route('dividas.destroy', $outra))->assertRedirect(route('pessoas.show', $daniel));
        $this->assertSame(1, Divida::query()->count());
    }

    public function test_a_lista_de_lancamentos_mostra_quanto_foi_dividido(): void
    {
        $daniel = Pessoa::factory()->create();
        $gasto = Lancamento::factory()->for($this->conta)->saida(24200)->create(['data' => '2026-11-27']);
        $gasto->partes()->create(['pessoa_id' => $daniel->id, 'valor' => 4135]);
        $this->pix('2026-11-28', 1000, 'PIX Daniel', $gasto, $daniel);

        $this->get(route('lancamentos.index', ['mes' => '2026-11']))->assertInertia(fn (Assert $page) => $page
            ->where('lancamentos.1.descricao', $gasto->descricao)
            ->where('lancamentos.1.aReceber', 3135));
    }
}
