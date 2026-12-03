<?php

namespace Tests\Feature;

use App\Assistente\AnaliseNaoEscrita;
use App\Assistente\AnalistaDoMes;
use App\Enums\SituacaoDaResposta;
use App\Models\Categoria;
use App\Models\Conversa;
use App\Models\Lancamento;
use App\Models\Mensagem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * O assistente e a análise com o Gemini. Nenhuma chamada de verdade: as respostas imitam o
 * formato do generateContent, e cada teste confere o que o app mandou e o que gravou.
 */
class GeminiTest extends TestCase
{
    use RefreshDatabase;

    private const string URL = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.6-flash:generateContent';

    /** @var list<array<string, mixed>|int> respostas na ordem; um inteiro é um erro HTTP com esse status */
    private array $respostas = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        $this->travelTo('2026-11-15 10:00:00');
        Sleep::fake();
        Http::preventStrayRequests();
        // Sem reserva, salvo nos testes dela: cada teste conta exatamente as chamadas que espera.
        config(['assistente.provedor' => 'gemini', 'assistente.gemini.chave' => 'chave-do-google', 'assistente.chave' => null, 'assistente.gemini.reserva' => null]);

        Http::fake(['generativelanguage.googleapis.com/*' => function () {
            $resposta = array_shift($this->respostas) ?? $this->fail('O app chamou a API mais vezes que o esperado.');

            return is_int($resposta)
                ? Http::response(['error' => ['code' => $resposta, 'message' => $resposta === 400 ? 'API key not valid. Please pass a valid API key.' : 'Erro', 'status' => 'X']], $resposta)
                : Http::response($resposta);
        }]);

