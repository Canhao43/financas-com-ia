<?php

namespace Tests;

use App\Bancos\BancoDoUsuario;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Para os testes de mais de uma pessoa: cada uma ganha o próprio arquivo de banco numa pasta
 * temporária, como no servidor. Nos outros testes, todo mundo divide o banco em memória.
 */
trait BancosEmArquivo
{
    protected string $pastaDosBancos;

    protected function setUpBancosEmArquivo(): void
    {
        // O RefreshDatabase abriu uma transação no banco em memória, e a conexão "dados" vai
        // trocar de arquivo: a transação ficaria aberta para o teste seguinte.
        DB::connection('dados')->rollBack();

        $this->pastaDosBancos = storage_path('framework/testing/bancos-'.uniqid());
        config([
            'database.pasta_dos_usuarios' => $this->pastaDosBancos,
            // O arquivo some no fim do teste: esperar o disco confirmar cada escrita só atrasa.
            'database.connections.dados.synchronous' => 'off',
        ]);
    }

    protected function tearDownBancosEmArquivo(): void
    {
        // Arquivo aberto não pode ser apagado no Windows (e há teste que põe o central na pasta).
        DB::purge('dados');
        DB::purge('central');
        File::deleteDirectory($this->pastaDosBancos);
    }

    /**
     * Uma pessoa como o "usuario:criar" faz: no central, e com o banco dela.
     *
     * @param  array<string, mixed>  $atributos
     */
    protected function pessoaComBanco(array $atributos = []): User
    {
        $usuario = User::factory()->create($atributos);
        app(BancoDoUsuario::class)->criar($usuario);

        return $usuario;
    }

    /**
     * Para montar o cenário ou conferir o resultado direto no banco de uma pessoa.
     *
     * @template T
     *
     * @param  callable(): T  $fazer
     * @return T
     */
    protected function noBancoDe(User $usuario, callable $fazer): mixed
    {
        app(BancoDoUsuario::class)->abrir($usuario);

        return $fazer();
    }
}
