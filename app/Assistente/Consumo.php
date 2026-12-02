<?php

namespace App\Assistente;

/**
 * Quem respondeu e quanto custou, somado por todas as chamadas de uma resposta. Fica gravado
 * junto dela, para decidir o modelo pelo uso medido, e não por estimativa.
 */
final class Consumo
{
    public ?string $modelo = null;

    /** @var array{entrada: int, saida: int, cache_lida: int, cache_criada: int, chamadas: int} */
    public array $uso = ['entrada' => 0, 'saida' => 0, 'cache_lida' => 0, 'cache_criada' => 0, 'chamadas' => 0];

    public function contar(Rodada $rodada): void
    {
        // O modelo que respondeu de fato: se houve troca por recusa, é o substituto.
        $this->modelo = $rodada->modelo;
        $this->uso['entrada'] += $rodada->uso['entrada'];
        $this->uso['saida'] += $rodada->uso['saida'];
        $this->uso['cache_lida'] += $rodada->uso['cache_lida'];
        $this->uso['cache_criada'] += $rodada->uso['cache_criada'];
        $this->uso['chamadas']++;
    }
}
