<?php

namespace App\OpenFinance;

use App\Ofx\Extrato;
use App\Ofx\TransacaoOfx;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Lê contas e lançamentos do Open Finance pela API do Pluggy, a partir das conexões que a pessoa
 * fez no Meu Pluggy (grátis para uso pessoal, atualizadas por ele a cada 24 horas). Só lê.
 *
 * O que sai daqui é um Extrato, o mesmo que o leitor de OFX produz: importação, deduplicação,
 * regras de categoria e desfazer são os mesmos para as duas origens.
 */
final class Pluggy
{
    /** Vale 2 horas; um comando inteiro usa a mesma. */
    private ?string $chave = null;

    public function configurado(): bool
    {
        return filled(config('openfinance.client_id'))
            && filled(config('openfinance.client_secret'))
            && config('openfinance.itens') !== [];
    }

    /**
     * As contas e os cartões de todas as conexões do .env.
     *
     * @return list<ContaDoPluggy>
     *
     * @throws FalhaNoPluggy
     */
    public function contas(): array
    {
        $contas = [];

        foreach (config()->array('openfinance.itens') as $item) {
            $resposta = $this->get('/accounts', ['itemId' => $item], "a conexão {$item} (confira PLUGGY_ITEMS no .env)");

            foreach ($this->lista($resposta['results'] ?? null) as $conta) {
                $contas[] = ContaDoPluggy::daApi($conta);
            }
        }

        return $contas;
    }

    /**
     * Os lançamentos de uma conta no período, com o sinal do app: saída negativa, entrada positiva.
     * Só os já lançados (POSTED): o pendente ainda pode mudar de valor ou sumir.
     *
     * @throws FalhaNoPluggy
     */
    public function extrato(ContaDoPluggy $conta, CarbonImmutable $de, CarbonImmutable $ate): Extrato
    {
        $transacoes = [];
        $cursor = null;
        $paginas = 0;

        do {
            $resposta = $this->get('/v2/transactions', array_filter([
                'accountId' => $conta->id,
                'dateFrom' => $de->toDateString(),
                'dateTo' => $ate->toDateString(),
                'after' => $cursor,
            ]), "os lançamentos de {$conta->descricao()}");

            foreach ($this->lista($resposta['results'] ?? null) as $transacao) {
                if (($transacao['status'] ?? 'POSTED') === 'POSTED') {
                    $transacoes[] = $this->transacao($transacao, $conta);
                }
            }

            $cursor = is_string($resposta['next'] ?? null) && $resposta['next'] !== '' ? $resposta['next'] : null;
            // Teto de páginas (500 lançamentos cada): um cursor que não acaba não vira laço infinito.
        } while ($cursor !== null && ++$paginas < 100);

        usort($transacoes, fn (TransacaoOfx $a, TransacaoOfx $b) => $a->data <=> $b->data);

        return new Extrato(
            transacoes: $transacoes,
            finalDaConta: $conta->final,
            inicio: $de,
            fim: $ate,
            saldo: $conta->saldo,
            saldoEm: $conta->saldo === null ? null : CarbonImmutable::today(),
        );
    }

    /**
     * A API manda o valor como número JSON, que o PHP já lê como float. Arredondar para centavos
     * logo na entrada é exato para qualquer valor de duas casas, e daqui em diante é só inteiro.
     */
    public static function centavos(mixed $valor): int
    {
        return (int) round((float) (is_numeric($valor) ? $valor : 0) * 100);
    }

    /**
     * @param  array<mixed>  $transacao
     */
    private function transacao(array $transacao, ContaDoPluggy $conta): TransacaoOfx
    {
        // Compra no exterior: "amount" vem na moeda da compra; o que pesa na conta é o convertido.
        $valor = self::centavos($transacao['amountInAccountCurrency'] ?? $transacao['amount'] ?? 0);

        // O tipo diz a direção nos dois casos. Pelo sinal não dá: no cartão, compra vem positiva
        // (aumenta a fatura) e pagamento negativo, o contrário da conta corrente. Sem o tipo, fica
        // a regra do sinal de cada um.
        $saida = match ($transacao['type'] ?? null) {
            'DEBIT' => true,
            'CREDIT' => false,
            default => $conta->cartao ? $valor > 0 : $valor < 0,
        };
        $centavos = abs($valor);

        $descricao = '';
        foreach (['description', 'descriptionRaw'] as $campo) {
            if (is_string($transacao[$campo] ?? null) && trim($transacao[$campo]) !== '') {
                $descricao = trim($transacao[$campo]);
                break;
            }
        }

        return new TransacaoOfx(
            data: $this->data(is_string($transacao['date'] ?? null) ? $transacao['date'] : ''),
            valor: $saida ? -$centavos : $centavos,
            descricao: mb_substr($descricao !== '' ? $descricao : 'Sem descrição', 0, 255),
            fitid: is_scalar($transacao['id'] ?? null) ? (string) $transacao['id'] : null,
        );
    }

