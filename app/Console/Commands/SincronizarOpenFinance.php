<?php

namespace App\Console\Commands;

use App\Bancos\AbreOBancoPeloTerminal;
use App\Bancos\BancoDoUsuario;
use App\Enums\StatusImportacao;
use App\Importacao\Importador;
use App\Models\ChavesDoPluggy;
use App\Models\Conta;
use App\Models\User;
use App\OpenFinance\ContaDoPluggy;
use App\OpenFinance\FalhaNoPluggy;
use App\OpenFinance\Pluggy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Traz os lançamentos do Open Finance para o app, conta por conta, pela mesma importação do OFX.
 *
 * Sem prévia: o que a prévia decide num arquivo (nova, já existe, parecida com um manual) aqui é
 * decidido pelo padrão da confirmação, e cada sincronização vira uma importação que se desfaz na
 * tela de Importações.
 *
 * Cada pessoa lê com as chaves dela e grava no banco dela (docs/decisoes/0029). Com --todos, passa
 * por todas as que configuraram o Open Finance: é o que o agendador roda uma vez por dia.
 */
class SincronizarOpenFinance extends Command
{
    use AbreOBancoPeloTerminal;

    /** O nome que a importação ganha na lista. Também marca de onde ela veio. */
    public const string ORIGEM = 'Open Finance (Pluggy)';

    protected $signature = 'openfinance:sincronizar
        {--usuario= : E-mail de quem recebe os lançamentos (obrigatório com mais de uma pessoa no app)}
        {--todos : Todas as pessoas com o Open Finance configurado, uma de cada vez}
        {--desde= : Na primeira sincronização de cada conta, buscar a partir desta data (AAAA-MM-DD)}';

    protected $description = 'Traz os lançamentos das contas e dos cartões conectados no Meu Pluggy (Open Finance)';

