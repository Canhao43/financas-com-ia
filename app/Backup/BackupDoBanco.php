<?php

namespace App\Backup;

use App\Bancos\BancoDoUsuario;
use App\Models\Backup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PDO;
use PDOException;
use PharData;
use Throwable;

/**
 * Copia os bancos (o central e o de cada pessoa), confere cada cópia, junta tudo num arquivo,
 * cifra e manda para fora do servidor. Cada etapa só roda se a anterior deu certo, e toda
 * tentativa fica registrada em `backups`.
 */
class BackupDoBanco
{
    /** O nome do banco central dentro do pacote. O de cada pessoa vai com o nome que tem na pasta. */
    public const string CENTRAL = 'central.sqlite';

    public function __construct(private readonly BancoDoUsuario $banco) {}

    public function criar(): Backup
    {
        $pasta = config()->string('backup.pasta');
        $nome = 'financas-'.now()->format('Y-m-d-His');
        $copias = "{$pasta}/{$nome}";
        $pacote = "{$copias}.tar";
        $cifrada = "{$pacote}.age";

        try {
            [$chave, $destino] = $this->configuracao();
            File::ensureDirectoryExists($copias);

            foreach ($this->copiar($copias) as $copia) {
                $this->conferir($copia);
            }

            $this->empacotar($copias, $pacote);
            $this->cifrar($pacote, $cifrada, $chave);
            $this->enviar($cifrada, $destino);
        } catch (Throwable $erro) {
            report($erro);

            return Backup::query()->create([
                'arquivo' => basename($cifrada),
                'sucesso' => false,
                'erro' => $erro->getMessage(),
            ]);
        } finally {
            // As cópias sem cifra são os bancos inteiros legíveis: não podem sobrar no disco.
            File::deleteDirectory($copias);
            File::delete($pacote);
        }

        // Só depois de um envio que deu certo: backup quebrado nunca apaga os bons.
        $this->apagarAntigas($pasta);

        return Backup::query()->create([
            'arquivo' => basename($cifrada),
            'sucesso' => true,
            'tamanho' => File::size($cifrada),
        ]);
    }

    /**
     * Prova de que a cópia é um banco do app inteiro, e não um arquivo vazio ou corrompido.
     */
    public function conferir(string $copia): void
    {
        $nome = basename($copia);

        if (! is_file($copia) || filesize($copia) === 0) {
            throw new BackupFalhou("A cópia do banco saiu vazia: {$nome}.");
        }

        try {
            $banco = new PDO("sqlite:{$copia}", options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $integridade = $this->primeiroValor($banco, 'pragma integrity_check');
            $migracoes = $this->primeiroValor($banco, 'select count(*) from migrations');
        } catch (PDOException $erro) {
            throw new BackupFalhou("A cópia {$nome} não abre ou não é o banco do app: {$erro->getMessage()}", previous: $erro);
        } finally {
            // Arquivo aberto não pode ser apagado no Windows, e a cópia é apagada logo depois.
            $banco = null;
        }

        if ($integridade !== 'ok') {
            throw new BackupFalhou("A cópia {$nome} não passou na conferência de integridade: {$integridade}");
        }

        if ((int) $migracoes === 0) {
            throw new BackupFalhou("A cópia {$nome} não tem as tabelas do app.");
        }
    }

    private function primeiroValor(PDO $banco, string $sql): mixed
    {
        $consulta = $banco->query($sql);

        return $consulta === false ? null : $consulta->fetchColumn();
    }

    /**
     * @return array{string, string}
     */
    private function configuracao(): array
    {
        $chave = config('backup.chave_publica');
        $destino = config('backup.destino');

        if (! is_string($chave) || $chave === '') {
            throw new BackupFalhou('Falta a chave pública do age em BACKUP_CHAVE_PUBLICA.');
        }

        if (! is_string($destino) || $destino === '') {
            throw new BackupFalhou('Falta o destino do rclone em BACKUP_DESTINO.');
        }

        if (DB::connection('central')->getDriverName() !== 'sqlite') {
            throw new BackupFalhou('O backup só sabe copiar banco SQLite.');
        }

        return [$chave, $destino];
    }

    /**
     * VACUUM INTO grava uma cópia consistente sem parar o site: copiar o arquivo no meio de uma
     * escrita pode levar um banco pela metade.
     *
     * @return list<string> as cópias, a do central primeiro
     */
    private function copiar(string $copias): array
    {
        $central = "{$copias}/".self::CENTRAL;
        DB::connection('central')->statement('VACUUM INTO ?', [$central]);
        $feitas = [$central];

        foreach (User::query()->orderBy('id')->get() as $usuario) {
            $this->banco->abrir($usuario);
            $copia = "{$copias}/".$this->banco->arquivo($usuario);
            DB::connection('dados')->statement('VACUUM INTO ?', [$copia]);
            $feitas[] = $copia;
        }

        return $feitas;
    }

    /**
     * Um arquivo só para cifrar e enviar: volta com um "tar -x", que todo sistema tem.
     */
    private function empacotar(string $copias, string $pacote): void
    {
        $tar = new PharData($pacote);
        $tar->buildFromDirectory($copias);
        // Arquivo aberto não pode ser apagado no Windows, e o pacote é apagado logo depois.
        unset($tar);
    }

    private function cifrar(string $pacote, string $cifrada, string $chave): void
    {
        $resultado = Process::timeout(120)
            ->run(['age', '--encrypt', '--recipient', $chave, '--output', $cifrada, $pacote]);

        if ($resultado->failed()) {
            File::delete($cifrada);

            throw new BackupFalhou('O age não cifrou o backup: '.trim($resultado->errorOutput()));
        }
    }

    private function enviar(string $cifrada, string $destino): void
    {
        $resultado = Process::timeout(600)
            ->run(['rclone', 'copyto', $cifrada, rtrim($destino, '/').'/'.basename($cifrada)]);

        if ($resultado->failed()) {
            throw new BackupFalhou('O rclone não enviou o backup: '.trim($resultado->errorOutput()));
        }
    }

    private function apagarAntigas(string $pasta): void
    {
        // O nome leva data e hora, então a ordem alfabética é a cronológica.
        collect(File::glob("{$pasta}/financas-*.tar.age"))
            ->sortDesc()
            ->slice(config()->integer('backup.manter_no_servidor'))
            ->each(fn (string $antiga) => File::delete($antiga));
    }
}
