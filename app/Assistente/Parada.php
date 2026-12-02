<?php

namespace App\Assistente;

/**
 * Por que o modelo parou de escrever, do jeito que o app precisa decidir o próximo passo.
 */
enum Parada
{
    /** Terminou a resposta. */
    case Fim;

    /** Pediu consultas: o app executa e chama de novo. */
    case Consulta;

    /** Não quis responder (política do provedor). */
    case Recusa;

    /** Passou do tamanho máximo antes de terminar. */
    case Limite;
}
