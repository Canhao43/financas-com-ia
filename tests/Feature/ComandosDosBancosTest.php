<?php

namespace Tests\Feature;

use App\Bancos\BancoDoUsuario;
use App\Models\Conta;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\BancosEmArquivo;
use Tests\TestCase;

/**
 * Os comandos que cuidam dos arquivos de banco: o "bancos:migrar" (o migrate do app) e o
 * "bancos:separar" (uma vez só, na passagem do banco único para um banco por pessoa).
 *
 * DatabaseMigrations, e não RefreshDatabase: aqui o central também vira arquivo no meio do teste.
 */
class ComandosDosBancosTest extends TestCase
{
    use BancosEmArquivo, DatabaseMigrations;

    public function test_migrar_leva_as_tabelas_ao_banco_de_cada_pessoa(): void
    {
        $this->pessoaComBanco();
        $bia = User::factory()->create();
        // Um banco que ainda não recebeu as migrations, como o de quem existia antes de uma nova.
        File::put(app(BancoDoUsuario::class)->caminho($bia), '');

        $this->artisan('bancos:migrar')->assertSuccessful();

        $this->noBancoDe($bia, function (): void {
            $this->assertTrue(Schema::hasTable('contas'));
            $this->assertFalse(Schema::hasTable('users'));
        });
    }

    public function test_migrar_nao_cria_um_banco_vazio_no_lugar_do_que_sumiu(): void
    {
        $bia = User::factory()->create(['email' => 'bia@example.com']);

        $this->artisan('bancos:migrar')
            ->expectsOutputToContain('O banco de bia@example.com não está em')
            ->assertFailed();

        $this->assertFileDoesNotExist(app(BancoDoUsuario::class)->caminho($bia));
    }

    public function test_migrar_recusa_o_banco_de_antes_de_separar(): void
    {
        $this->bancoAntigo();

        $this->artisan('bancos:migrar')
            ->expectsOutputToContain('Rode antes: php artisan bancos:separar')
            ->assertFailed();

        $this->assertSame([], File::glob("{$this->pastaDosBancos}/usuario-*"));
    }

    /**
     * O banco como era antes de um banco por pessoa: tudo num arquivo, com um registro só das
     * migrations. Passa a ser o central do teste.
     */
    private function bancoAntigo(int $pessoas = 1): string
    {
        File::ensureDirectoryExists($this->pastaDosBancos);
        $antigo = "{$this->pastaDosBancos}/financas.sqlite";
        File::put($antigo, '');
        config(['database.connections.central.database' => $antigo, 'database.connections.central.synchronous' => 'off']);
        DB::purge('central');

        $this->artisan('migrate', ['--database' => 'central', '--path' => ['database/migrations', 'database/migrations/central'], '--force' => true])
            ->assertSuccessful();
        User::factory()->count($pessoas)->create();
        DB::connection('central')->table('contas')->insert(Conta::factory()->make(['nome' => 'Conta antiga'])->getAttributes());

        return $antigo;
    }

    /**
     * @return list<string>
     */
    private function migrations(string $pasta): array
    {
        return collect(File::files(base_path($pasta)))->map->getFilenameWithoutExtension()->sort()->values()->all();
    }

    public function test_separar_divide_o_banco_antigo_em_central_e_banco_da_pessoa(): void
    {
        $antigo = $this->bancoAntigo();

        $this->artisan('bancos:separar')
            ->expectsOutputToContain('Confira o app e apague a cópia depois')
            ->assertSuccessful();

        $caio = User::query()->sole();
        $this->assertFalse(Schema::connection('central')->hasTable('contas'));
        $this->assertSame(
            $this->migrations('database/migrations/central'),
            DB::connection('central')->table('migrations')->pluck('migration')->sort()->values()->all(),
        );

        $this->noBancoDe($caio, function (): void {
            $this->assertSame('Conta antiga', Conta::query()->value('nome'));
            $this->assertFalse(Schema::hasTable('users'));
            $this->assertFalse(Schema::hasTable('sessions'));
            $this->assertSame(
                $this->migrations('database/migrations'),
                DB::table('migrations')->pluck('migration')->sort()->values()->all(),
            );
        });

        // A cópia de antes fica inteira, para voltar atrás.
        $copia = new PDO("sqlite:{$antigo}.antes-de-separar");
        $this->assertSame('Conta antiga', $copia->query('select nome from contas')?->fetchColumn());
        $copia = null;

        // Rodar de novo não mexe em nada.
        $this->artisan('bancos:separar')
            ->expectsOutputToContain('não há nada a separar')
            ->assertSuccessful();
    }

    public function test_separar_nao_mexe_em_nada_se_o_banco_antigo_tem_mais_de_uma_pessoa(): void
    {
        $antigo = $this->bancoAntigo(pessoas: 2);

        $this->artisan('bancos:separar')
            ->expectsOutputToContain('tem 2 usuário(s). Nada foi mexido.')
            ->assertFailed();

        $this->assertTrue(Schema::connection('central')->hasTable('contas'));
        $this->assertFileDoesNotExist("{$antigo}.antes-de-separar");
        $this->assertSame([], File::glob("{$this->pastaDosBancos}/usuario-*"));
    }
}
