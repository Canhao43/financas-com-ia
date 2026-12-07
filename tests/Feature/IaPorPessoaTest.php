<?php

namespace Tests\Feature;

use App\Models\Analise;
use App\Models\Conversa;
use App\Models\Lancamento;
use App\Models\Mensagem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A IA desligada para uma pessoa: o assistente e a análise do mês somem da tela, as rotas deles
 * dão 404, e nada do dado dela sai para o Gemini (docs/decisoes/0029). O Gemini está com chave em
 * todos os testes: o único motivo para não chamar é a IA da pessoa estar desligada.
 */
class IaPorPessoaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-20 10:00:00');
        Sleep::fake();
        Http::preventStrayRequests();
        config(['assistente.provedor' => 'gemini', 'assistente.gemini.chave' => 'chave-do-google', 'assistente.chave' => null, 'assistente.gemini.reserva' => null]);
        // Qualquer chamada ao Gemini fica registrada. A resposta é um erro, para a tela seguir sem
        // depender do formato da resposta.
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 400, 'message' => 'Erro', 'status' => 'X']], 400)]);

        Lancamento::factory()->saida(5000)->create(['data' => '2026-11-08', 'descricao' => 'Farmácia da esquina']);
    }

    public function test_sem_ia_o_menu_e_a_analise_somem_da_tela(): void
    {
        $this->actingAs(User::factory()->semIa()->create());
        // Uma análise de quando a IA estava ligada também não aparece.
        Analise::query()->create([
            'mes' => '2026-11', 'resumo' => 'A análise de antes.', 'destaques' => [], 'fatos' => [],
            'impressao' => str_repeat('0', 64), 'valores_sem_fonte' => [], 'modelo' => 'gemini-3.6-flash',
        ]);

        $this->get(route('dashboard'))
            ->assertInertia(fn (Assert $pagina) => $pagina->where('ia.ligada', false));

        $this->get(route('relatorios', ['mes' => '2026-11']))
            ->assertInertia(fn (Assert $pagina) => $pagina
                ->where('ia.ligada', false)
                ->where('analise', null)
                ->where('analiseLigada', false));
    }

    public function test_sem_ia_as_rotas_da_ia_dao_404_e_nada_vai_ao_gemini(): void
    {
        $this->actingAs(User::factory()->semIa()->create());
        $conversa = Conversa::query()->create(['titulo' => 'Conversa antiga']);

        $this->get(route('assistente.index'))->assertNotFound();
        $this->get(route('assistente.show', $conversa))->assertNotFound();
        $this->post(route('assistente.store'), ['pergunta' => 'Quanto gastei na padaria?'])->assertNotFound();
        $this->post(route('assistente.perguntar', $conversa), ['pergunta' => 'E em outubro?'])->assertNotFound();
        $this->post(route('relatorios.analise'), ['mes' => '2026-11'])->assertNotFound();
        $this->delete(route('assistente.destroy', $conversa))->assertNotFound();

        Http::assertNothingSent();
        $this->assertSame(0, Mensagem::query()->count());
        $this->assertModelExists($conversa);
    }

    /**
     * O mesmo caminho, com a IA ligada, chega ao Gemini: o teste de cima não passa por acaso.
     */
    public function test_com_ia_a_mesma_pergunta_e_a_analise_chegam_ao_gemini(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('dashboard'))
            ->assertInertia(fn (Assert $pagina) => $pagina->where('ia.ligada', true));
        $this->get(route('assistente.index'))->assertOk();

        $this->post(route('assistente.store'), ['pergunta' => 'Quanto gastei na padaria?']);
        Http::assertSent(fn (Request $pedido) => str_contains($pedido->url(), 'generativelanguage.googleapis.com')
            && str_contains($pedido->body(), 'Quanto gastei na padaria?'));

        $antes = count(Http::recorded());
        $this->post(route('relatorios.analise'), ['mes' => '2026-11']);
        $this->assertGreaterThan($antes, count(Http::recorded()));
    }

    public function test_o_comando_liga_e_desliga_a_ia_de_uma_pessoa(): void
    {
        $mae = User::factory()->create(['email' => 'mae@example.com']);

        $this->artisan('usuario:ia', ['email' => 'mae@example.com', 'estado' => 'desligada'])
            ->expectsOutputToContain('nada dos dados dela vai para o Claude ou o Gemini')
            ->assertSuccessful();
        $this->assertFalse($mae->refresh()->ia_ligada);

        // Sem o estado, só mostra.
        $this->artisan('usuario:ia', ['email' => 'mae@example.com'])
            ->expectsOutputToContain('está desligada')
            ->assertSuccessful();

        $this->artisan('usuario:ia', ['email' => 'mae@example.com', 'estado' => 'ligar'])
            ->expectsOutputToContain('Use ligada ou desligada')
            ->assertFailed();
        $this->artisan('usuario:ia', ['email' => 'ninguem@example.com', 'estado' => 'ligada'])
            ->expectsOutputToContain('Não existe usuário com o e-mail ninguem@example.com')
            ->assertFailed();
        $this->assertFalse($mae->refresh()->ia_ligada);

        $this->artisan('usuario:ia', ['email' => 'mae@example.com', 'estado' => 'ligada'])->assertSuccessful();
        $this->assertTrue($mae->refresh()->ia_ligada);
    }
}
