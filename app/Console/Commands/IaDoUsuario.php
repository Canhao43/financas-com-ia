<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Liga ou desliga, por pessoa, o que manda o dado dela para o Claude ou o Gemini: o assistente e
 * a análise do mês. Fica no terminal do servidor, como o cadastro: quem decide é quem cuida do app
 * (docs/decisoes/0029).
 */
class IaDoUsuario extends Command
{
    protected $signature = 'usuario:ia
        {email : E-mail da pessoa}
        {estado? : ligada ou desligada (sem ele, só mostra como está)}';

    protected $description = 'Liga ou desliga a IA (assistente e análise do mês) de uma pessoa';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $usuario = User::query()->where('email', $email)->first();

        if ($usuario === null) {
            $this->error("Não existe usuário com o e-mail {$email}.");

            return self::FAILURE;
        }

        $estado = $this->argument('estado');

        if ($estado !== null && ! in_array($estado, ['ligada', 'desligada'], true)) {
            $this->error('Use ligada ou desligada, por exemplo: php artisan usuario:ia '.$email.' desligada');

            return self::FAILURE;
        }

        if ($estado !== null) {
            $usuario->forceFill(['ia_ligada' => $estado === 'ligada'])->save();
        }

        $this->info($usuario->ia_ligada
            ? "A IA de {$email} está ligada: o assistente e a análise do mês mandam os dados dela para o provedor do .env."
            : "A IA de {$email} está desligada: nada dos dados dela vai para o Claude ou o Gemini.");

        return self::SUCCESS;
    }
}
