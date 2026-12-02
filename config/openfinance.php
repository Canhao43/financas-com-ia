<?php

return [

    // Credenciais da Application de desenvolvimento no dashboard.pluggy.ai. Sem elas, o comando
    // openfinance:sincronizar avisa o que falta e o resto do app funciona igual.
    'client_id' => env('PLUGGY_CLIENT_ID'),
    'client_secret' => env('PLUGGY_CLIENT_SECRET'),

    // Os Item IDs das conexões do Meu Pluggy (um por banco), separados por vírgula. A API não
    // deixa listar os itens numa conta de uso pessoal: eles vêm daqui.
    'itens' => array_values(array_filter(array_map('trim', explode(',', (string) env('PLUGGY_ITEMS', ''))))),

    'url' => env('PLUGGY_URL', 'https://api.pluggy.ai'),

    // Na primeira sincronização de uma conta, quantos dias para trás buscar (o --desde troca).
    'dias_na_primeira_vez' => 90,

    // Nas seguintes, quantos dias antes do fim da última buscar de novo. Lançamento de cartão e
    // de banco pode aparecer dias depois da data dele, e o que vier repetido a deduplicação ignora.
    'margem_em_dias' => 10,

    'timeout' => 30,

];
