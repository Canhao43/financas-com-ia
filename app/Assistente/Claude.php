<?php

namespace App\Assistente;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaToolUseBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;

/**
 * O Claude pelo SDK oficial da Anthropic, pago pela conta do dono do app (ANTHROPIC_API_KEY).
 */
final class Claude implements ModeloDeIa
{
    public function __construct(
        private Client $cliente,
    ) {}

    public function nome(): string
    {
        return 'Claude';
    }

    public function chaveQueFalta(): string
    {
        return 'a chave da API da Anthropic (ANTHROPIC_API_KEY)';
    }

    public function configurado(): bool
    {
        return filled(config('assistente.chave'));
    }

    public function chamar(string $sistema, array $turnos, array $ferramentas = [], ?array $esquema = null, bool $cache = false): Rodada
    {
        try {
            return $this->rodada($this->cliente->beta->messages->create(...$this->parametros($sistema, $turnos, $ferramentas, $esquema, $cache)));
        } catch (APIException $erro) {
            throw new FalhaDoModelo(ErroDaApi::mensagem($erro), previous: $erro);
        }
    }

    /**
     * Os parâmetros da chamada num array, como o tool runner do próprio SDK monta os dele: o
     * histórico leva blocos da resposta (raciocínio, pedidos de consulta) de volta como vieram,
     * e o formato exato quem confere é o SDK e a API. O teste confere o que sai na requisição.
     *
     * @param  list<Turno>  $turnos
     * @param  list<array{name: string, description: string, inputSchema: array<string, mixed>}>  $ferramentas
     * @param  array<string, mixed>|null  $esquema
     * @return array<string, mixed>
     */
    private function parametros(string $sistema, array $turnos, array $ferramentas, ?array $esquema, bool $cache): array
    {
        $parametros = [
            'maxTokens' => config()->integer('assistente.max_tokens'),
            'messages' => array_map($this->mensagem(...), $turnos),
            'model' => config()->string('assistente.modelo'),
            // Se o modelo declinar por política, a API tenta outro modelo sozinha.
            'fallbacks' => 'default',
            'outputConfig' => array_filter([
                'effort' => config()->string('assistente.esforco'),
                'format' => $esquema === null ? null : ['type' => 'json_schema', 'schema' => $esquema],
            ]),
            'system' => $sistema,
            'thinking' => ['type' => 'adaptive'],
            'betas' => ['server-side-fallback-2026-07-01'],
        ];

        if ($cache) {
            // Cache em dois pontos: o fim das instruções (ferramentas + sistema, iguais em toda
            // pergunta) e o fim do histórico (a cada rodada de consultas, só o novo é cobrado inteiro).
            $parametros['cacheControl'] = ['type' => 'ephemeral'];
            $parametros['system'] = [['type' => 'text', 'text' => $sistema, 'cacheControl' => ['type' => 'ephemeral']]];
        }

        if ($ferramentas !== []) {
            $parametros['tools'] = $ferramentas;
        }

        return $parametros;
    }

    /**
     * @return array<string, mixed>
     */
    private function mensagem(Turno $turno): array
    {
        return match ($turno->papel) {
            'pessoa' => ['role' => 'user', 'content' => count($turno->textos) === 1
                ? $turno->textos[0]
                : array_map(fn (string $texto) => ['type' => 'text', 'text' => $texto], $turno->textos)],
            'resposta' => ['role' => 'assistant', 'content' => $turno->textos[0]],
            // A resposta do Claude volta inteira (com o raciocínio): a API confere que o
            // histórico chega igual ao que ela produziu.
            'modelo' => ['role' => 'assistant', 'content' => $turno->rodada?->bruto],
            'resultados' => ['role' => 'user', 'content' => array_map(fn (array $item) => [
                'type' => 'tool_result',
                'toolUseID' => $item['pedido']->id,
                'content' => $item['resultado']->conteudo,
                'isError' => $item['resultado']->erro,
            ], $turno->resultados)],
        };
    }

    private function rodada(BetaMessage $mensagem): Rodada
    {
        $textos = [];
        $pedidos = [];

        foreach ($mensagem->content as $bloco) {
            if ($bloco instanceof BetaTextBlock && trim($bloco->text) !== '') {
                $textos[] = trim($bloco->text);
            } elseif ($bloco instanceof BetaToolUseBlock) {
                $pedidos[] = new PedidoDeConsulta($bloco->id, $bloco->name, $bloco->input);
            }
        }

        return new Rodada(
            parada: match ($mensagem->stopReason) {
                'refusal' => Parada::Recusa,
                'max_tokens' => Parada::Limite,
                'tool_use' => Parada::Consulta,
                default => Parada::Fim,
            },
            texto: implode("\n\n", $textos),
            pedidos: $pedidos,
            // O modelo que respondeu de fato: se houve troca por recusa, é o substituto.
            modelo: $mensagem->model,
            uso: [
                'entrada' => $mensagem->usage->inputTokens,
                'saida' => $mensagem->usage->outputTokens,
                'cache_lida' => $mensagem->usage->cacheReadInputTokens ?? 0,
                'cache_criada' => $mensagem->usage->cacheCreationInputTokens ?? 0,
            ],
            bruto: $mensagem->content,
        );
    }
}
