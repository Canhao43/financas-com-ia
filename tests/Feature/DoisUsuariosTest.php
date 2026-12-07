<?php

namespace Tests\Feature;

use App\Bancos\BancoDoUsuario;
use App\Models\Categoria;
use App\Models\ChavesDoPluggy;
use App\Models\Conta;
use App\Models\Conversa;
use App\Models\Lancamento;
use App\Models\Pessoa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\BancosEmArquivo;
use Tests\TestCase;
use Throwable;

/**
 * Duas pessoas no mesmo app, cada uma com o banco num arquivo, como no servidor
 * (docs/decisoes/0028): cada uma vê só o próprio dado, e o endereço de um dado da outra dá 404.
 *
 * Antes de cada pedido, a conexão fica apontando para o banco da OUTRA pessoa. Se o banco de
 * quem entrou fosse aberto depois de o Laravel buscar o registro da URL, o teste pegaria.
 */
class DoisUsuariosTest extends TestCase
{
    use BancosEmArquivo, RefreshDatabase;

    private User $ana;

    private User $bia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-15 12:00:00');

        // A Ana tem mais de tudo: os números 2 e 3 só existem no banco dela.
        $this->ana = $this->pessoaComBanco(['name' => 'Ana', 'email' => 'ana@example.com']);
        $this->noBancoDe($this->ana, function (): void {
            $conta = Conta::factory()->create(['nome' => 'Conta da Ana']);
            Conta::factory()->create(['nome' => 'Poupanca da Ana']);
            Lancamento::factory()->for($conta)->count(3)->create(['descricao' => 'Segredo da Ana', 'data' => '2026-10-05']);
            Pessoa::factory()->create(['nome' => 'Devedor da Ana']);
            Conversa::query()->create(['titulo' => 'Conversa da Ana']);
        });