    /**
     * A data vem em UTC. Meia-noite em ponto quer dizer "só o dia" (o banco não informou a
     * hora): convertida para São Paulo, viraria o dia anterior. Com hora de verdade, converte —
     * a compra das 22h de São Paulo já é o dia seguinte em UTC.
     */
    private function data(string $iso): CarbonImmutable
    {
        try {
            $utc = CarbonImmutable::parse($iso, 'UTC');
        } catch (\Throwable) {
            throw new FalhaNoPluggy("O Pluggy mandou uma data que não dá para ler: \"{$iso}\".");
        }

        $dia = $utc->format('H:i:s.u') === '00:00:00.000000' ? $utc : $utc->setTimezone(config()->string('app.timezone'));

        return CarbonImmutable::create($dia->year, $dia->month, $dia->day) ?? throw new FalhaNoPluggy("Data inválida: \"{$iso}\".");
    }

    /**
     * @param  array<string, scalar>  $consulta
     * @return array<mixed>
     *
     * @throws FalhaNoPluggy
     */
    private function get(string $caminho, array $consulta, string $oQue): array
    {
        $resposta = $this->enviar(fn (PendingRequest $http) => $http->withHeaders(['X-API-KEY' => $this->chave()])->get($caminho, $consulta), $oQue);

        return is_array($resposta->json()) ? $resposta->json() : throw new FalhaNoPluggy("O Pluggy devolveu uma resposta que não é JSON ao buscar {$oQue}.");
    }

    /**
     * @throws FalhaNoPluggy
     */
    private function chave(): string
    {
        if ($this->chave !== null) {
            return $this->chave;
        }

        $resposta = $this->enviar(fn (PendingRequest $http) => $http->post('/auth', [
            'clientId' => config()->string('openfinance.client_id'),
            'clientSecret' => config()->string('openfinance.client_secret'),
        ]), 'a chave de acesso');

        $chave = $resposta->json('apiKey');

        return $this->chave = is_string($chave) && $chave !== '' ? $chave : throw new FalhaNoPluggy('O Pluggy não devolveu a chave de acesso.');
    }

    /**
     * @param  callable(PendingRequest): Response  $pedido
     *
     * @throws FalhaNoPluggy
     */
    private function enviar(callable $pedido, string $oQue): Response
    {
        $http = Http::baseUrl(config()->string('openfinance.url'))
            ->acceptJson()
            ->timeout(config()->integer('openfinance.timeout'))
            // Rede instável e erro do lado deles valem uma nova tentativa; o resto não muda tentando de novo.
            ->retry([500, 2000], when: fn (\Throwable $erro) => $erro instanceof ConnectionException
                || ($erro instanceof RequestException && $erro->response->serverError()), throw: false);

        try {
            return $pedido($http)->throw();
        } catch (ConnectionException $erro) {
            throw new FalhaNoPluggy('Sem conexão com o Pluggy. Confira a internet e tente de novo.', previous: $erro);
        } catch (RequestException $erro) {
            $status = $erro->response->status();

            throw new FalhaNoPluggy(match (true) {
                in_array($status, [401, 403], true) => 'O Pluggy recusou o acesso. Confira PLUGGY_CLIENT_ID e PLUGGY_CLIENT_SECRET no .env.',
                in_array($status, [400, 404], true) => "O Pluggy não achou {$oQue}.",
                $status === 429 => 'O limite de uso da API do Pluggy foi atingido. Tente de novo em um minuto.',
                default => "O Pluggy respondeu com erro {$status} ao buscar {$oQue}. Tente de novo mais tarde.",
            }, previous: $erro);
        }
    }

    /**
     * @return list<array<mixed>>
     */
    private function lista(mixed $itens): array
    {
        return is_array($itens) ? array_values(array_filter($itens, is_array(...))) : [];
    }
}
