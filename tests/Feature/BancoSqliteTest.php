<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Os testes rodam com o banco em memória, que ignora o modo WAL. Aqui o banco é um arquivo,
 * como em produção: o central e o de cada pessoa.
 */
class BancoSqliteTest extends TestCase
{
    private string $arquivo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arquivo = storage_path('framework/testing/banco-'.uniqid().'.sqlite');
        File::ensureDirectoryExists(dirname($this->arquivo));
        touch($this->arquivo);
    }

    protected function tearDown(): void
    {
        DB::purge('arquivo');
        File::delete([$this->arquivo, "{$this->arquivo}-wal", "{$this->arquivo}-shm"]);

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function conexoes(): array
    {
        return ['central' => ['central'], 'dados de uma pessoa' => ['dados']];
    }

    #[DataProvider('conexoes')]
    public function test_o_banco_em_arquivo_abre_em_wal_e_espera_quando_esta_ocupado(string $conexao): void
    {
        config(['database.connections.arquivo' => [
            ...config("database.connections.{$conexao}"),
            'database' => $this->arquivo,
        ]]);

        $banco = DB::connection('arquivo');

        $this->assertSame('wal', $banco->selectOne('pragma journal_mode')->journal_mode);
        $this->assertSame(5000, $banco->selectOne('pragma busy_timeout')->timeout);
    }
}
