# 0023 — O reembolso abate o gasto, no mês do gasto

**Marco:** M8

## Contexto

Na conta do bar, no presente do grupo ou no Uber, uma pessoa paga tudo e os amigos devolvem a parte deles por PIX, dias depois. No relatório, o gasto aparecia cheio e cada PIX dos amigos aparecia como receita ("Reembolso"). O resultado do mês fechava, mas a despesa e a receita ficavam infladas, e a categoria mostrava o que a pessoa pagou, não o quanto aquilo custou para ela. Quando o PIX chegava no mês seguinte, o mês do gasto ficava mais caro e o seguinte parecia ter mais receita.

## Decisão

- **A entrada aponta para o gasto que ela devolve** (`lancamentos.reembolso_de_id`, opcional). Só entrada aponta, e só para saída. A soma do que voltou não passa do valor do gasto. Gasto com reembolso ligado continua sendo saída. Excluído o gasto, a entrada volta a ser uma entrada comum.
- **No relatório, o reembolso não é receita: ele abate a despesa, com a categoria e o mês do gasto.** Toda conta de relatório (`RelatorioMensal`, `TotalDoPeriodo`, e por elas o painel, o relatório e o assistente) parte do mesmo escopo, `Lancamento::comReembolsoNoGasto()`. Ele junta o gasto de cada reembolso e usa a data e a categoria dele.
- **A lista de lançamentos continua sendo o extrato.** O PIX que entrou aparece nas entradas do mês em que entrou. Cada linha diz de qual gasto veio o reembolso, ou quanto de um gasto já voltou e qual foi o custo de verdade.
- **O formulário sugere o gasto.** Na entrada, a lista mostra as saídas dos 60 dias anteriores, sem transferências e só as que cabem no valor, da mais próxima para a mais antiga.

## Alternativas descartadas

- **Abater no mês em que o dinheiro voltou.** Deixa o mês do gasto mais caro do que foi, e o seguinte mais barato. A pessoa escolheu o mês do gasto.
- **Pôr o reembolso na categoria do gasto (uma entrada em "Lazer").** O app separa categoria de despesa e de receita pela direção, e a regra "saída só com categoria de despesa" protege todo o resto. Abrir exceção ali espalharia o caso por toda validação.
- **Só a categoria "Reembolso", como receita.** É o que havia: o resultado fecha, mas a despesa e a receita ficam infladas e a categoria do gasto mostra o valor cheio.

## Consequências

- Ligar um reembolso muda o relatório de um mês já passado: é o efeito pedido.
- Desfazer a importação do Open Finance apaga os lançamentos importados, e os vínculos de reembolso deles vão junto. Sincronizado de novo, é preciso ligar de novo.
- A categoria do próprio reembolso não entra na conta enquanto ele estiver ligado. Ela volta a valer se o vínculo for desfeito.

## Como é verificado

- `RelatorioTest::test_reembolso_abate_o_gasto_no_mes_dele_e_nao_conta_como_receita`
- `FerramentasDoAssistenteTest::test_total_no_periodo_desconta_o_reembolso_no_mes_do_gasto`
- `LancamentoTest::test_entrada_pode_devolver_parte_de_um_gasto`
- `LancamentoTest::test_gasto_com_reembolso_continua_saida_e_excluido_solta_o_reembolso`
- `LancamentoTest::test_lista_mostra_o_que_voltou_e_de_qual_gasto_veio_o_reembolso`
- `LancamentoTest::test_o_formulario_sugere_os_gastos_que_cabem_no_reembolso`
