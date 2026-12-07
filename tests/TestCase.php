<?php

namespace Tests;

use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * O RefreshDatabase põe numa transação, e desfaz no fim de cada teste, os dois bancos: o da
     * pessoa ("dados", o padrão) e o central (usuários, sessões, backups).
     *
     * @var array<int, string>
     */
    protected array $connectionsToTransact = ['dados', 'central'];

    /**
     * Nos testes, o banco da pessoa é o em memória (com DB_PASTA_DOS_USUARIOS=":memory:", no
     * phpunit.xml, todo mundo usa esse). Os testes de mais de uma pessoa usam Tests\BancosEmArquivo.
     *
     * O "migrate:fresh" do RefreshDatabase e do DatabaseMigrations só conhece a conexão padrão.
     * Nos testes, ele também refaz o central, do jeito que o "bancos:migrar" faz fora deles: as
     * migrations de lá, com a tabela migrations de lá.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $app['config']->set('database.connections.dados.database', ':memory:');

        $app->extend(FreshCommand::class, fn (FreshCommand $comando, Application $app) => new class($app->make('migrator')) extends FreshCommand
        {
            public function handle()
            {
                Schema::connection('central')->dropAllTables();
                $this->call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);

                return parent::handle();
            }
        });

        return $app;
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
