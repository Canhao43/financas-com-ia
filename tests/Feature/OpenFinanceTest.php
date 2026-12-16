<?php

namespace Tests\Feature;

use App\Console\Commands\SincronizarOpenFinance;
use App\Enums\OrigemLancamento;
use App\Enums\TipoConta;
use App\Models\ChavesDoPluggy;
use App\Models\Conta;
use App\Models\Importacao;
use App\Models\Lancamento;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Nenhuma chamada de verdade ao Pluggy: as respostas imitam o formato da API (v2 de
 * lançamentos, com cursor), e cada teste confere o que o app pediu e o que gravou.
 */
class OpenFinanceTest extends TestCase
{
    use RefreshDatabase;

    private Conta $corrente;

    private Conta $cartao;

    /** @var array<string, list<list<array<string, mixed>>>> conta do Pluggy => páginas de lançamentos */
    private array $paginas = [];

    /** @var list<list<array<string, mixed>>>|null páginas de investimentos da conexão; null = o banco não informa */
    private ?array $investimentos = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-02 10:00:00');
        Sleep::fake();
        Http::preventStrayRequests();

        // No terminal não há login: com uma pessoa só no app, o banco aberto é o dela.
        User::factory()->create(['email' => 'caio@example.com']);
        $this->chaves('id-de-teste', 'segredo-de-teste', ['item-1']);

        $this->corrente = Conta::factory()->create(['nome' => 'Nubank', 'tipo' => TipoConta::Corrente, 'saldo_inicial' => 0]);
        $this->cartao = Conta::factory()->create(['nome' => 'Cartão Nubank', 'tipo' => TipoConta::CartaoDeCredito, 'saldo_inicial' => 0]);

