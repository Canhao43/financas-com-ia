<?php

return [

    // As chaves da Application e os Item IDs não ficam aqui: cada pessoa tem os dela, no banco
    // dela, gravados por php artisan openfinance:configurar (docs/decisoes/0029).

    'url' => env('PLUGGY_URL', 'https://api.pluggy.ai'),

    // Na primeira sincronização de uma conta, quantos dias para trás buscar (o --desde troca).
    'dias_na_primeira_vez' => 90,

    // Nas seguintes, quantos dias antes do fim da última buscar de novo. Lançamento de cartão e
    // de banco pode aparecer dias depois da data dele, e o que vier repetido a deduplicação ignora.
    'margem_em_dias' => 10,

    'timeout' => 30,

];
