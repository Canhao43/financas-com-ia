<?php

namespace App\Assistente;

/**
 * Uma resposta da API, já traduzida: por que parou, o texto, as consultas pedidas e o consumo.
 *
 * O conteúdo bruto vai junto porque volta para a API do jeito que veio: o raciocínio assinado
 * do Claude e a assinatura de pensamento do Gemini só valem se chegarem intactos.
 */
final readonly class Rodada
{
    /**
     * @param  list<PedidoDeConsulta>  $pedidos
     * @param  array{entrada: int, saida: int, cache_lida: int, cache_criada: int}  $uso
     */
    public function __construct(
        public Parada $parada,
        public string $texto,
        public array $pedidos,
        public string $modelo,
        public array $uso,
        public mixed $bruto,
    ) {}
}
