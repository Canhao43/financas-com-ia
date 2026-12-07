<?php

namespace App\Console\Commands;

use App\Bancos\BancoDoUsuario;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * O app não tem cadastro público: cada pessoa nasce por aqui, no terminal do servidor, e não por
 * um formulário que qualquer um na internet alcança. Junto com ela nasce o banco dela, separado
 * do das outras (docs/decisoes/0028).
 */
class CriarUsuario extends Command
{
    protected $signature = 'usuario:criar';

    protected $description = 'Cria uma pessoa no app, com o banco dela (não existe cadastro público)';

    public function handle(BancoDoUsuario $banco): int
    {
        $nome = text('Nome', required: true);
        $email = text('E-mail', required: true, validate: fn (string $valor) => $this->erro('email', $valor, ['email', 'unique:central.users,email']));
        $senha = password('Senha (mínimo de 12 caracteres, com letras e números)', required: true,
            validate: fn (string $valor) => $this->erro('senha', $valor, [Password::min(12)->letters()->numbers()]));

        $usuario = User::query()->forceCreate([
            'name' => $nome,
            'email' => $email,
            'password' => $senha,
            // Não há fluxo de verificação de e-mail: quem cria o usuário é o dono do servidor.
            'email_verified_at' => now(),
        ]);

        $banco->criar($usuario);

        $this->info("Usuário {$email} criado, com o banco dele. Ative a autenticação em dois fatores no primeiro acesso.");
        $this->line("A IA (assistente e análise do mês) começa desligada para ele. Para ligar: php artisan usuario:ia {$email} ligada");

        return self::SUCCESS;
    }

    /**
     * @param  array<int, mixed>  $regras
     */
    private function erro(string $campo, string $valor, array $regras): ?string
    {
        return Validator::make([$campo => $valor], [$campo => $regras])->errors()->first($campo) ?: null;
    }
}
