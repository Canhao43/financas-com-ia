<?php

namespace App\Assistente;

use App\Enums\SituacaoDaResposta;
use App\Models\Conversa;
use App\Models\Mensagem;
use Carbon\CarbonImmutable;

/**
 * Responde uma pergunta com o modelo do .env (Claude ou Gemini): ele pede consultas, o app
 * executa e devolve os números prontos, e no fim cada valor da resposta é conferido contra o
 * que as consultas devolveram.
 *
 * O loop é escrito à mão, e não com o tool runner de um SDK, porque o app precisa registrar
 * cada consulta e cada valor devolvido para a conferência, e nos testes trocar a API por
 * respostas gravadas.
 */
final class Assistente
{
    public function __construct(
        private ModeloDeIa $modelo,
        private CaixaDeFerramentas $ferramentas,
    ) {}

    public function configurado(): bool
    {
        return $this->modelo->configurado();
    }

    public function modelo(): ModeloDeIa
    {
        return $this->modelo;
    }

    public function perguntar(Conversa $conversa, string $pergunta): Mensagem
    {
        $hoje = CarbonImmutable::today();
        [$turnos, $permitidos] = $this->historico($conversa);
        $conversa->mensagens()->create(['papel' => 'usuario', 'texto' => $pergunta, 'hoje' => $hoje]);
        $conversa->touch();

        $turnos[] = $this->daPessoa($pergunta, $hoje);
        $permitidos = [...$permitidos, ...array_keys(ConferenciaDeValores::valores($pergunta))];
        $resposta = new RespostaEmAndamento;
        $nome = $this->modelo->nome();

        try {
            for ($vez = 1; $vez <= config()->integer('assistente.max_rodadas'); $vez++) {
                $rodada = $this->modelo->chamar(Instrucoes::SISTEMA, $turnos, $this->ferramentas->definicoes(), cache: true);
                $resposta->consumo->contar($rodada);

                if ($rodada->parada === Parada::Recusa) {
                    return $this->gravar($conversa, $resposta, SituacaoDaResposta::Recusada,
                        "O {$nome} não quis responder a essa pergunta. Tente perguntar de outro jeito.");
                }

                if ($rodada->parada === Parada::Limite) {
                    return $this->gravar($conversa, $resposta, SituacaoDaResposta::Limite,
                        'A resposta passou do tamanho máximo. Tente uma pergunta mais específica.');
                }

                if ($rodada->parada === Parada::Fim) {
                    $texto = $rodada->texto !== '' ? $rodada->texto : "O {$nome} não escreveu resposta. Tente perguntar de novo.";
                    $resposta->semFonte = ConferenciaDeValores::semFonte($texto, [...$permitidos, ...$resposta->valores]);

                    return $this->gravar($conversa, $resposta, SituacaoDaResposta::Respondida, $texto);
                }

                $turnos[] = Turno::modelo($rodada);
                $turnos[] = Turno::resultados($this->consultar($rodada, $resposta));
            }

            return $this->gravar($conversa, $resposta, SituacaoDaResposta::Limite,
                'Essa pergunta precisou de consultas demais e parei antes de terminar. Tente dividir em perguntas menores.');
        } catch (FalhaDoModelo $erro) {
            return $this->gravar($conversa, $resposta, SituacaoDaResposta::Erro, $erro->getMessage());
        }
    }

    /**
     * Executa as consultas pedidas e devolve os resultados, todos de uma vez.
     *
     * @return list<array{pedido: PedidoDeConsulta, resultado: ResultadoDaFerramenta}>
     */
    private function consultar(Rodada $rodada, RespostaEmAndamento $resposta): array
    {
        $resultados = [];

        foreach ($rodada->pedidos as $pedido) {
            $resultado = $this->ferramentas->executar($pedido->nome, $pedido->entrada);
            $resposta->consultas[] = [
                'ferramenta' => $pedido->nome,
                'descricao' => $this->ferramentas->descrever($pedido->nome, $pedido->entrada),
                'erro' => $resultado->erro,
            ];

            if (! $resultado->erro) {
                $resposta->valores = [...$resposta->valores, ...array_keys(ConferenciaDeValores::valores($resultado->conteudo))];
            }

            $resultados[] = ['pedido' => $pedido, 'resultado' => $resultado];
        }

        return $resultados;
    }

    /**
     * As últimas perguntas respondidas da conversa, só em texto: a pergunta com a data dela e a
     * resposta final. As consultas de cada pergunta não voltam (para uma pergunta seguinte, o
     * modelo consulta de novo), e os valores que elas devolveram continuam valendo na conferência.
     *
     * @return array{list<Turno>, list<string>}
     */
    private function historico(Conversa $conversa): array
    {
        $pares = [];
        $pergunta = null;

        foreach ($conversa->mensagens()->get() as $mensagem) {
            if ($mensagem->papel === 'usuario') {
                $pergunta = $mensagem;
            } elseif ($pergunta !== null && $mensagem->situacao === SituacaoDaResposta::Respondida) {
                // Só volta a pergunta que teve resposta; a que deu erro ou foi recusada fica de fora.
                $pares[] = [$pergunta, $mensagem];
            }
        }

        $turnos = [];
        $valores = [];
        foreach (array_slice($pares, -config()->integer('assistente.perguntas_anteriores')) as [$daPessoa, $doAssistente]) {
            $turnos[] = $this->daPessoa($daPessoa->texto, $daPessoa->hoje ?? CarbonImmutable::parse($daPessoa->created_at));
            $turnos[] = Turno::resposta($doAssistente->texto);
            foreach ($doAssistente->valores_das_consultas ?? [] as $valor) {
                if (is_string($valor)) {
                    $valores[] = $valor;
                }
            }
        }

        return [$turnos, $valores];
    }

    private function daPessoa(string $pergunta, CarbonImmutable $hoje): Turno
    {
        return Turno::pessoa(Instrucoes::contextoDoDia($hoje), $pergunta);
    }

    private function gravar(Conversa $conversa, RespostaEmAndamento $resposta, SituacaoDaResposta $situacao, string $texto): Mensagem
    {
        return $conversa->mensagens()->create([
            'papel' => 'assistente',
            'texto' => $texto,
            'situacao' => $situacao,
            'consultas' => $resposta->consultas,
            'valores_das_consultas' => array_values(array_unique($resposta->valores)),
            'valores_sem_fonte' => $resposta->semFonte,
            'modelo' => $resposta->consumo->modelo,
            'uso' => $resposta->consumo->uso,
        ]);
    }
}
