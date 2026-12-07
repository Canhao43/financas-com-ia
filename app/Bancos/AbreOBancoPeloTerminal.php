<?php

namespace App\Bancos;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * No terminal não há login: o comando que mexe no dado financeiro diz de quem é o banco
 * (--usuario=e-mail). Com uma pessoa só cadastrada, ela é a escolhida.
 *
 * @mixin Command
 */
trait AbreOBancoPeloTerminal
{
    protected function abrirBancoDoUsuario(BancoDoUsuario $banco): ?User
    {
        $email = $this->option('usuario');
        $usuarios = User::query()->orderBy('id')->get();

        $usuario = is_string($email) && $email !== ''
            ? $usuarios->firstWhere('email', $email)
            : ($usuarios->count() === 1 ? $usuarios->first() : null);

        if ($usuario === null) {
            $this->error(match (true) {
                is_string($email) && $email !== '' => "Não existe usuário com o e-mail {$email}.",
                $usuarios->isEmpty() => 'Ainda não há usuário: crie com php artisan usuario:criar.',
                default => 'Há mais de uma pessoa no app: diga de quem é o banco com --usuario=e-mail.',
            });

            return null;
        }

        $banco->abrir($usuario);

        return $usuario;
    }
}