        $this->bia = $this->pessoaComBanco(['name' => 'Bia', 'email' => 'bia@example.com']);
        $this->noBancoDe($this->bia, function (): void {
            $conta = Conta::factory()->create(['nome' => 'Conta da Bia', 'saldo_inicial' => 10000]);
            Lancamento::factory()->for($conta)->saida(2500)->create(['descricao' => 'Cafe da Bia', 'data' => '2026-10-06']);
        });
    }

    private function pedidoDa(User $quem): static
    {
        app(BancoDoUsuario::class)->abrir($quem->is($this->ana) ? $this->bia : $this->ana);

        return $this->actingAs($quem);
    }

    public function test_cada_pessoa_ve_so_o_proprio_dado_em_cada_tela(): void
    {
        $telas = ['dashboard', 'lancamentos.index', 'contas.index', 'pessoas.index', 'assistente.index', 'relatorios', 'importacoes.index'];

        foreach ($telas as $tela) {
            $this->pedidoDa($this->bia)->get(route($tela))->assertOk()->assertDontSee('da Ana');
            $this->pedidoDa($this->ana)->get(route($tela))->assertOk()->assertDontSee('da Bia');
        }

        // E vê o que é dela: sem isto, uma tela vazia passaria no teste de cima.
        $this->pedidoDa($this->bia)->get(route('lancamentos.index'))->assertSee('Cafe da Bia');
        $this->pedidoDa($this->ana)->get(route('lancamentos.index'))->assertSee('Segredo da Ana');
        $this->pedidoDa($this->ana)->get(route('pessoas.index'))->assertSee('Devedor da Ana');
        $this->pedidoDa($this->ana)->get(route('assistente.index'))->assertSee('Conversa da Ana');
        $this->pedidoDa($this->bia)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('saldoTotal', 7500)->has('ultimos', 1));
    }

    public function test_o_endereco_de_um_dado_da_outra_pessoa_da_404(): void
    {
        $this->pedidoDa($this->bia)->get(route('lancamentos.edit', 2))->assertNotFound();
        $this->pedidoDa($this->bia)->put(route('lancamentos.update', 2), [])->assertNotFound();
        $this->pedidoDa($this->bia)->delete(route('lancamentos.destroy', 3))->assertNotFound();
        $this->pedidoDa($this->bia)->get(route('contas.edit', 2))->assertNotFound();
        $this->pedidoDa($this->bia)->put(route('contas.update', 2), [])->assertNotFound();
        $this->pedidoDa($this->bia)->get(route('pessoas.show', 1))->assertNotFound();
        $this->pedidoDa($this->bia)->delete(route('pessoas.destroy', 1))->assertNotFound();
        $this->pedidoDa($this->bia)->get(route('assistente.show', 1))->assertNotFound();
        $this->pedidoDa($this->bia)->delete(route('assistente.destroy', 1))->assertNotFound();

        $this->noBancoDe($this->ana, function (): void {
            $this->assertSame(3, Lancamento::query()->count());
            $this->assertSame(2, Conta::query()->count());
            $this->assertSame(1, Pessoa::query()->count());
            $this->assertSame(1, Conversa::query()->count());
        });
    }

    public function test_o_que_uma_pessoa_grava_vai_para_o_banco_dela(): void
    {
        $this->pedidoDa($this->bia)->post(route('contas.store'), ['nome' => 'Carteira da Bia', 'tipo' => 'dinheiro', 'saldo_inicial' => ''])
            ->assertRedirect(route('contas.index'));

        $this->assertTrue($this->noBancoDe($this->bia, fn () => Conta::query()->where('nome', 'Carteira da Bia')->exists()));
        $this->assertFalse($this->noBancoDe($this->ana, fn () => Conta::query()->where('nome', 'Carteira da Bia')->exists()));
    }

    public function test_sem_ninguem_entrar_o_dado_financeiro_nao_abre(): void
    {
        // O que vale fora dos testes: a conexão nasce apontando para um arquivo que não existe.
        $padrao = (require config_path('database.php'))['connections']['dados']['database'];
        $this->assertFileDoesNotExist($padrao);

        config(['database.connections.dados.database' => $padrao]);
        DB::purge('dados');

        try {
            Conta::query()->count();
            $this->fail('A consulta abriu um banco sem ninguém ter entrado.');
        } catch (Throwable $erro) {
            $this->assertStringContainsString('nenhum-usuario-entrou', $erro->getMessage());
        } finally {
            // O fim do teste (RefreshDatabase) abre a conexão: ela precisa apontar para um banco.
            app(BancoDoUsuario::class)->abrir($this->ana);
        }

        // E não criou o arquivo, que viraria um banco vazio no lugar.
        $this->assertFileDoesNotExist($padrao);
    }

    public function test_o_central_nao_tem_dado_financeiro_e_o_da_pessoa_nao_tem_o_que_e_do_central(): void
    {
        $centrais = BancoDoUsuario::TABELAS_CENTRAIS;
        $daAna = $this->noBancoDe($this->ana, fn () => $this->tabelas('dados'));

        $this->assertEqualsCanonicalizing([...$centrais, 'migrations'], $this->tabelas('central'));
        $this->assertSame([], array_values(array_intersect($centrais, $daAna)));
        $this->assertContains('contas', $daAna);
        $this->assertContains('migrations', $daAna);
    }

    /**
     * @return list<string>
     */
    private function tabelas(string $conexao): array
    {
        return collect(Schema::connection($conexao)->getTables())
            ->pluck('name')
            ->reject(fn (string $tabela): bool => str_starts_with($tabela, 'sqlite_'))
            ->values()
            ->all();
    }

    public function test_o_comando_cria_mais_uma_pessoa_com_o_banco_dela_e_recusa_email_repetido(): void
    {
        $this->artisan('usuario:criar')
            ->expectsQuestion('Nome', 'Outra Ana')
            ->expectsQuestion('E-mail', 'ana@example.com')
            ->expectsOutputToContain('já está em uso')
            ->assertFailed();
        $this->assertSame(2, User::query()->count());

        $this->artisan('usuario:criar')
            ->expectsQuestion('Nome', 'Carla')
            ->expectsQuestion('E-mail', 'carla@example.com')
            ->expectsQuestion('Senha (mínimo de 12 caracteres, com letras e números)', 'senha-forte-123')
            ->assertSuccessful();

        $carla = User::query()->where('email', 'carla@example.com')->sole();
        $this->assertFileExists(app(BancoDoUsuario::class)->caminho($carla));
        // Ligar a IA é uma escolha à parte (php artisan usuario:ia).
        $this->assertFalse($carla->ia_ligada);
        $this->assertSame(3, User::query()->count());

        // O banco dela nasce vazio, só com as categorias de partida.
        $this->noBancoDe($carla, function (): void {
            $this->assertSame(0, Conta::query()->count());
            $this->assertGreaterThan(0, Categoria::query()->count());
        });
    }

    /**
     * A sincronização diária (docs/decisoes/0029): cada pessoa lê o Pluggy com as chaves dela, e o
     * que chega vai para o banco dela. O Pluggy de mentira só responde a conexão de alguém com a
     * chave de acesso dessa pessoa: chave reaproveitada da anterior dá 403.
     */
    public function test_o_open_finance_de_cada_pessoa_usa_as_chaves_dela_e_grava_no_banco_dela(): void
    {
        Http::preventStrayRequests();
        Sleep::fake();

        foreach (['ana' => $this->ana, 'bia' => $this->bia] as $nome => $pessoa) {
            $this->noBancoDe($pessoa, function () use ($nome): void {
                Conta::query()->where('nome', 'Conta da '.ucfirst($nome))->firstOrFail()->forceFill(['pluggy_conta_id' => "conta-da-{$nome}"])->save();
                $chaves = new ChavesDoPluggy;
                $chaves->client_id = "id-da-{$nome}";
                $chaves->client_secret = "segredo-da-{$nome}";
                $chaves->itens = ["item-da-{$nome}"];
                $chaves->save();
            });
        }
        // Quem não configurou fica de fora, sem erro.
        $this->pessoaComBanco(['email' => 'carla@example.com']);

        $dona = fn (Request $pedido, string $nome) => $pedido->header('X-API-KEY') === ["chave-da-{$nome}"];
        Http::fake([
            'api.pluggy.ai/auth' => fn (Request $pedido) => Http::response(['apiKey' => str_replace('id-', 'chave-', (string) $pedido['clientId'])]),
            'api.pluggy.ai/accounts*' => function (Request $pedido) use ($dona) {
                $nome = str_replace('item-da-', '', (string) $pedido['itemId']);

                return $dona($pedido, $nome)
                    ? Http::response(['results' => [['id' => "conta-da-{$nome}", 'itemId' => $pedido['itemId'], 'type' => 'BANK', 'subtype' => 'CHECKING_ACCOUNT', 'name' => 'Conta', 'number' => '1', 'balance' => 0]]])
                    : Http::response(['message' => 'Forbidden'], 403);
            },
            'api.pluggy.ai/investments*' => Http::response(['results' => [], 'totalPages' => 1]),
            'api.pluggy.ai/v2/transactions*' => function (Request $pedido) use ($dona) {
                $nome = str_replace('conta-da-', '', (string) $pedido['accountId']);

                return $dona($pedido, $nome)
                    ? Http::response(['results' => [[
                        'id' => "t-{$nome}", 'date' => '2026-10-10T00:00:00.000Z', 'amount' => -12.34, 'type' => 'DEBIT', 'status' => 'POSTED',
                        'description' => 'Padaria da '.ucfirst($nome), 'currencyCode' => 'BRL',
                    ]], 'next' => null])
                    : Http::response(['message' => 'Forbidden'], 403);
            },
        ]);

        $this->artisan('openfinance:sincronizar', ['--todos' => true])
            ->expectsOutputToContain('carla@example.com: sem Open Finance configurado, ficou de fora.')
            ->assertSuccessful();

        $this->noBancoDe($this->ana, function (): void {
            $this->assertTrue(Lancamento::query()->where('descricao', 'Padaria da Ana')->exists());
            $this->assertFalse(Lancamento::query()->where('descricao', 'Padaria da Bia')->exists());
        });
        $this->noBancoDe($this->bia, function (): void {
            $this->assertTrue(Lancamento::query()->where('descricao', 'Padaria da Bia')->exists());
            $this->assertFalse(Lancamento::query()->where('descricao', 'Padaria da Ana')->exists());
        });

        // Uma chave de acesso por pessoa, pedida com as chaves dela.
        $pedidas = collect(Http::recorded(fn (Request $pedido) => str_ends_with($pedido->url(), '/auth')))
            ->map(fn (array $par) => $par[0]['clientId'].'/'.$par[0]['clientSecret'])->values()->all();
        $this->assertSame(['id-da-ana/segredo-da-ana', 'id-da-bia/segredo-da-bia'], $pedidas);
    }
}