        $this->paginas = [
            'pluggy-corrente' => [[
                $this->transacao('t1', '2026-11-10T00:00:00.000Z', -50.00, 'DEBIT', 'Padaria'),
                $this->transacao('t2', '2026-11-05T00:00:00.000Z', 4100.00, 'CREDIT', 'Salário'),
                // 01h30 em UTC é 22h30 do dia anterior em São Paulo.
                $this->transacao('t3', '2026-11-11T01:30:00.000Z', -19.90, 'DEBIT', 'Lanche à noite'),
                $this->transacao('t4', '2026-12-01T00:00:00.000Z', -10.00, 'DEBIT', 'Ainda pendente', 'PENDING'),
            ]],
            'pluggy-cartao' => [[
                // No cartão a compra vem positiva (aumenta a fatura) e o pagamento negativo.
                $this->transacao('c1', '2026-11-12T00:00:00.000Z', 120.35, 'DEBIT', 'Mercado'),
                $this->transacao('c2', '2026-11-20T00:00:00.000Z', -300.00, 'CREDIT', 'Pagamento recebido'),
                // Compra em dólar: vale o valor convertido para a moeda da conta.
                [...$this->transacao('c3', '2026-11-15T00:00:00.000Z', 10.00, 'DEBIT', 'Loja nos EUA'), 'currencyCode' => 'USD', 'amountInAccountCurrency' => 57.32],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transacao(string $id, string $data, float $valor, string $tipo, string $descricao, string $status = 'POSTED'): array
    {
        return [
            'id' => $id, 'date' => $data, 'amount' => $valor, 'type' => $tipo, 'status' => $status,
            'description' => $descricao, 'descriptionRaw' => mb_strtoupper($descricao), 'currencyCode' => 'BRL',
        ];
    }

    private function pluggyResponde(): void
    {
        Http::fake([
            'api.pluggy.ai/auth' => Http::response(['apiKey' => 'chave-temporaria']),
            'api.pluggy.ai/accounts*' => Http::response(['page' => 1, 'total' => 2, 'totalPages' => 1, 'results' => [
                ['id' => 'pluggy-corrente', 'itemId' => 'item-1', 'type' => 'BANK', 'subtype' => 'CHECKING_ACCOUNT', 'name' => 'Conta Corrente', 'marketingName' => null, 'number' => '0001/12345678-9', 'balance' => 4030.10],
                ['id' => 'pluggy-cartao', 'itemId' => 'item-1', 'type' => 'CREDIT', 'subtype' => 'CREDIT_CARD', 'name' => 'Cartão de crédito', 'marketingName' => 'Nubank Ultravioleta', 'number' => '1234', 'balance' => 900.00],
            ]]),
            'api.pluggy.ai/investments*' => function (Request $request) {
                if ($this->investimentos === null) {
                    return Http::response(['message' => 'Not found'], 404);
                }
                $pagina = (int) $request['page'];

                return Http::response([
                    'page' => $pagina,
                    'totalPages' => max(1, count($this->investimentos)),
                    'results' => $this->investimentos[$pagina - 1] ?? [],
                ]);
            },
            'api.pluggy.ai/v2/transactions*' => function (Request $request) {
                $paginas = $this->paginas[$request['accountId']] ?? [[]];
                if (isset($request['after']) && ! ctype_digit((string) $request['after'])) {
                    return Http::response(['message' => 'Invalid cursor.', 'code' => 400, 'codeDescription' => 'INVALID_CURSOR'], 400);
                }
                $pagina = (int) ($request['after'] ?? 0);

                return Http::response([
                    'results' => $paginas[$pagina],
                    // Como a API manda: a consulta da próxima página, não só o cursor.
                    'next' => isset($paginas[$pagina + 1]) ? '?accountId='.$request['accountId'].'&dateFrom='.$request['dateFrom'].'&after='.($pagina + 1) : null,
                ]);
            },
        ]);
    }

    /**
     * @param  list<string>  $itens
     */
    private function chaves(string $id, string $segredo, array $itens): ChavesDoPluggy
    {
        $chaves = new ChavesDoPluggy;
        $chaves->client_id = $id;
        $chaves->client_secret = $segredo;
        $chaves->itens = $itens;
        $chaves->save();

        return $chaves;
    }

    private function sincronizarVinculando(): void
    {
        $this->artisan('openfinance:sincronizar')
            ->expectsChoice('Conta Corrente (conta, final 6789) é qual conta do app?', "#{$this->corrente->id} Nubank (Conta corrente)", [
                "#{$this->cartao->id} Cartão Nubank (Cartão de crédito)", "#{$this->corrente->id} Nubank (Conta corrente)", 'Pular por agora',
            ])
            ->expectsChoice('Nubank Ultravioleta (cartão, final 1234) é qual conta do app?', "#{$this->cartao->id} Cartão Nubank (Cartão de crédito)", [
                "#{$this->cartao->id} Cartão Nubank (Cartão de crédito)", 'Pular por agora',
            ])
            ->assertSuccessful();
    }

    /**
     * @return array<string, int> descrição => valor em centavos
     */
    private function valores(Conta $conta): array
    {
        return $conta->lancamentos()->orderBy('id')->pluck('valor', 'descricao')->map(fn ($valor) => (int) $valor)->all();
    }

    public function test_vincula_as_contas_e_importa_com_o_sinal_do_app(): void
    {
        $this->pluggyResponde();

        $this->sincronizarVinculando();

        $this->assertSame('pluggy-corrente', $this->corrente->refresh()->pluggy_conta_id);
        $this->assertSame('pluggy-cartao', $this->cartao->refresh()->pluggy_conta_id);

        // Na conta o pendente fica de fora: ainda pode mudar ou sumir.
        $this->assertSame(['Salário' => 410000, 'Padaria' => -5000, 'Lanche à noite' => -1990], $this->valores($this->corrente));
        $this->assertSame(['Mercado' => -12035, 'Loja nos EUA' => -5732, 'Pagamento recebido' => 30000], $this->valores($this->cartao));

        $lancamento = Lancamento::query()->where('descricao', 'Mercado')->firstOrFail();
        $this->assertSame(OrigemLancamento::Importado, $lancamento->origem);
        $this->assertSame('c1', $lancamento->id_externo);
    }

    public function test_no_cartao_o_pendente_entra_e_o_pagamento_nao_conta_em_dobro(): void
    {
        $this->paginas['pluggy-cartao'] = [[
            // A fatura aberta do Carrefour vem inteira como pendente.
            $this->transacao('c1', '2026-11-28T00:00:00.000Z', 45.00, 'DEBIT', 'Compra da fatura aberta', 'PENDING'),
            // O mesmo pagamento duas vezes: o DEBIT "PAGAMENTO PIX" e o CREDIT "Pagamento recebido".
            $this->transacao('c2', '2026-10-07T00:00:00.000Z', 1988.44, 'DEBIT', 'PAGAMENTO PIX'),
            $this->transacao('c3', '2026-10-08T00:00:00.000Z', -1988.44, 'CREDIT', 'Pagamento recebido'),
            // Outro pagamento, só como CREDIT: entra.
            $this->transacao('c4', '2026-11-08T00:00:00.000Z', -500.00, 'CREDIT', 'Pagamento recebido'),
        ]];
        $this->pluggyResponde();

        $this->sincronizarVinculando();

        $cartao = $this->cartao->lancamentos()->orderBy('data')->get()->map(fn (Lancamento $l) => [$l->data->toDateString(), $l->descricao, (int) $l->valor])->all();
        $this->assertSame([
            ['2026-10-07', 'PAGAMENTO PIX', 198844],
            ['2026-11-08', 'Pagamento recebido', 50000],
            ['2026-11-28', 'Compra da fatura aberta', -4500],
        ], $cartao);
    }

    public function test_no_cartao_a_parcela_repetida_conta_uma_vez_e_o_desconto_abate(): void
    {
        $parcela = fn (string $id, string $data, int $numero, string $status = 'PENDING') => $this->transacao($id, $data, 52.60, 'DEBIT', 'EBN *TikTok Shop', $status)
            + ['creditCardMetadata' => ['purchaseDate' => '2026-04-21T00:00:00.000Z', 'installmentNumber' => $numero, 'totalInstallments' => 3]];
        $this->paginas['pluggy-cartao'] = [[
            // Compra de 21/04 em 3x, como o Carrefour mandou: as parcelas 2 e 3 vêm no mês delas
            // e de novo com a data da compra.
            $parcela('t1', '2026-04-21T03:00:00.000Z', 1),
            $parcela('t2-repetida', '2026-04-21T03:00:00.000Z', 2),
            $parcela('t3-repetida', '2026-04-21T03:00:00.000Z', 3),
            $parcela('t2', '2026-06-05T03:00:00.000Z', 2),
            $parcela('t3', '2026-07-05T03:00:00.000Z', 3, 'POSTED'),
            // Outra compra, de mesmo valor e no mesmo dia, mas à vista: não é parcela de ninguém.
            $this->transacao('avulsa', '2026-04-21T03:00:00.000Z', 52.60, 'DEBIT', 'EBN *TikTok Shop'),
            // O desconto vem como DEBIT, mas a fatura só fecha com ele abatendo.
            $this->transacao('d1', '2026-09-10T03:00:00.000Z', 0.97, 'DEBIT', 'Desconto Exclusivo Cartão'),
        ]];
        $this->pluggyResponde();

        $this->sincronizarVinculando();

        $this->assertEqualsCanonicalizing(
            ['t1', 't2', 't3', 'avulsa', 'd1'],
            $this->cartao->lancamentos()->pluck('id_externo')->all(),
        );
        $this->assertSame(97, (int) $this->cartao->lancamentos()->where('id_externo', 'd1')->value('valor'));
        $this->assertSame(['2026-04-21', '2026-06-05', '2026-07-05'], $this->cartao->lancamentos()->whereIn('id_externo', ['t1', 't2', 't3'])->orderBy('data')->get()->map(fn (Lancamento $l) => $l->data->toDateString())->all());
    }

    public function test_o_pagamento_pendente_nao_duplica_quando_a_fatura_fecha(): void
    {
        $this->paginas['pluggy-cartao'] = [[
            $this->transacao('p1', '2026-11-30T00:00:00.000Z', 700.00, 'DEBIT', 'PAGAMENTO PIX', 'PENDING'),
        ]];
        $this->pluggyResponde();
        $this->sincronizarVinculando();

        // Fechada a fatura, o pagamento volta lançado, com id novo, e ganha o par "Pagamento recebido".
        $this->travelTo('2026-12-10 10:00:00');
        $this->paginas['pluggy-cartao'] = [[
            $this->transacao('p1-lancado', '2026-11-30T00:00:00.000Z', 700.00, 'DEBIT', 'PAGAMENTO PIX'),
            $this->transacao('p2', '2026-12-01T00:00:00.000Z', -700.00, 'CREDIT', 'Pagamento recebido'),
        ]];
        $this->artisan('openfinance:sincronizar')->assertSuccessful();

        $this->assertSame(['PAGAMENTO PIX' => 70000], $this->valores($this->cartao));
        $this->assertSame(1, $this->cartao->lancamentos()->count());
    }

    public function test_os_cofrinhos_do_banco_vao_para_a_conta_e_nao_para_o_cartao(): void
    {
        $this->investimentos = [
            [
                ['id' => 'i1', 'type' => 'FIXED_INCOME', 'subtype' => 'CDB', 'name' => 'Cofrinho viagem', 'balance' => 129.28],
                // Cofrinho resgatado continua na lista, zerado.
                ['id' => 'i2', 'type' => 'FIXED_INCOME', 'subtype' => 'CDB', 'name' => 'Cofrinho antigo', 'balance' => 0],
            ],
            [['id' => 'i3', 'type' => 'MUTUAL_FUND', 'subtype' => 'FIXED_INCOME_FUND', 'name' => 'Reserva', 'balance' => 1.58]],
        ];
        $this->pluggyResponde();

        $this->artisan('openfinance:sincronizar')
            ->expectsChoice('Conta Corrente (conta, final 6789) é qual conta do app?', "#{$this->corrente->id} Nubank (Conta corrente)", [
                "#{$this->cartao->id} Cartão Nubank (Cartão de crédito)", "#{$this->corrente->id} Nubank (Conta corrente)", 'Pular por agora',
            ])
            ->expectsChoice('Nubank Ultravioleta (cartão, final 1234) é qual conta do app?', "#{$this->cartao->id} Cartão Nubank (Cartão de crédito)", [
                "#{$this->cartao->id} Cartão Nubank (Cartão de crédito)", 'Pular por agora',
            ])
            ->expectsOutputToContain('Nubank: R$ 130,86 nos cofrinhos.')
            ->assertSuccessful();

        $this->assertSame(13086, $this->corrente->refresh()->cofrinhos);
        $this->assertSame('2026-12-02 10:00:00', $this->corrente->cofrinhos_em?->toDateTimeString());
        // Fora do saldo: o saldo continua sendo o inicial mais os lançamentos.
        $this->assertSame((int) $this->corrente->lancamentos()->sum('valor'), $this->corrente->saldoAtual());
        $this->assertNull($this->cartao->refresh()->cofrinhos);
        // Uma vez por conexão, seguindo as páginas.
        $this->assertCount(2, Http::recorded(fn (Request $request) => str_contains($request->url(), '/investments')));
    }

    public function test_sem_os_cofrinhos_os_lancamentos_entram_mesmo_assim(): void
    {
        $this->corrente->forceFill(['pluggy_conta_id' => 'pluggy-corrente', 'cofrinhos' => 5000])->save();
        $this->cartao->forceFill(['pluggy_conta_id' => 'pluggy-cartao'])->save();
        $this->investimentos = null;
        $this->pluggyResponde();

        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('Nubank: os cofrinhos ficaram como estavam.')
            ->assertSuccessful();

        $this->assertSame(5000, $this->corrente->refresh()->cofrinhos);
        $this->assertCount(3, $this->valores($this->corrente));
    }

    public function test_o_que_entrou_e_saiu_dos_cofrinhos_depois_da_posicao_do_banco_e_acertado(): void
    {
        $this->corrente->forceFill(['pluggy_conta_id' => 'pluggy-corrente'])->save();
        $this->cartao->forceFill(['pluggy_conta_id' => 'pluggy-cartao'])->save();
        // Como o PicPay: hoje é 02/12, e a posição dos cofrinhos ainda é a de 28/11.
        $this->investimentos = [[
            ['id' => 'i1', 'type' => 'FIXED_INCOME', 'name' => 'Cofrinho', 'balance' => 1250.00, 'date' => '2026-11-28T03:00:00.000Z'],
            ['id' => 'i2', 'type' => 'FIXED_INCOME', 'name' => 'Cofrinho', 'balance' => 40.00, 'date' => '2026-11-28T03:00:00.000Z'],
            ['id' => 'i3', 'type' => 'FIXED_INCOME', 'name' => 'Cofrinho resgatado', 'balance' => 0, 'date' => '2026-10-02T03:00:00.000Z'],
        ]];
        $cofrinho = ['categoryId' => '03060000', 'category' => 'Proceeds interests and dividends', 'operationType' => 'OUTROS'];
        $this->paginas['pluggy-corrente'] = [[
            // Depois da posição: o resgate sai dos cofrinhos e o aporte entra.
            [...$this->transacao('r1', '2026-11-30T20:43:00.000Z', 1250.37, 'CREDIT', 'Resgate na carteira Cofrinho'), ...$cofrinho],
            [...$this->transacao('a1', '2026-12-01T13:21:00.000Z', -20.00, 'DEBIT', 'Aporte na carteira Cofrinho'), ...$cofrinho, 'categoryId' => '03000000'],
            // No próprio dia da posição: a posição pode já contar com ele.
            [...$this->transacao('r2', '2026-11-28T15:00:00.000Z', 15.00, 'CREDIT', 'Resgate na carteira Cofrinho'), ...$cofrinho],
            // Rendimento pago na conta não tira nada da aplicação.
            [...$this->transacao('j1', '2026-12-01T00:00:00.000Z', 0.35, 'CREDIT', 'REMUNERACAO APLICACAO AUTOMATICA'), ...$cofrinho, 'operationType' => 'RENDIMENTO_APLIC_FINANCEIRA'],
            // Pendente ainda pode sumir; e o que não é de investimento não conta.
            [...$this->transacao('a2', '2026-12-01T14:00:00.000Z', -50.00, 'DEBIT', 'Aporte na carteira Cofrinho', 'PENDING'), ...$cofrinho],
            $this->transacao('s1', '2026-12-01T00:00:00.000Z', 4100.00, 'CREDIT', 'Salário'),
        ]];
        $this->pluggyResponde();

        // 1250,00 + 40,00 − 1250,37 (resgate) + 20,00 (aporte)
        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('Nubank: R$ 59,63 nos cofrinhos.')
            ->assertSuccessful();

        $this->assertSame(5963, $this->corrente->refresh()->cofrinhos);
        // A busca dos movimentos começa no dia seguinte ao da posição.
        $this->assertTrue(Http::recorded(fn (Request $request) => str_contains($request->url(), '/v2/transactions')
            && $request['accountId'] === 'pluggy-corrente' && $request['dateFrom'] === '2026-11-29')->isNotEmpty());
    }

    public function test_com_a_posicao_de_hoje_os_cofrinhos_ficam_como_o_banco_informa(): void
    {
        $this->corrente->forceFill(['pluggy_conta_id' => 'pluggy-corrente'])->save();
        $this->cartao->forceFill(['pluggy_conta_id' => 'pluggy-cartao'])->save();
        $this->investimentos = [[
            ['id' => 'i1', 'type' => 'FIXED_INCOME', 'name' => 'Caixinha', 'balance' => 80.00, 'date' => '2026-12-02T03:00:00.000Z'],
        ]];
        $this->paginas['pluggy-corrente'] = [[
            [...$this->transacao('r1', '2026-12-02T09:00:00.000Z', 20.00, 'CREDIT', 'Resgate RDB'), 'categoryId' => '03020000'],
        ]];
        $this->pluggyResponde();

        $this->artisan('openfinance:sincronizar')->assertSuccessful();

        $this->assertSame(8000, $this->corrente->refresh()->cofrinhos);
        // Só a busca do extrato: nenhuma a mais atrás de movimentos.
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_contains($request->url(), '/v2/transactions') && $request['accountId'] === 'pluggy-corrente'));
    }

    public function test_a_data_so_dia_nao_vira_o_dia_anterior_e_a_com_hora_vira_o_dia_de_sao_paulo(): void
    {
        $this->pluggyResponde();

        $this->sincronizarVinculando();

        $this->assertSame('2026-11-10', Lancamento::query()->where('descricao', 'Padaria')->firstOrFail()->data->toDateString());
        $this->assertSame('2026-11-10', Lancamento::query()->where('descricao', 'Lanche à noite')->firstOrFail()->data->toDateString());
    }

    public function test_cada_conta_vira_uma_importacao_e_so_a_corrente_leva_o_saldo_para_conferir(): void
    {
        $this->pluggyResponde();

        $this->sincronizarVinculando();

        $corrente = Importacao::query()->where('conta_id', $this->corrente->id)->sole();
        $this->assertSame(SincronizarOpenFinance::ORIGEM, $corrente->arquivo);
        $this->assertSame('6789', $corrente->final_da_conta);
        $this->assertSame(403010, $corrente->saldo_banco);
        $this->assertSame('2026-09-03', $corrente->inicio?->toDateString());
        $this->assertSame(3, $corrente->importados);

        // O saldo do cartão é a fatura, não o saldo da conta: não entra na conferência.
        $this->assertNull(Importacao::query()->where('conta_id', $this->cartao->id)->sole()->saldo_banco);
    }

    public function test_de_novo_nao_duplica_e_busca_a_partir_do_fim_da_ultima_menos_a_margem(): void
    {
        $this->pluggyResponde();
        $this->sincronizarVinculando();

        $this->travelTo('2026-12-20 10:00:00');
        $this->paginas['pluggy-corrente'][0][] = $this->transacao('t5', '2026-12-15T00:00:00.000Z', -80.00, 'DEBIT', 'Farmácia');

        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('Nubank: 1 novo(s), 0 vinculado(s) a lançamento manual, 3 já estava(m) no app.')
            ->assertSuccessful();

        $this->assertCount(4, $this->valores($this->corrente));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'v2/transactions')
            && $request['accountId'] === 'pluggy-corrente' && $request['dateFrom'] === '2026-11-22' && $request['dateTo'] === '2026-12-20');
    }

    public function test_segue_o_cursor_ate_a_ultima_pagina(): void
    {
        $this->paginas['pluggy-corrente'][] = [$this->transacao('t9', '2026-11-25T00:00:00.000Z', -7.50, 'DEBIT', 'Café da página 2')];
        $this->pluggyResponde();

        $this->sincronizarVinculando();

        $this->assertArrayHasKey('Café da página 2', $this->valores($this->corrente));
        Http::assertSent(fn (Request $request) => ($request['after'] ?? null) === '1');
    }

    public function test_desde_vale_na_primeira_vez(): void
    {
        $this->corrente->forceFill(['pluggy_conta_id' => 'pluggy-corrente'])->save();
        $this->cartao->forceFill(['pluggy_conta_id' => 'pluggy-cartao'])->save();
        $this->pluggyResponde();

        $this->artisan('openfinance:sincronizar', ['--desde' => '2026-06-01'])->assertSuccessful();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'v2/transactions') && $request['dateFrom'] === '2026-06-01');
        $this->artisan('openfinance:sincronizar', ['--desde' => '01/06/2026'])->assertFailed();
    }

    public function test_sem_conta_livre_ou_sem_terminal_avisa_e_nao_importa(): void
    {
        $this->pluggyResponde();
        Conta::query()->update(['arquivada' => true]);

        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('Crie a conta no app')
            ->assertSuccessful();

        Conta::query()->update(['arquivada' => false]);

        $this->artisan('openfinance:sincronizar', ['--no-interaction' => true])
            ->expectsOutputToContain('Rode o comando no terminal para escolher')
            ->assertSuccessful();

        $this->assertSame(0, Lancamento::query()->count());
    }

    public function test_pular_deixa_a_conta_sem_vinculo(): void
    {
        $this->pluggyResponde();

        $this->artisan('openfinance:sincronizar')
            ->expectsChoice('Conta Corrente (conta, final 6789) é qual conta do app?', 'Pular por agora', [
                "#{$this->cartao->id} Cartão Nubank (Cartão de crédito)", "#{$this->corrente->id} Nubank (Conta corrente)", 'Pular por agora',
            ])
            ->expectsChoice('Nubank Ultravioleta (cartão, final 1234) é qual conta do app?', 'Pular por agora', [
                "#{$this->cartao->id} Cartão Nubank (Cartão de crédito)", "#{$this->corrente->id} Nubank (Conta corrente)", 'Pular por agora',
            ])
            ->assertSuccessful();

        $this->assertNull($this->corrente->refresh()->pluggy_conta_id);
        $this->assertSame(0, Lancamento::query()->count());
    }

    public function test_conta_arquivada_fica_de_fora(): void
    {
        $this->corrente->forceFill(['pluggy_conta_id' => 'pluggy-corrente', 'arquivada' => true])->save();
        $this->cartao->forceFill(['pluggy_conta_id' => 'pluggy-cartao'])->save();
        $this->pluggyResponde();

        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('Nubank: arquivada, ficou de fora.')
            ->assertSuccessful();

        $this->assertSame([], $this->valores($this->corrente));
        $this->assertCount(3, $this->valores($this->cartao));
    }

    public function test_com_duas_pessoas_no_app_o_comando_pergunta_de_quem_e_o_banco(): void
    {
        User::factory()->create(['email' => 'mae@example.com']);

        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('diga de quem é o banco com --usuario=e-mail')
            ->assertFailed();

        $this->artisan('openfinance:sincronizar', ['--usuario' => 'ninguem@example.com'])
            ->expectsOutputToContain('Não existe usuário com o e-mail ninguem@example.com')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_sem_configuracao_diz_o_que_falta(): void
    {
        ChavesDoPluggy::query()->delete();

        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('O Open Finance de caio@example.com não está configurado: rode php artisan openfinance:configurar')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_chave_recusada_vira_mensagem(): void
    {
        Http::fake(['api.pluggy.ai/auth' => Http::response(['message' => 'Unauthorized'], 401)]);

        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('O Pluggy recusou o acesso. Confira o client ID e o client secret com php artisan openfinance:configurar.')
            ->assertFailed();
    }

    public function test_configurar_guarda_as_chaves_cifradas_no_banco_da_pessoa(): void
    {
        ChavesDoPluggy::query()->delete();

        $this->artisan('openfinance:configurar')
            ->expectsQuestion('Client ID', ' id-novo ')
            ->expectsQuestion('Client secret', 'segredo-novo')
            ->expectsQuestion('Item IDs das conexões do Meu Pluggy, separados por vírgula', 'item-a, item-b,,item-a')
            ->expectsOutputToContain('configurado, com 2 conexão(ões)')
            ->assertSuccessful();

        $chaves = ChavesDoPluggy::query()->sole();
        $this->assertSame('id-novo', $chaves->client_id);
        $this->assertSame('segredo-novo', $chaves->client_secret);
        $this->assertSame(['item-a', 'item-b'], $chaves->itens);

        // No arquivo do banco, nada aparece em claro.
        $gravado = json_encode(DB::table('chaves_do_pluggy')->first(), JSON_THROW_ON_ERROR);
        foreach (['id-novo', 'segredo-novo', 'item-a'] as $texto) {
            $this->assertStringNotContainsString($texto, $gravado);
        }
    }

    public function test_configurar_de_novo_troca_os_itens_e_o_segredo_em_branco_fica(): void
    {
        $this->artisan('openfinance:configurar')
            ->expectsQuestion('Client ID', 'id-de-teste')
            ->expectsQuestion('Client secret (em branco, fica o de antes)', '')
            ->expectsQuestion('Item IDs das conexões do Meu Pluggy, separados por vírgula', 'item-1,item-2')
            ->assertSuccessful();

        $chaves = ChavesDoPluggy::query()->sole();
        $this->assertSame('segredo-de-teste', $chaves->client_secret);
        $this->assertSame(['item-1', 'item-2'], $chaves->itens);
    }

    public function test_a_sincronizacao_de_todos_roda_todo_dia_depois_da_atualizacao_do_meu_pluggy(): void
    {
        $agendado = collect(app(Schedule::class)->events())
            ->filter(fn (Event $evento) => str_contains((string) $evento->command, 'openfinance:sincronizar --todos'));

        $this->assertCount(1, $agendado);
        // O Meu Pluggy atualiza perto do meio-dia: às 16h30, a atualização do dia já chegou.
        $this->assertSame('30 16 * * *', $agendado->first()?->expression);
        $this->assertSame('America/Sao_Paulo', config('app.timezone'));
    }

    public function test_todos_e_usuario_juntos_nao_valem(): void
    {
        $this->artisan('openfinance:sincronizar', ['--todos' => true, '--usuario' => 'caio@example.com'])
            ->expectsOutputToContain('Use --usuario ou --todos, não os dois.')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_item_que_nao_existe_vira_mensagem(): void
    {
        Http::fake([
            'api.pluggy.ai/auth' => Http::response(['apiKey' => 'chave-temporaria']),
            'api.pluggy.ai/accounts*' => Http::response(['message' => 'Item not found'], 404),
        ]);

        $this->artisan('openfinance:sincronizar')
            ->expectsOutputToContain('O Pluggy não achou a conexão item-1 (confira os Item IDs com php artisan openfinance:configurar).')
            ->assertFailed();
    }

    public function test_a_chave_vai_no_cabecalho_e_e_pedida_uma_vez_so(): void
    {
        $this->pluggyResponde();

        $this->sincronizarVinculando();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.pluggy.ai/auth'
            && $request['clientId'] === 'id-de-teste' && $request['clientSecret'] === 'segredo-de-teste');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/accounts') && $request->header('X-API-KEY') === ['chave-temporaria']);
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/auth')));
    }
}
