<?php

namespace App\Assistente;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * O Gemini pela API REST do Google (generateContent), com a chave do Google AI Studio
 * (GEMINI_API_KEY). Sem SDK: o Google não tem SDK oficial para PHP, e a chamada é um POST só.
 *
 * Privacidade depende do projeto da chave, não do código: no plano grátis o Google pode usar o
 * que é enviado para melhorar os produtos dele; num projeto com faturamento ativo, não.
 */
final class Gemini implements ModeloDeIa
{
    /** Erros em que o modelo se atrapalhou com as ferramentas: tentar de novo costuma resolver. */
    private const array CONFUSO = ['MALFORMED_FUNCTION_CALL', 'UNEXPECTED_TOOL_CALL', 'TOO_MANY_TOOL_CALLS', 'MISSING_THOUGHT_SIGNATURE', 'MALFORMED_RESPONSE'];

    /** O modelo reserva, depois que o principal falhou nesta pergunta. */
    private ?string $reservaEmUso = null;

    public function nome(): string
    {
        return 'Gemini';
    }

    public function chaveQueFalta(): string
    {
        return 'a chave da API do Google (GEMINI_API_KEY)';
    }

    public function configurado(): bool
    {
        return filled(config('assistente.gemini.chave'));
    }

    /**
     * $cache não muda o pedido: o Gemini reaproveita sozinho o começo repetido das chamadas
     * (cache implícito), sem marcação.
     */
    public function chamar(string $sistema, array $turnos, array $ferramentas = [], ?array $esquema = null, bool $cache = false): Rodada
    {
        $corpo = [
            'systemInstruction' => ['parts' => [['text' => $sistema]]],
            'contents' => array_map($this->conteudo(...), $turnos),
            'generationConfig' => ['maxOutputTokens' => config()->integer('assistente.max_tokens')],
        ];

        if ($ferramentas !== []) {
            $corpo['tools'] = [['functionDeclarations' => array_map(fn (array $ferramenta) => [
                'name' => $ferramenta['name'],
                'description' => $ferramenta['description'],
                'parametersJsonSchema' => self::esquema($ferramenta['inputSchema']),
            ], $ferramentas)]];
        }

        if ($esquema !== null) {
            $corpo['generationConfig']['responseMimeType'] = 'application/json';
            $corpo['generationConfig']['responseJsonSchema'] = self::esquema($esquema);
        }

        return $this->rodada($this->enviar($corpo));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function conteudo(Turno $turno): ?array
    {
        return match ($turno->papel) {
            'pessoa' => ['role' => 'user', 'parts' => array_map(fn (string $texto) => ['text' => $texto], $turno->textos)],
            'resposta' => ['role' => 'model', 'parts' => [['text' => $turno->textos[0]]]],
            // Volta como veio: a assinatura de pensamento das partes só vale intacta.
            'modelo' => is_array($turno->rodada?->bruto) ? $turno->rodada->bruto : null,
            'resultados' => ['role' => 'user', 'parts' => array_map(fn (array $item) => ['functionResponse' => array_filter([
                'name' => $item['pedido']->nome,
                'id' => $item['pedido']->id,
                // A resposta tem de ser um objeto; "output" e "error" são as chaves que a documentação usa.
                'response' => $item['resultado']->erro
                    ? ['error' => $item['resultado']->conteudo]
                    : ['output' => json_decode($item['resultado']->conteudo, true) ?? $item['resultado']->conteudo],
            ], fn (mixed $valor) => $valor !== null)], $turno->resultados)],
        };
    }

    /**
     * @param  array<string, mixed>  $corpo
     *
     * @throws FalhaDoModelo
     */
    private function enviar(array $corpo): Response
    {
        $principal = config()->string('assistente.gemini.modelo');
        $reserva = config('assistente.gemini.reserva');

        // Com reserva, o principal tem uma chance só: sobrecarregado, a pergunta vai para a reserva
        // em vez de esperar as novas tentativas. Depois da troca, o resto da pergunta fica na
        // reserva, para as rodadas de uma mesma resposta não alternarem de modelo.
        if ($this->reservaEmUso === null && is_string($reserva) && $reserva !== '' && $reserva !== $principal) {
            try {
                return $this->post($principal, $corpo, tentarDeNovo: false);
            } catch (ConnectionException|RequestException $erro) {
                if (! self::sobrecarga($erro)) {
                    throw $this->falha($erro, $principal);
                }

                $this->reservaEmUso = $reserva;
            }
        }

        $modelo = $this->reservaEmUso ?? $principal;

        try {
            return $this->post($modelo, $corpo, tentarDeNovo: true);
        } catch (ConnectionException|RequestException $erro) {
            throw $this->falha($erro, $modelo);
        }
    }

    /**
     * @param  array<string, mixed>  $corpo
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    private function post(string $modelo, array $corpo, bool $tentarDeNovo): Response
    {
        $pedido = Http::baseUrl(config()->string('assistente.gemini.url'))
            ->withHeaders(['x-goog-api-key' => config()->string('assistente.gemini.chave')])
            ->acceptJson()
            ->timeout(config()->integer('assistente.timeout'));

        if ($tentarDeNovo) {
            // 503 é o "modelo sobrecarregado", que costuma passar em segundos. O 429 da cota
            // grátis não passa tentando de novo na hora.
            $pedido = $pedido->retry([1000, 3000], when: fn (Throwable $erro) => self::sobrecarga($erro), throw: false);
        }

        return $pedido->post("models/{$modelo}:generateContent", $corpo)->throw();
    }

    private static function sobrecarga(Throwable $erro): bool
    {
        return $erro instanceof ConnectionException
            || ($erro instanceof RequestException && in_array($erro->response->status(), [500, 503], true));
    }

    private function falha(ConnectionException|RequestException $erro, string $modelo): FalhaDoModelo
    {
        return $erro instanceof ConnectionException
            ? new FalhaDoModelo('Não foi possível falar com o Gemini (sem conexão ou demorou demais). Tente de novo.', previous: $erro)
            : new FalhaDoModelo($this->mensagemDeErro($erro, $modelo), previous: $erro);
    }

    /**
     * O erro do jeito que a pessoa precisa ler. Só o inesperado vai para o log.
     */
    private function mensagemDeErro(RequestException $erro, string $modelo): string
    {
        $status = $erro->response->status();
        $texto = $erro->response->json('error.message');
        $chaveRecusada = in_array($status, [401, 403], true) || ($status === 400 && is_string($texto) && str_contains($texto, 'API key'));

        if ($chaveRecusada) {
            return 'A chave da API do Google foi recusada. Confira GEMINI_API_KEY no .env.';
        }

        if ($status === 429) {
            return 'O limite de uso da API do Gemini foi atingido (no plano grátis, o limite é por minuto e por dia). Tente de novo mais tarde.';
        }

        if (in_array($status, [500, 503], true)) {
            return 'O Gemini está sobrecarregado agora. Tente de novo em alguns minutos.';
        }

        if ($status === 404) {
            return "O modelo \"{$modelo}\" não está disponível para esta chave. Confira GEMINI_MODEL no .env.";
        }

        report($erro);

        return 'O Gemini não respondeu agora. Tente de novo em instantes.';
    }

    /**
     * @throws FalhaDoModelo
     */
    private function rodada(Response $resposta): Rodada
    {
        $uso = $resposta->json('usageMetadata');
        $uso = is_array($uso) ? $uso : [];
        $numero = fn (string $campo) => is_int($uso[$campo] ?? null) ? $uso[$campo] : 0;
        $modelo = $resposta->json('modelVersion');
        $modelo = is_string($modelo) && $modelo !== '' ? $modelo : config()->string('assistente.gemini.modelo');
        $consumo = [
            // O que veio do cache já está dentro do total da entrada.
            'entrada' => max(0, $numero('promptTokenCount') - $numero('cachedContentTokenCount')),
            // O raciocínio é cobrado como saída.
            'saida' => $numero('candidatesTokenCount') + $numero('thoughtsTokenCount'),
            'cache_lida' => $numero('cachedContentTokenCount'),
            'cache_criada' => 0,
        ];

        $candidato = $resposta->json('candidates.0');

        if (! is_array($candidato)) {
            // Sem candidato, a própria pergunta foi bloqueada (promptFeedback.blockReason).
            return new Rodada(Parada::Recusa, '', [], $modelo, $consumo, null);
        }

        $conteudo = is_array($candidato['content'] ?? null) ? $candidato['content'] : [];
        $conteudo['role'] = 'model';
        $texto = '';
        $pedidos = [];

        foreach (is_array($conteudo['parts'] ?? null) ? $conteudo['parts'] : [] as $parte) {
            if (! is_array($parte)) {
                continue;
            }

            if (is_array($parte['functionCall'] ?? null)) {
                $chamada = $parte['functionCall'];
                $pedidos[] = new PedidoDeConsulta(
                    id: is_string($chamada['id'] ?? null) ? $chamada['id'] : null,
                    nome: is_string($chamada['name'] ?? null) ? $chamada['name'] : '',
                    entrada: is_array($chamada['args'] ?? null) ? $chamada['args'] : [],
                );
            } elseif (is_string($parte['text'] ?? null) && ($parte['thought'] ?? false) !== true) {
                // O texto pode vir partido em várias partes: junta sem separador, ou um JSON partido quebraria.
                $texto .= $parte['text'];
            }
        }

        $motivo = is_string($candidato['finishReason'] ?? null) ? $candidato['finishReason'] : 'STOP';

        if ($pedidos === [] && in_array($motivo, self::CONFUSO, true)) {
            report(new \RuntimeException("Gemini parou com {$motivo}."));

            throw new FalhaDoModelo('O Gemini se atrapalhou ao consultar os dados. Tente de novo ou pergunte de outro jeito.');
        }

        return new Rodada(
            parada: match (true) {
                $pedidos !== [] => Parada::Consulta,
                $motivo === 'MAX_TOKENS' => Parada::Limite,
                in_array($motivo, ['STOP', 'FINISH_REASON_UNSPECIFIED'], true) => Parada::Fim,
                // SAFETY, PROHIBITED_CONTENT, BLOCKLIST, SPII, RECITATION e afins.
                default => Parada::Recusa,
            },
            texto: trim($texto),
            pedidos: $pedidos,
            modelo: $modelo,
            uso: $consumo,
            bruto: $conteudo,
        );
    }

    /**
     * Só o pedaço do JSON Schema que todo modelo do Gemini aceita. O resto (como
     * additionalProperties) não faz falta: a entrada é validada em PHP antes de qualquer consulta.
     *
     * @param  array<mixed>  $esquema
     * @return array<string, mixed>
     */
    private static function esquema(array $esquema): array
    {
        $simples = array_intersect_key($esquema, array_flip(['type', 'description', 'enum', 'required']));

        if (is_array($esquema['properties'] ?? null) && $esquema['properties'] !== []) {
            $simples['properties'] = array_map(fn (mixed $propriedade) => is_array($propriedade) ? self::esquema($propriedade) : $propriedade, $esquema['properties']);
        }

        if (is_array($esquema['items'] ?? null)) {
            $simples['items'] = self::esquema($esquema['items']);
        }

        return $simples;
    }
}
