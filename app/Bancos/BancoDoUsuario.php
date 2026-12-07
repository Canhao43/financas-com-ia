<?php

namespace App\Bancos;

use App\Models\User;
use Database\Seeders\CategoriaPadraoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Cada pessoa tem o próprio arquivo de banco, e a conexão "dados" (a padrão) aponta para o de
 * quem entrou. O isolamento não depende de cada consulta lembrar de filtrar: o dado da outra
 * pessoa não está no arquivo aberto (docs/decisoes/0028).
 */
class BancoDoUsuario
{
    /**
     * As tabelas do banco central. Nenhuma delas existe no banco de uma pessoa, e nenhuma
     * tabela de dado financeiro existe no central (DoisUsuariosTest confere os dois lados).
     */
    public const array TABELAS_CENTRAIS = [
        'users', 'password_reset_tokens', 'sessions', 'passkeys',
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'backups',
    ];

    public function caminho(User $usuario): string
    {
        $pasta = config()->string('database.pasta_dos_usuarios');

        // Nos testes, todo mundo usa o banco em memória (os de mais de uma pessoa apontam uma pasta).
        return $pasta === ':memory:' ? ':memory:' : "{$pasta}/{$this->arquivo($usuario)}";
    }

    public function arquivo(User $usuario): string
    {
        return "usuario-{$usuario->id}.sqlite";
    }

    /**
     * Aponta a conexão "dados" para o banco da pessoa. O arquivo tem de existir: sem ele, a
     * consulta falha, em vez de nascer um banco vazio no lugar.
     */
    public function abrir(User $usuario): void
    {
        $caminho = $this->caminho($usuario);

        if (config('database.connections.dados.database') === $caminho) {
            return;
        }

        config(['database.connections.dados.database' => $caminho]);
        DB::purge('dados');
    }

    /**
     * O banco de uma pessoa nova: o arquivo, as tabelas e as categorias de partida.
     */
    public function criar(User $usuario): void
    {
        $caminho = $this->caminho($usuario);

        if ($caminho !== ':memory:') {
            File::ensureDirectoryExists(dirname($caminho));
            File::put($caminho, '');
        }

        $this->abrir($usuario);
        $this->migrar();
        Artisan::call('db:seed', ['--class' => CategoriaPadraoSeeder::class, '--database' => 'dados', '--force' => true]);
    }

    /**
     * As migrations do dado financeiro no banco aberto. O caminho vai explícito: assim só entram
     * as da pasta principal, nunca as do central (database/migrations/central).
     */
    public function migrar(): void
    {
        Artisan::call('migrate', ['--database' => 'dados', '--path' => 'database/migrations', '--force' => true]);
    }
}
