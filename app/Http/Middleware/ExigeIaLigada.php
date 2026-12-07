<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O assistente e a análise do mês mandam o dado da pessoa para o Claude ou o Gemini. Para quem
 * está com a IA desligada, essas rotas não existem: o menu some, e o endereço digitado à mão dá
 * 404 antes de qualquer chamada (docs/decisoes/0029).
 */
class ExigeIaLigada
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        abort_unless($usuario instanceof User && $usuario->ia_ligada, 404);

        return $next($request);
    }
}
