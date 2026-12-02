<?php

namespace App\Assistente;

use App\Assistente\Ferramentas\ResumoDoMes;
use App\Models\Analise;
use App\Models\Lancamento;
use App\Support\Mes;
use Carbon\CarbonImmutable;

/**
 * Escreve a análise do mês com o modelo do .env (Claude ou Gemini) a partir do mesmo resumo que
 * o assistente consulta, e confere cada valor do texto contra esses números antes de gravar.
 *
 * Uma chamada, sem ferramentas: os números do mês cabem inteiros no pedido, e não há nada que o
 * modelo precise ir buscar. Vão só totais por categoria; nenhum lançamento, descrição ou conta
 * sai do app.
 */
final class AnalistaDoMes
{
    public function __construct(
        private ModeloDeIa $modelo,
        private ResumoDoMes $resumo,
    ) {}

    public function configurado(): bool
    {
        return $this->modelo->configurado();
    }

    public function modelo(): ModeloDeIa
    {
        return $this->modelo;
    }

    /**
     * Os números do mês como vão para o modelo: o resumo do assistente e se o mês já acabou.
     *
     * @return array<string, mixed>
     */
    public function fatos(CarbonImmutable $mes): array
    {
        $mes = $mes->startOfMonth();

        return [
            // Mês pela metade não pode ser comparado com um mês inteiro como se fossem iguais.
            'mes_em_andamento' => CarbonImmutable::today()->lessThanOrEqualTo($mes->endOfMonth()),
            ...$this->resumo->executar(['mes' => $mes->format('Y-m')]),
        ];
    }

    /**
     * @param  array<string, mixed>  $fatos
     */
    public function impressao(array $fatos): string
    {
        return hash('sha256', (string) json_encode($fatos));
    }

    /**
     * Os números do mês mudaram depois que a análise foi escrita (lançamento novo, importação,
     * categoria trocada, ou o mês acabou): o texto pode estar falando de outros valores.
     */
    public function desatualizada(Analise $analise): bool
    {
        return $analise->impressao !== $this->impressao($this->fatos(Mes::doTexto($analise->mes)));
    }

    /**
     * Escreve e grava a análise, substituindo a anterior do mês. Se o texto citar valor que não
     * está nos dados, o modelo recebe a lista exata e reescreve; o que sobrar depois das
     * correções fica gravado como sem fonte, para a tela avisar.
     *
     * @throws AnaliseNaoEscrita
     */
    public function escrever(CarbonImmutable $mes): Analise
    {
        $mes = $mes->startOfMonth();

        if (! Lancamento::query()->doMes($mes)->exists()) {
            throw new AnaliseNaoEscrita('Não há lançamentos em '.Formato::mes($mes).' para analisar.');
        }

        $fatos = $this->fatos($mes);
        $permitidos = array_keys(ConferenciaDeValores::valores((string) json_encode($fatos, JSON_UNESCAPED_UNICODE)));
        $turnos = [InstrucoesDaAnalise::pedido($mes, $fatos, CarbonImmutable::today())];
        $consumo = new Consumo;
        $correcoes = 0;

        try {
            while (true) {
                // Sem cache, de propósito: é uma chamada por mês, e gravar o cache custa mais do
                // que ler sem ele. Só a correção releria o mesmo começo, e ela deve ser rara.
                $rodada = $this->modelo->chamar(InstrucoesDaAnalise::SISTEMA, $turnos, esquema: InstrucoesDaAnalise::esquema());
                $consumo->contar($rodada);
                $texto = $this->ler($rodada);
                $semFonte = ConferenciaDeValores::semFonte(implode("\n", [$texto['resumo'], ...$texto['destaques']]), $permitidos);

                if ($semFonte === [] || $correcoes >= config()->integer('assistente.correcoes_da_analise')) {
                    break;
                }

                // A resposta volta inteira, com o raciocínio, e o pedido de correção vem depois
                // dela: o histórico só cresce, como a API exige do raciocínio assinado.
                $correcoes++;
                $turnos[] = Turno::modelo($rodada);
                $turnos[] = InstrucoesDaAnalise::correcao($semFonte);
            }
        } catch (FalhaDoModelo $erro) {
            throw new AnaliseNaoEscrita($erro->getMessage(), previous: $erro);
        }

        return Analise::query()->updateOrCreate(['mes' => $mes->format('Y-m')], [
            'resumo' => $texto['resumo'],
            'destaques' => $texto['destaques'],
            'fatos' => $fatos,
            'impressao' => $this->impressao($fatos),
            'valores_sem_fonte' => $semFonte,
            'correcoes' => $correcoes,
            'modelo' => $consumo->modelo,
            'uso' => $consumo->uso,
        ]);
    }

    /**
     * @return array{resumo: string, destaques: list<string>}
     *
     * @throws AnaliseNaoEscrita
     */
    private function ler(Rodada $rodada): array
    {
        // A saída estruturada só garante o formato da resposta que terminou normalmente: a
        // recusa e a resposta cortada chegam fora dele.
        if ($rodada->parada === Parada::Recusa) {
            throw new AnaliseNaoEscrita("O {$this->modelo->nome()} não quis escrever a análise deste mês.");
        }

        if ($rodada->parada === Parada::Limite) {
            throw new AnaliseNaoEscrita('A análise passou do tamanho máximo antes de terminar. Tente de novo.');
        }

        $json = json_decode($rodada->texto, true);

        $resumo = is_array($json) && is_string($json['resumo'] ?? null) ? trim($json['resumo']) : '';
        $destaques = [];
        foreach (is_array($json) && is_array($json['destaques'] ?? null) ? $json['destaques'] : [] as $destaque) {
            if (is_string($destaque) && trim($destaque) !== '') {
                $destaques[] = trim($destaque);
            }
        }

        if ($resumo === '') {
            throw new AnaliseNaoEscrita("O {$this->modelo->nome()} devolveu a análise vazia. Tente de novo.");
        }

        return ['resumo' => $resumo, 'destaques' => $destaques];
    }
}
