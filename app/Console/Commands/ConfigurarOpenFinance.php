<?php

namespace App\Console\Commands;

use App\Bancos\AbreOBancoPeloTerminal;
use App\Bancos\BancoDoUsuario;
use App\Models\ChavesDoPluggy;
use Illuminate\Console\Command;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Guarda no banco da pessoa as chaves da Application dela no Pluggy e os Item IDs das conexões do
 * Meu Pluggy dela. Cada pessoa tem os próprios: o uso pessoal grátis do Pluggy é para ler as
 * próprias contas (docs/decisoes/0029). Rodar de novo troca o que mudou, como uma conexão nova.
 */
class ConfigurarOpenFinance extends Command
{
    use AbreOBancoPeloTerminal;

    protected $signature = 'openfinance:configurar
        {--usuario= : E-mail da pessoa (obrigatório com mais de uma pessoa no app)}';

    protected $description = 'Guarda as chaves do Pluggy e os Item IDs de uma pessoa, cifrados no banco dela';

    public function handle(BancoDoUsuario $banco): int
    {
        $usuario = $this->abrirBancoDoUsuario($banco);

        if ($usuario === null) {
            return self::FAILURE;
        }

        $atuais = ChavesDoPluggy::query()->first();

        $this->line("Open Finance de {$usuario->email}: as chaves vêm da Application dele em dashboard.pluggy.ai.");

        $clientId = text('Client ID', default: $atuais->client_id ?? '', required: true);
        $segredo = $atuais === null
            ? password('Client secret', required: true)
            : password('Client secret (em branco, fica o de antes)');
        $itens = text('Item IDs das conexões do Meu Pluggy, separados por vírgula',
            default: implode(',', $atuais->itens ?? []),
            required: true,
            validate: fn (string $valor) => self::itens($valor) === [] ? 'Informe ao menos um Item ID.' : null);

        $chaves = $atuais ?? new ChavesDoPluggy;
        $chaves->client_id = trim($clientId);
        if (trim($segredo) !== '') {
            $chaves->client_secret = trim($segredo);
        }
        $chaves->itens = self::itens($itens);
        $chaves->save();

        $this->info(sprintf('Open Finance de %s configurado, com %d conexão(ões). Para trazer os lançamentos: php artisan openfinance:sincronizar --usuario=%s',
            $usuario->email, count($chaves->itens), $usuario->email));

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private static function itens(string $texto): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', $texto)), fn (string $item) => $item !== '')));
    }
}
