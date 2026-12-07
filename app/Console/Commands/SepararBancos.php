<?php

namespace App\Console\Commands;

use App\Bancos\BancoDoUsuario;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Roda uma vez, na passagem para um banco por pessoa: o banco antigo tinha tudo num arquivo só.
 * O dado financeiro vai para o banco da única pessoa que existia, e o central fica só com o que
 * é do app todo. Antes de mexer, guarda uma cópia inteira do arquivo antigo ao lado dele.
 */
class SepararBancos extends Command
{
    protected $signature = 'bancos:separar';

    protected $description = 'Uma vez só: separa o banco antigo (tudo num arquivo) em banco central e banco da pessoa';

    public function handle(BancoDoUsuario $banco): int
    {
        if (! Schema::connection('central')->hasTable('contas')) {
            $this->info('O banco central não tem dado financeiro: não há nada a separar.');

            return self::SUCCESS;
        }

        $usuarios = User::query()->get();

        if ($usuarios->count() !== 1) {
            $this->error("O banco antigo era de uma pessoa só, mas tem {$usuarios->count()} usuário(s). Nada foi mexido.");

            return self::FAILURE;
        }

        $usuario = $usuarios->sole();
        $destino = $banco->caminho($usuario);

        if (is_file($destino)) {
            $this->error("Já existe {$destino}. Nada foi mexido.");

            return self::FAILURE;
        }

        $antigo = config()->string('database.connections.central.database');
        $seguranca = "{$antigo}.antes-de-separar";
        $central = DB::connection('central');

        // VACUUM INTO: cópia consistente mesmo com o WAL. A primeira fica intocada, para voltar atrás.
        $central->statement('VACUUM INTO ?', [$seguranca]);
        $central->statement('VACUUM INTO ?', [$destino]);

        // O banco da pessoa nasce como cópia do antigo e perde o que é do central.
        $banco->abrir($usuario);
        $this->apagar('dados', BancoDoUsuario::TABELAS_CENTRAIS);
        DB::connection('dados')->table('migrations')->whereIn('migration', $this->migracoesDoCentral())->delete();
        DB::connection('dados')->statement('VACUUM');

        // O central perde o dado financeiro: fica só o que não é dele.
        $financeiras = collect(Schema::connection('central')->getTables())
            ->pluck('name')
            ->reject(fn (string $tabela): bool => in_array($tabela, [...BancoDoUsuario::TABELAS_CENTRAIS, 'migrations'], true)
                || str_starts_with($tabela, 'sqlite_'))
            ->values()
            ->all();
        $this->apagar('central', $financeiras);
        $central->table('migrations')->whereNotIn('migration', $this->migracoesDoCentral())->delete();
        $central->statement('VACUUM');

        $this->info("Separado: o dado financeiro de {$usuario->email} está em {$destino}.");
        $this->line("A cópia do banco antigo ficou em {$seguranca}. Confira o app e apague a cópia depois: ela tem tudo sem cifra.");

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $tabelas
     */
    private function apagar(string $conexao, array $tabelas): void
    {
        Schema::connection($conexao)->withoutForeignKeyConstraints(function () use ($conexao, $tabelas): void {
            foreach ($tabelas as $tabela) {
                Schema::connection($conexao)->dropIfExists($tabela);
            }
        });
    }

    /**
     * @return array<int, string>
     */
    private function migracoesDoCentral(): array
    {
        return collect(File::files(database_path('migrations/central')))
            ->map(fn ($arquivo): string => $arquivo->getFilenameWithoutExtension())
            ->all();
    }
}
