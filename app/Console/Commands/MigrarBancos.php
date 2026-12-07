<?php

namespace App\Console\Commands;

use App\Bancos\BancoDoUsuario;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * O "migrate" do app: o banco central e o de cada pessoa. O "migrate" sozinho não serve, porque
 * só conhece um banco por vez.
 */
class MigrarBancos extends Command
{
    protected $signature = 'bancos:migrar';

    protected $description = 'Aplica as migrations no banco central e no banco de cada pessoa';

    public function handle(BancoDoUsuario $banco): int
    {
        // Sem esta trava, o banco da pessoa nasceria vazio, e o dado dela ficaria no central. Na
        // primeira subida o central ainda não existe: o migrate cria.
        if (is_file(config()->string('database.connections.central.database')) && Schema::connection('central')->hasTable('contas')) {
            $this->error('O banco ainda é o de antes de um banco por pessoa, com tudo num arquivo só. Rode antes: php artisan bancos:separar');

            return self::FAILURE;
        }

        $this->components->info('Banco central');
        $this->call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);

        foreach (User::query()->orderBy('id')->get() as $usuario) {
            $caminho = $banco->caminho($usuario);

            // Arquivo que sumiu é dado que sumiu: criar um vazio no lugar esconderia isso.
            if ($caminho !== ':memory:' && ! is_file($caminho)) {
                $this->error("O banco de {$usuario->email} não está em {$caminho}. Restaure do backup (docs/deploy.md).");

                return self::FAILURE;
            }

            $this->components->info("Banco de {$usuario->email}");
            $banco->abrir($usuario);
            $this->call('migrate', ['--database' => 'dados', '--path' => 'database/migrations', '--force' => true]);
        }

        return self::SUCCESS;
    }
}
