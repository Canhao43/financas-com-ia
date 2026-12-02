<?php

namespace App\Assistente;

/**
 * O provedor que responde: Claude ou Gemini, escolhido no .env (IA_PROVEDOR). O assistente e a
 * análise do mês só falam com esta interface; o formato de cada API fica dentro da implementação.
 */
interface ModeloDeIa
{
    /** Como a tela chama quem responde: "Claude", "Gemini". */
    public function nome(): string;

    /** O que falta no .env quando está desligado, para a tela dizer exatamente o quê. */
    public function chaveQueFalta(): string;

    public function configurado(): bool;

    /**
     * Uma chamada à API.
     *
     * @param  list<Turno>  $turnos  a conversa até aqui, na ordem
     * @param  list<array{name: string, description: string, inputSchema: array<string, mixed>}>  $ferramentas
     * @param  array<string, mixed>|null  $esquema  o JSON Schema da resposta, quando ela tem formato fixo
     * @param  bool  $cache  as instruções se repetem em toda chamada (o assistente) e vale guardá-las
     *
     * @throws FalhaDoModelo
     */
    public function chamar(string $sistema, array $turnos, array $ferramentas = [], ?array $esquema = null, bool $cache = false): Rodada;
}
