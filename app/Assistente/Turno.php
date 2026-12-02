<?php

namespace App\Assistente;

/**
 * Uma vez de falar na conversa com o modelo, sem o formato de nenhuma API: cada provedor
 * traduz para o seu.
 */
final readonly class Turno
{
    /**
     * @param  'pessoa'|'resposta'|'modelo'|'resultados'  $papel
     * @param  list<string>  $textos
     * @param  list<array{pedido: PedidoDeConsulta, resultado: ResultadoDaFerramenta}>  $resultados
     */
    private function __construct(
        public string $papel,
        public array $textos = [],
        public ?Rodada $rodada = null,
        public array $resultados = [],
    ) {}

    /** O que a pessoa (ou o app, em nome dela) escreve: um ou mais textos. */
    public static function pessoa(string ...$textos): self
    {
        return new self('pessoa', textos: array_values($textos));
    }

    /** Uma resposta final de antes, só o texto (o histórico da conversa). */
    public static function resposta(string $texto): self
    {
        return new self('resposta', textos: [$texto]);
    }

    /** A rodada que o modelo acabou de devolver, para voltar inteira na próxima chamada. */
    public static function modelo(Rodada $rodada): self
    {
        return new self('modelo', rodada: $rodada);
    }

    /**
     * @param  list<array{pedido: PedidoDeConsulta, resultado: ResultadoDaFerramenta}>  $resultados
     */
    public static function resultados(array $resultados): self
    {
        return new self('resultados', resultados: $resultados);
    }
}
