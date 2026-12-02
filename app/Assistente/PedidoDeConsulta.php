<?php

namespace App\Assistente;

/**
 * Uma ferramenta que o modelo pediu, com a entrada crua (ainda não validada).
 */
final readonly class PedidoDeConsulta
{
    /**
     * @param  array<string, mixed>  $entrada
     */
    public function __construct(
        public ?string $id,
        public string $nome,
        public array $entrada,
    ) {}
}
