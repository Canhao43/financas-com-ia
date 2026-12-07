<?php

namespace App\Http\Middleware;

use App\Bancos\BancoDoUsuario;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abre o banco de quem está logado. Roda antes de a rota buscar o lançamento, a conta ou a
 * pessoa do endereço (SubstituteBindings): assim o "/lancamentos/7" de uma pessoa nunca acha
 * o lançamento 7 da outra, porque ele não está no banco aberto.
 */
class AbreOBancoDoUsuario
{
    public function __construct(private BancoDoUsuario $banco) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario instanceof User) {
            $this->banco->abrir($usuario);
        }

        return $next($request);
    }
}
