<?php

namespace App\OpenFinance;

use App\Models\ChavesDoPluggy;
use App\Ofx\Extrato;
use App\Ofx\TransacaoOfx;
use App\Support\Texto;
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
 *
 * Um por pessoa, com as chaves dela (docs/decisoes/0029): a chave de acesso guardada aqui nunca
 * serve para ler as conexões de outra.
 */
final class Pluggy
{
    /** Vale 2 horas; um comando inteiro usa a mesma. */
    private ?string $chave = null;

    public function __construct(private readonly ChavesDoPluggy $chaves) {}

    /**
     * As contas e os cartões de todas as conexões da pessoa.
     *
     * @return list<ContaDoPluggy>
     *
     * @throws FalhaNoPluggy
     */
    public function contas(): array
    {
        $contas = [];

        foreach ($this->chaves->itens as $item) {
            $resposta = $this->get('/accounts', ['itemId' => $item], "a conexão {$item} (confira os Item IDs com php artisan openfinance:configurar)");

            foreach ($this->lista($resposta['results'] ?? null) as $conta) {
                $contas[] = ContaDoPluggy::daApi($conta);
            }
        }

        return $contas;
    }

    /**
     * Quanto está guardado nos cofrinhos do banco da conta, em centavos: a soma dos investimentos
     * (CDB, RDB, caixinhas, fundo de reserva) que o banco informa pelo Open Finance. Cofrinho
     * resgatado continua na lista com saldo zero.
     *
     * Há banco (o PicPay) que leva dias para atualizar a posição dos investimentos, enquanto o
     * resgate já aparece na conta no dia seguinte. A posição vem com a data dela: o que entrou e
     * saiu dos cofrinhos pela conta depois desse dia é acertado aqui.
     *
     * @throws FalhaNoPluggy
     */
    public function cofrinhos(ContaDoPluggy $conta): int
    {
        $total = 0;
        $posicao = null;
        $pagina = 1;

        do {
            $resposta = $this->get('/investments', ['itemId' => (string) $conta->item, 'page' => $pagina], 'os cofrinhos');

            foreach ($this->lista($resposta['results'] ?? null) as $investimento) {
                $total += self::centavos($investimento['balance'] ?? 0);
                $dia = $this->diaOuNulo($this->texto($investimento, 'date'));
                $posicao = $dia !== null && ($posicao === null || $dia->gt($posicao)) ? $dia : $posicao;
            }

            $paginas = is_int($resposta['totalPages'] ?? null) ? $resposta['totalPages'] : 1;
        } while (++$pagina <= min($paginas, 20));

        if ($posicao !== null && $posicao->lt(CarbonImmutable::today())) {
            $total += $this->movimentosDosCofrinhos($conta, $posicao);
        }

        return max(0, $total);
    }

    /**
     * O que foi para os cofrinhos (aporte, saída da conta) menos o que voltou deles (resgate,
     * entrada na conta) depois do dia da posição. O movimento do próprio dia fica de fora: a
     * posição pode já contar com ele. O movimento é reconhecido pela categoria do Pluggy, o grupo
     * Investimentos (03...), porque a descrição muda de banco para banco. O rendimento pago na
     * conta, que não tira nada da aplicação, fica de fora.
     *
     * @throws FalhaNoPluggy
     */
    private function movimentosDosCofrinhos(ContaDoPluggy $conta, CarbonImmutable $posicao): int
    {
        $movimentos = 0;

        foreach ($this->transacoesDaApi($conta, $posicao->addDay(), CarbonImmutable::today()) as $transacao) {
            if (($transacao['status'] ?? 'POSTED') !== 'POSTED'
                || ! str_starts_with($this->texto($transacao, 'categoryId'), '03')
                || str_starts_with($this->texto($transacao, 'operationType'), 'RENDIMENTO')
                || ! $this->data($this->texto($transacao, 'date'))->gt($posicao)) {
                continue;
            }

            $movimentos += match ($transacao['type'] ?? null) {
                'DEBIT' => $this->valorEmCentavos($transacao),
                'CREDIT' => -$this->valorEmCentavos($transacao),
                default => 0,
            };
        }

        return $movimentos;
    }

