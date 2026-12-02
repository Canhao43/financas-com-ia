<?php

namespace App\OpenFinance;

/**
 * Uma conta ou um cartão como o Open Finance informa. Do número, só os 4 últimos dígitos, como
 * no OFX: bastam para a pessoa reconhecer a conta.
 */
final readonly class ContaDoPluggy
{
    public function __construct(
        public string $id,
        public string $nome,
        public bool $cartao,
        public ?string $final,
        public ?int $saldo,
        /** A conexão (item) do Meu Pluggy de onde a conta veio: um banco. */
        public ?string $item = null,
    ) {}

    /**
     * @param  array<mixed>  $conta
     */
    public static function daApi(array $conta): self
    {
        $cartao = ($conta['type'] ?? null) === 'CREDIT';
        $digitos = (string) preg_replace('/\D/', '', is_scalar($conta['number'] ?? null) ? (string) $conta['number'] : '');
        // "Nubank Ultravioleta" diz mais que "Cartão de crédito"; sem o nome comercial, fica o genérico.
        $nome = ($conta['marketingName'] ?? null) ?: ($conta['name'] ?? null);

        return new self(
            id: is_scalar($conta['id'] ?? null) ? (string) $conta['id'] : throw new FalhaNoPluggy('O Pluggy devolveu uma conta sem id.'),
            nome: is_string($nome) && trim($nome) !== '' ? trim($nome) : 'Conta sem nome',
            cartao: $cartao,
            final: strlen($digitos) >= 4 ? substr($digitos, -4) : null,
            // O saldo do cartão é o da fatura, que não é o saldo da conta no app: comparar os dois
            // mostraria uma diferença que não existe.
            saldo: ! $cartao && is_numeric($conta['balance'] ?? null) ? Pluggy::centavos($conta['balance']) : null,
            item: is_string($conta['itemId'] ?? null) && $conta['itemId'] !== '' ? $conta['itemId'] : null,
        );
    }

    public function descricao(): string
    {
        return $this->nome.' ('.($this->cartao ? 'cartão' : 'conta').($this->final === null ? '' : ", final {$this->final}").')';
    }
}