    public function handle(Importador $importador, BancoDoUsuario $banco): int
    {
        $opcao = $this->option('desde');
        $desde = is_string($opcao) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $opcao, $partes) && checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])
            ? CarbonImmutable::create((int) $partes[1], (int) $partes[2], (int) $partes[3])
            : null;
        if ($opcao !== null && $desde === null) {
            $this->error('Use --desde no formato AAAA-MM-DD, por exemplo --desde=2026-09-01.');

            return self::FAILURE;
        }

        if ($this->option('todos')) {
            return $this->todos($importador, $banco, $desde);
        }

        $usuario = $this->abrirBancoDoUsuario($banco);

        if ($usuario === null) {
            return self::FAILURE;
        }

        $chaves = ChavesDoPluggy::query()->first();

        if ($chaves === null) {
            $this->error("O Open Finance de {$usuario->email} não está configurado: rode php artisan openfinance:configurar --usuario={$usuario->email}");

            return self::FAILURE;
        }

        if (! $this->pessoa(new Pluggy($chaves), $importador, $desde)) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->line('Cada conta sincronizada aparece em Importações, no app, e dá para desfazer por lá.');

        return self::SUCCESS;
    }

    /**
     * Uma pessoa por vez, cada uma com o banco e as chaves dela. A falha de uma não impede as
     * outras, mas o comando termina com erro, para o agendador registrar.
     */
    private function todos(Importador $importador, BancoDoUsuario $banco, ?CarbonImmutable $desde): int
    {
        if (filled($this->option('usuario'))) {
            $this->error('Use --usuario ou --todos, não os dois.');

            return self::FAILURE;
        }

        $falhou = false;

        foreach (User::query()->orderBy('id')->get() as $usuario) {
            $banco->abrir($usuario);
            $chaves = ChavesDoPluggy::query()->first();

            if ($chaves === null) {
                $this->line("{$usuario->email}: sem Open Finance configurado, ficou de fora.");

                continue;
            }

            $this->info($usuario->email);
            $falhou = ! $this->pessoa(new Pluggy($chaves), $importador, $desde) || $falhou;
        }

        return $falhou ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Todas as contas da pessoa cujo banco está aberto, com as chaves dela.
     */
    private function pessoa(Pluggy $pluggy, Importador $importador, ?CarbonImmutable $desde): bool
    {
        // Cada conexão é um banco: os cofrinhos dele vão para a primeira conta (não cartão) vinculada.
        $itensComCofrinhos = [];

        try {
            foreach ($pluggy->contas() as $daApi) {
                $conta = Conta::query()->where('pluggy_conta_id', $daApi->id)->first() ?? $this->vincular($daApi);

                if ($conta?->arquivada) {
                    $this->line("{$conta->nome}: arquivada, ficou de fora.");
                } elseif ($conta !== null) {
                    $this->sincronizar($pluggy, $importador, $daApi, $conta, $desde);

                    if (! $daApi->cartao && $daApi->item !== null && ! in_array($daApi->item, $itensComCofrinhos, true)) {
                        $itensComCofrinhos[] = $daApi->item;
                        $this->cofrinhos($pluggy, $daApi, $conta);
                    }
                }
            }
        } catch (FalhaNoPluggy $erro) {
            $this->error($erro->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Da segunda vez em diante, busca a partir de alguns dias antes do fim da última: lançamento
     * que chega atrasado ainda entra, e o repetido a deduplicação reconhece.
     *
     * @throws FalhaNoPluggy
     */
    private function sincronizar(Pluggy $pluggy, Importador $importador, ContaDoPluggy $daApi, Conta $conta, ?CarbonImmutable $desde): void
    {
        $hoje = CarbonImmutable::today();
        $ultima = $conta->importacoes()
            ->where('status', StatusImportacao::Concluida)
            ->where('arquivo', self::ORIGEM)
            ->max('fim');

        $de = match (true) {
            is_string($ultima) => CarbonImmutable::parse($ultima)->startOfDay()->subDays(config()->integer('openfinance.margem_em_dias')),
            $desde !== null => $desde,
            default => $hoje->subDays(config()->integer('openfinance.dias_na_primeira_vez')),
        };

        $extrato = $pluggy->extrato($daApi, $de, $hoje);

        if ($extrato->transacoes === []) {
            $this->line("{$conta->nome}: nenhum lançamento de {$de->format('d/m/Y')} até hoje.");

            return;
        }

        $importacao = $importador->preparar($conta, self::ORIGEM, $extrato);
        $importador->confirmar($importacao, []);
        $importacao->refresh();

        $this->line(sprintf(
            '%s: %d novo(s), %d vinculado(s) a lançamento manual, %d já estava(m) no app.',
            $conta->nome, $importacao->importados, $importacao->vinculados, $importacao->ja_existiam,
        ));
    }

    /**
     * O que está guardado nos cofrinhos do banco. Fica ao lado do saldo, não dentro dele. Se o
     * banco não informar, a sincronização dos lançamentos não para por isso.
     */
    private function cofrinhos(Pluggy $pluggy, ContaDoPluggy $daApi, Conta $conta): void
    {
        try {
            $total = $pluggy->cofrinhos($daApi);
        } catch (FalhaNoPluggy $erro) {
            $this->warn("{$conta->nome}: os cofrinhos ficaram como estavam. {$erro->getMessage()}");

            return;
        }

        $conta->forceFill(['cofrinhos' => $total, 'cofrinhos_em' => now()])->save();
        $this->line(sprintf('%s: R$ %s nos cofrinhos.', $conta->nome, number_format($total / 100, 2, ',', '.')));
    }

    /**
     * Conta do Open Finance que ainda não alimenta nenhuma conta do app: a pessoa escolhe qual é,
     * uma vez só. A conta do app é criada na tela, com o saldo inicial que ela conhece.
     */
    private function vincular(ContaDoPluggy $daApi): ?Conta
    {
        $livres = Conta::query()->where('arquivada', false)->whereNull('pluggy_conta_id')->orderBy('nome')->get();

        if ($livres->isEmpty()) {
            $this->warn("{$daApi->descricao()}: nenhuma conta do app livre para vincular. Crie a conta no app (Contas → Nova conta) e rode de novo.");

            return null;
        }

        if (! $this->input->isInteractive()) {
            $this->warn("{$daApi->descricao()}: sem conta do app vinculada. Rode o comando no terminal para escolher.");

            return null;
        }

        $pular = 'Pular por agora';
        $opcoes = [...$livres->map(fn (Conta $conta) => "#{$conta->id} {$conta->nome} ({$conta->tipo->rotulo()})")->all(), $pular];
        $escolha = $this->choice("{$daApi->descricao()} é qual conta do app?", $opcoes, count($opcoes) - 1);
        $conta = $livres->values()->get((int) array_search($escolha, $opcoes, true));

        if ($escolha === $pular || $conta === null) {
            return null;
        }

        $conta->forceFill(['pluggy_conta_id' => $daApi->id])->save();
        $this->info("{$daApi->descricao()} vinculado a {$conta->nome}.");

        return $conta;
    }
}