    /**
     * Os lançamentos de uma conta no período, com o sinal do app: saída negativa, entrada positiva.
     * Na conta, só os já lançados (POSTED): o pendente ainda pode mudar de valor ou sumir. No
     * cartão, o pendente também entra: há banco (o Carrefour) que só marca como lançadas as duas
     * últimas faturas fechadas, e a fatura aberta inteira, que é o saldo do cartão, vem pendente.
     *
     * @throws FalhaNoPluggy
     */
    public function extrato(ContaDoPluggy $conta, CarbonImmutable $de, CarbonImmutable $ate): Extrato
    {
        $lidas = array_values(array_filter($this->transacoesDaApi($conta, $de, $ate), function (array $transacao) use ($conta) {
            $status = $transacao['status'] ?? 'POSTED';

            return $status === 'POSTED' || ($conta->cartao && $status === 'PENDING');
        }));

        if ($conta->cartao) {
            $lidas = $this->semParcelaRepetida($this->semPagamentoEmDobro($lidas));
        }

        $transacoes = array_map(fn (array $transacao) => $this->transacao($transacao, $conta), $lidas);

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
     * Todos os lançamentos da conta no período, como a API manda, seguindo as páginas.
     *
     * @return list<array<mixed>>
     *
     * @throws FalhaNoPluggy
     */
    private function transacoesDaApi(ContaDoPluggy $conta, CarbonImmutable $de, CarbonImmutable $ate): array
    {
        $lidas = [];
        $cursor = null;
        $paginas = 0;

        do {
            $resposta = $this->get('/v2/transactions', array_filter([
                'accountId' => $conta->id,
                'dateFrom' => $de->toDateString(),
                'dateTo' => $ate->toDateString(),
                'after' => $cursor,
            ]), "os lançamentos de {$conta->descricao()}");

            array_push($lidas, ...$this->lista($resposta['results'] ?? null));

            $cursor = $this->cursor($resposta['next'] ?? null);
            // Teto de páginas (500 lançamentos cada): um cursor que não acaba não vira laço infinito.
        } while ($cursor !== null && ++$paginas < 100);

        return $lidas;
    }

    /**
     * O "next" da API não é só o cursor: é a consulta da próxima página inteira, para colar no fim
     * do caminho ("?accountId=...&after=..."). Mandado de volta como "after", vira erro 400.
     */
    private function cursor(mixed $proxima): ?string
    {
        if (! is_string($proxima) || $proxima === '') {
            return null;
        }

        if (! str_contains($proxima, '=')) {
            return $proxima;
        }

        parse_str(ltrim((string) (parse_url($proxima, PHP_URL_QUERY) ?? $proxima), '?'), $consulta);

        return is_string($consulta['after'] ?? null) && $consulta['after'] !== '' ? $consulta['after'] : null;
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
        // Pagamento de fatura e desconto sempre abatem a fatura, mesmo quando o banco os manda como
        // DEBIT (o Carrefour manda o "PAGAMENTO PIX" e o "Desconto Exclusivo Cartão" assim; a fatura
        // só fecha com o desconto abatendo).
        $saida = match (true) {
            $conta->cartao && ($this->pagamento($transacao) || $this->desconto($transacao)) => false,
            ($transacao['type'] ?? null) === 'DEBIT' => true,
            ($transacao['type'] ?? null) === 'CREDIT' => false,
            default => $conta->cartao ? $valor > 0 : $valor < 0,
        };
        $centavos = abs($valor);
        $descricao = $this->descricao($transacao);

        return new TransacaoOfx(
            data: $this->data($this->texto($transacao, 'date')),
            valor: $saida ? -$centavos : $centavos,
            descricao: mb_substr($descricao !== '' ? $descricao : 'Sem descrição', 0, 255),
            fitid: is_scalar($transacao['id'] ?? null) ? (string) $transacao['id'] : null,
        );
    }

    /**
     * O Carrefour registra cada pagamento de fatura duas vezes: um DEBIT "PAGAMENTO PIX" (que já
     * existe enquanto pendente) e, quando a fatura fecha, um CREDIT "Pagamento recebido" de mesmo
     * valor. Contados os dois, o pagamento abateria a fatura em dobro. Fica o DEBIT, o que aparece
     * primeiro: assim a sincronização de antes e a de depois do fechamento contam o mesmo.
     *
     * @param  list<array<mixed>>  $transacoes
     * @return list<array<mixed>>
     */
    private function semPagamentoEmDobro(array $transacoes): array
    {
        $debitos = array_filter($transacoes, fn (array $t) => $this->pagamento($t) && ($t['type'] ?? null) === 'DEBIT');

        return array_values(array_filter($transacoes, function (array $t) use (&$debitos) {
            if (! $this->pagamento($t) || ($t['type'] ?? null) !== 'CREDIT') {
                return true;
            }

            foreach ($debitos as $i => $debito) {
                if ($this->valorEmCentavos($debito) === $this->valorEmCentavos($t)
                    && abs($this->data($this->texto($debito, 'date'))->diffInDays($this->data($this->texto($t, 'date')))) <= 5) {
                    unset($debitos[$i]); // um débito cobre um crédito só

                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * O Carrefour às vezes manda a mesma parcela duas vezes: uma no mês dela e outra, pendente para
     * sempre, com a data da compra (a compra de 3x vira 5 lançamentos, 3 deles no dia da compra).
     * Mesma compra, mesma parcela e mesmo valor é uma parcela só; fica a que está no mês dela.
     *
     * @param  list<array<mixed>>  $transacoes
     * @return list<array<mixed>>
     */
    private function semParcelaRepetida(array $transacoes): array
    {
        $chaves = [];    // índice => parcela (só das parceladas)
        $escolhida = []; // parcela => índice da transação que fica

        foreach ($transacoes as $i => $t) {
            $meta = is_array($t['creditCardMetadata'] ?? null) ? $t['creditCardMetadata'] : [];
            $parcela = (int) ($meta['installmentNumber'] ?? 0);
            $total = (int) ($meta['totalInstallments'] ?? 0);
            $compra = is_string($meta['purchaseDate'] ?? null) ? substr($meta['purchaseDate'], 0, 10) : '';

            if ($parcela < 1 || $total < 2 || $compra === '') {
                continue;
            }

            $chave = implode('|', [$this->descricao($t), $compra, $parcela, $total, $this->valorEmCentavos($t)]);
            $chaves[$i] = $chave;

            if (! isset($escolhida[$chave]) || substr($this->texto($t, 'date'), 0, 10) !== $compra) {
                $escolhida[$chave] = $i;
            }
        }

        return array_values(array_filter(
            $transacoes,
            fn (int $i) => ! isset($chaves[$i]) || $escolhida[$chaves[$i]] === $i,
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * @param  array<mixed>  $transacao
     */
    private function pagamento(array $transacao): bool
    {
        return str_starts_with(Texto::normalizar($this->descricao($transacao)), 'PAGAMENTO');
    }

    /**
     * @param  array<mixed>  $transacao
     */
    private function desconto(array $transacao): bool
    {
        return str_starts_with(Texto::normalizar($this->descricao($transacao)), 'DESCONTO');
    }

    /**
     * @param  array<mixed>  $transacao
     */
    private function valorEmCentavos(array $transacao): int
    {
        return abs(self::centavos($transacao['amountInAccountCurrency'] ?? $transacao['amount'] ?? 0));
    }

    /**
     * @param  array<mixed>  $transacao
     */
    private function descricao(array $transacao): string
    {
        foreach (['description', 'descriptionRaw'] as $campo) {
            if ($this->texto($transacao, $campo) !== '') {
                return $this->texto($transacao, $campo);
            }
        }

        return '';
    }

    /**
     * @param  array<mixed>  $transacao
     */
    private function texto(array $transacao, string $campo): string
    {
        return is_string($transacao[$campo] ?? null) ? trim($transacao[$campo]) : '';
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
     * A data da posição de um investimento é só um apoio: sem ela, ou sem dar para ler, os
     * cofrinhos ficam como o banco informou.
     */
    private function diaOuNulo(string $iso): ?CarbonImmutable
    {
        try {
            return $iso === '' ? null : $this->data($iso);
        } catch (FalhaNoPluggy) {
            return null;
        }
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
            'clientId' => $this->chaves->client_id,
            'clientSecret' => $this->chaves->client_secret,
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
                in_array($status, [401, 403], true) => 'O Pluggy recusou o acesso. Confira o client ID e o client secret com php artisan openfinance:configurar.',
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
