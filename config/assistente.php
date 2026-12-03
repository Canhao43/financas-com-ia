<?php

return [

    // Quem responde: "claude" (Anthropic) ou "gemini" (Google). O resto do app é igual nos dois.
    'provedor' => env('IA_PROVEDOR', 'claude'),

    // A chave é da conta da Anthropic do dono do app: sem ela, o assistente fica desligado.
    'chave' => env('ANTHROPIC_API_KEY'),

    // Trocar por um modelo mais barato é uma linha do .env (ex.: claude-haiku-5-5).
    'modelo' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),

    // Quanto o modelo pensa antes de responder. "medium" é o padrão do Opus 5.5, escrito aqui
    // para não mudar sozinho se o padrão da API mudar.
    'esforco' => env('ANTHROPIC_EFFORT', 'medium'),

    // O Gemini, com a chave do Google AI Studio. No plano grátis o Google pode usar o que é
    // enviado para melhorar os produtos dele; num projeto com faturamento ativo (o crédito mensal
    // do Google AI Pro serve), não.
    'gemini' => [
        'chave' => env('GEMINI_API_KEY'),
        'modelo' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
        // Quando o principal está sobrecarregado (503) ou não responde a tempo, a pergunta vai
        // para este, mais leve, em vez de virar erro. Vazio: sem reserva.
        'reserva' => env('GEMINI_MODEL_RESERVA', 'gemini-3.5-flash-lite'),
        'url' => 'https://generativelanguage.googleapis.com/v1beta',
    ],

    'max_tokens' => 16000,

    // Chamadas à API por pergunta (cada rodada pode pedir várias consultas). Um teto para
    // uma pergunta estranha não virar uma conta grande.
    'max_rodadas' => 8,

    // Quantas perguntas anteriores da conversa vão junto, para "e em setembro?" funcionar.
    'perguntas_anteriores' => 6,

    // Na análise do mês, quantas vezes o modelo reescreve se citar valor que não está nos
    // dados. Uma chance basta para corrigir um deslize; se persistir, a tela mostra o aviso.
    'correcoes_da_analise' => 1,

    // Segundos por chamada à API, contando as novas tentativas automáticas.
    'timeout' => 60,

];