        $mercado = Categoria::factory()->create(['nome' => 'Mercado']);
        $salario = Categoria::factory()->receita()->create(['nome' => 'Salário']);
        Lancamento::factory()->saida(62345)->create(['data' => '2026-09-08', 'categoria_id' => $mercado->id]);
        Lancamento::factory()->saida(71890)->create(['data' => '2026-10-08', 'categoria_id' => $mercado->id]);
        Lancamento::factory()->entrada(500000)->create(['data' => '2026-10-05', 'categoria_id' => $salario->id]);
    }

    /**
     * @param  list<array<string, mixed>>  $partes
     */
    private function apiResponde(array $partes, string $motivo = 'STOP'): void
    {
        $this->respostas[] = [
            'candidates' => [['content' => ['role' => 'model', 'parts' => $partes], 'finishReason' => $motivo, 'index' => 0]],
            'usageMetadata' => ['promptTokenCount' => 1200, 'cachedContentTokenCount' => 1000, 'candidatesTokenCount' => 80, 'thoughtsTokenCount' => 20, 'totalTokenCount' => 1300],
            'modelVersion' => 'gemini-3.6-flash-001',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function corpo(int $requisicao): array
    {
        $enviadas = Http::recorded();
        $this->assertArrayHasKey($requisicao, $enviadas);

        return $enviadas[$requisicao][0]->data();
    }

    private function perguntar(string $pergunta): Mensagem
    {
        $this->post(route('assistente.store'), ['pergunta' => $pergunta])->assertSessionHasNoErrors();

        return Mensagem::query()->where('papel', 'assistente')->latest('id')->firstOrFail();
    }

    public function test_responde_consultando_o_banco_e_a_resposta_do_modelo_volta_intacta(): void
    {
        $chamada = ['functionCall' => ['name' => 'resumo_do_mes', 'args' => ['mes' => '2026-10'], 'id' => 'chamada-1'], 'thoughtSignature' => 'assinatura-1'];
        $this->apiResponde([$chamada]);
        $this->apiResponde([['text' => 'Em outubro você gastou R$ 718,90 com mercado, '], ['text' => '+15,3% em relação a setembro.']]);

        $gravada = $this->perguntar('Quanto gastei com mercado em outubro?');

        Http::assertSent(fn (Request $request) => $request->url() === self::URL && $request->header('x-goog-api-key') === ['chave-do-google']);

        $primeira = $this->corpo(0);
        $this->assertStringContainsString('Não some, subtraia', $primeira['systemInstruction']['parts'][0]['text']);
        // Pergunta de "por quê" pede as consultas que explicam o mês, não só o resumo.
        $this->assertStringContainsString('buscar_lancamentos das despesas desse mês, ordem "maiores"', $primeira['systemInstruction']['parts'][0]['text']);
        $this->assertSame([['role' => 'user', 'parts' => [
            ['text' => 'Hoje é domingo, 15/11/2026.'],
            ['text' => 'Quanto gastei com mercado em outubro?'],
        ]]], $primeira['contents']);
        $declaracoes = $primeira['tools'][0]['functionDeclarations'];
        $this->assertCount(6, $declaracoes);
        // O esquema vai só com o que todo modelo aceita; o enum fica, o additionalProperties sai.
        $buscar = collect($declaracoes)->firstWhere('name', 'buscar_lancamentos');
        $this->assertIsArray($buscar);
        $this->assertSame(['maiores', 'recentes'], $buscar['parametersJsonSchema']['properties']['ordem']['enum']);
        $this->assertArrayNotHasKey('additionalProperties', $buscar['parametersJsonSchema']);

        // A segunda: a resposta do modelo volta como veio, com a assinatura, e o resultado
        // da consulta vai com o mesmo id da chamada, com os números prontos.
        $segunda = $this->corpo(1)['contents'];
        $this->assertSame(['role' => 'model', 'parts' => [$chamada]], $segunda[1]);
        $resposta = $segunda[2]['parts'][0]['functionResponse'];
        $this->assertSame('user', $segunda[2]['role']);
        $this->assertSame('resumo_do_mes', $resposta['name']);
        $this->assertSame('chamada-1', $resposta['id']);
        $this->assertStringContainsString('R$ 718,90', (string) json_encode($resposta['response']['output'], JSON_UNESCAPED_UNICODE));

        $this->assertSame(SituacaoDaResposta::Respondida, $gravada->situacao);
        $this->assertSame('Em outubro você gastou R$ 718,90 com mercado, +15,3% em relação a setembro.', $gravada->texto);
        $this->assertSame([], $gravada->valores_sem_fonte);
        $this->assertSame('gemini-3.6-flash-001', $gravada->modelo);
        // O cache já está dentro da entrada; o raciocínio conta como saída.
        $this->assertSame(['entrada' => 400, 'saida' => 200, 'cache_lida' => 2000, 'cache_criada' => 0, 'chamadas' => 2], $gravada->uso);

        $this->get(route('assistente.show', Conversa::query()->sole()))
            ->assertInertia(fn (Assert $page) => $page->where('ia.nome', 'Gemini'));
    }

    public function test_consulta_com_entrada_errada_volta_como_erro_para_o_modelo_corrigir(): void
    {
        $this->apiResponde([['functionCall' => ['name' => 'resumo_do_mes', 'args' => ['mes' => 'outubro']]]]);
        $this->apiResponde([['text' => 'Não consegui consultar esse mês.']]);

        $this->perguntar('E outubro?');

        $resposta = $this->corpo(1)['contents'][2]['parts'][0]['functionResponse'];
        $this->assertArrayHasKey('error', $resposta['response']);
        // Sem id na chamada, sem id na resposta.
        $this->assertArrayNotHasKey('id', $resposta);
    }

    public function test_valor_que_nao_veio_das_consultas_fica_marcado_sem_fonte(): void
    {
        $this->apiResponde([['text' => 'Você gastou R$ 999,99 em outubro.']]);

        $this->assertSame(['R$ 999,99'], $this->perguntar('Quanto gastei em outubro?')->valores_sem_fonte);
    }

    public function test_o_historico_vai_em_texto_com_o_papel_do_modelo(): void
    {
        $this->apiResponde([['text' => 'Olá! Pergunte sobre os seus gastos.']]);
        $this->perguntar('Oi');
        $this->apiResponde([['text' => 'Pergunte sobre um mês.']]);

        $this->post(route('assistente.perguntar', Conversa::query()->sole()), ['pergunta' => 'E agora?'])->assertSessionHasNoErrors();

        $conteudos = $this->corpo(1)['contents'];
        $this->assertCount(3, $conteudos);
        $this->assertSame(['role' => 'model', 'parts' => [['text' => 'Olá! Pergunte sobre os seus gastos.']]], $conteudos[1]);
    }

    public function test_bloqueio_e_resposta_cortada_viram_aviso(): void
    {
        $this->apiResponde([], 'SAFETY');
        $this->assertSame(SituacaoDaResposta::Recusada, ($bloqueada = $this->perguntar('Pergunta qualquer'))->situacao);
        $this->assertStringStartsWith('O Gemini não quis responder', $bloqueada->texto);

        // Pergunta bloqueada antes de qualquer resposta: não vem candidato.
        $this->respostas[] = ['promptFeedback' => ['blockReason' => 'SAFETY'], 'usageMetadata' => ['promptTokenCount' => 10]];
        $this->assertSame(SituacaoDaResposta::Recusada, $this->perguntar('Outra pergunta')->situacao);

        $this->apiResponde([['text' => 'Em outubro']], 'MAX_TOKENS');
        $this->assertSame(SituacaoDaResposta::Limite, $this->perguntar('Mais uma')->situacao);
    }

    public function test_chamada_malformada_vira_erro_para_tentar_de_novo(): void
    {
        $this->apiResponde([], 'MALFORMED_FUNCTION_CALL');

        $gravada = $this->perguntar('Quanto gastei?');

        $this->assertSame(SituacaoDaResposta::Erro, $gravada->situacao);
        $this->assertSame('O Gemini se atrapalhou ao consultar os dados. Tente de novo ou pergunte de outro jeito.', $gravada->texto);
    }

    /**
     * @return array<string, array{0: list<int>, 1: string}>
     */
    public static function errosDaApi(): array
    {
        return [
            'chave inválida' => [[400], 'A chave da API do Google foi recusada. Confira GEMINI_API_KEY no .env.'],
            'cota' => [[429], 'O limite de uso da API do Gemini foi atingido (no plano grátis, o limite é por minuto e por dia). Tente de novo mais tarde.'],
            // Sobrecarga: tenta mais duas vezes antes de desistir.
            'sobrecarga' => [[503, 503, 503], 'O Gemini está sobrecarregado agora. Tente de novo em alguns minutos.'],
            'modelo' => [[404], 'O modelo "gemini-3.6-flash" não está disponível para esta chave. Confira GEMINI_MODEL no .env.'],
        ];
    }

    /**
     * @param  list<int>  $status
     */
    #[DataProvider('errosDaApi')]
    public function test_erro_da_api_vira_mensagem(array $status, string $mensagem): void
    {
        $this->respostas = $status;

        $gravada = $this->perguntar('Quanto gastei?');

        $this->assertSame(SituacaoDaResposta::Erro, $gravada->situacao);
        $this->assertSame($mensagem, $gravada->texto);
        $this->assertSame([], $this->respostas);
    }

    public function test_sobrecarga_que_passa_na_segunda_tentativa_responde(): void
    {
        $this->respostas[] = 503;
        $this->apiResponde([['text' => 'Pergunte sobre um mês.']]);

        $this->assertSame(SituacaoDaResposta::Respondida, $this->perguntar('Oi')->situacao);
    }

    /**
     * @return list<string> o modelo de cada chamada feita, na ordem
     */
    private function modelosChamados(): array
    {
        return array_map(
            fn (array $par) => (string) preg_replace('#.*/models/([^:]+):generateContent$#', '$1', $par[0]->url()),
            Http::recorded()->all(),
        );
    }

    public function test_principal_sobrecarregado_a_pergunta_vai_inteira_para_a_reserva(): void
    {
        config(['assistente.gemini.reserva' => 'gemini-3.5-flash-lite']);
        $this->respostas[] = 503;
        $this->apiResponde([['functionCall' => ['name' => 'resumo_do_mes', 'args' => ['mes' => '2026-10']]]]);
        $this->apiResponde([['text' => 'Em outubro você gastou R$ 718,90 com mercado.']]);

        $gravada = $this->perguntar('Quanto gastei em outubro?');

        $this->assertSame(SituacaoDaResposta::Respondida, $gravada->situacao);
        // Uma chance só para o principal; a segunda rodada da mesma resposta não volta para ele.
        $this->assertSame(['gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.5-flash-lite'], $this->modelosChamados());
    }

    public function test_erro_que_nao_e_sobrecarga_nao_passa_para_a_reserva(): void
    {
        config(['assistente.gemini.reserva' => 'gemini-3.5-flash-lite']);
        $this->respostas[] = 429;

        $this->assertStringStartsWith('O limite de uso da API do Gemini', $this->perguntar('Quanto gastei?')->texto);
        $this->assertSame(['gemini-3.6-flash'], $this->modelosChamados());
    }

    public function test_reserva_tambem_sobrecarregada_vira_a_mensagem_de_sempre(): void
    {
        config(['assistente.gemini.reserva' => 'gemini-3.5-flash-lite']);
        $this->respostas = [503, 503, 503, 503];

        $this->assertSame('O Gemini está sobrecarregado agora. Tente de novo em alguns minutos.', $this->perguntar('Quanto gastei?')->texto);
        // O principal uma vez; a reserva com as duas novas tentativas de sempre.
        $this->assertSame(['gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.5-flash-lite', 'gemini-3.5-flash-lite'], $this->modelosChamados());
    }

    public function test_sem_chave_o_assistente_fica_desligado_e_diz_qual_falta(): void
    {
        config(['assistente.gemini.chave' => null]);

        $this->post(route('assistente.store'), ['pergunta' => 'Oi'])
            ->assertSessionHasErrors(['pergunta' => 'O assistente está desligado: falta a chave da API do Google (GEMINI_API_KEY) no .env.']);

        $this->get(route('assistente.index'))->assertInertia(fn (Assert $page) => $page
            ->where('configurado', false)
            ->where('ia.chaveQueFalta', 'a chave da API do Google (GEMINI_API_KEY)'));
        Http::assertNothingSent();
    }

    public function test_analise_do_mes_com_saida_estruturada_e_correcao(): void
    {
        // Primeira versão cita um valor que não está nos dados; o JSON vem partido em duas partes.
        $this->apiResponde([['text' => '{"resumo": "Em outubro você gastou R$ 1,00.", '], ['text' => '"destaques": []}', 'thoughtSignature' => 'assinatura-a']]);
        $this->apiResponde([['text' => (string) json_encode(['resumo' => 'Em outubro você recebeu R$ 5.000,00 e gastou R$ 718,90.', 'destaques' => ['Mercado pesou mais.']])]]);

        $analise = $this->app->make(AnalistaDoMes::class)->escrever(CarbonImmutable::parse('2026-10-01'));

        $primeira = $this->corpo(0);
        $this->assertSame('application/json', $primeira['generationConfig']['responseMimeType']);
        $this->assertSame(['resumo', 'destaques'], $primeira['generationConfig']['responseJsonSchema']['required']);
        $this->assertArrayNotHasKey('additionalProperties', $primeira['generationConfig']['responseJsonSchema']);
        $this->assertArrayNotHasKey('tools', $primeira);

        // A correção leva a primeira resposta de volta, intacta, e a lista do que não bateu.
        $segunda = $this->corpo(1)['contents'];
        $this->assertSame('assinatura-a', $segunda[1]['parts'][1]['thoughtSignature']);
        $this->assertStringContainsString('R$ 1,00', $segunda[2]['parts'][0]['text']);

        $this->assertSame('Em outubro você recebeu R$ 5.000,00 e gastou R$ 718,90.', $analise->resumo);
        $this->assertSame(1, $analise->correcoes);
        $this->assertSame([], $analise->valores_sem_fonte);
        $this->assertSame('gemini-3.6-flash-001', $analise->modelo);
    }

    public function test_analise_recusada_diz_quem_recusou(): void
    {
        $this->apiResponde([], 'PROHIBITED_CONTENT');

        $this->expectException(AnaliseNaoEscrita::class);
        $this->expectExceptionMessage('O Gemini não quis escrever a análise deste mês.');

        $this->app->make(AnalistaDoMes::class)->escrever(CarbonImmutable::parse('2026-10-01'));
    }
}
