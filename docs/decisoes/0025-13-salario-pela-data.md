# 0025 — O 13º se separa do salário pela data

**Marco:** M8

## Contexto

O banco descreve o 13º igual ao salário ("CREDITO DE SALARIO", mesmo CNPJ). A regra de texto "CREDITO DE SALARIO → Salário" punha o 13º em Salário, e o relatório de dezembro mostrava um salário inflado: a 1ª parcela caiu em 01/12, um dia depois do salário de novembro, e contou como salário de dezembro. A 2ª parcela, paga até 20/12, tinha o mesmo problema.

## Decisão

- **Categoria de receita "13º salário"**, entre as padrão do seeder.
- **No Categorizador, com a conta e a data:** o crédito que a regra põe em Salário vira 13º quando cai de 01/12 a 20/12.
- **Exceção, o salário de novembro atrasado:** de 01/12 a 05/12, se a conta não recebeu salário nos 10 dias anteriores, o crédito continua Salário.
- **Vale onde a regra vale:** na importação (OFX e Open Finance), na prévia e no "aplicar regras". A importação grava as linhas na ordem das datas, para o salário de 30/11 já estar gravado quando chega a linha de 01/12 do mesmo arquivo.
- Sem a categoria "13º salário", nada muda.

## Alternativas descartadas

- **Regra de texto.** A descrição é a mesma: não há texto que separe os dois.
- **Pelo valor (o 13º é menor que o salário).** O valor muda com férias, desconto e aumento; a data é o que a lei fixa (1ª parcela até 30/11, 2ª até 20/12).
- **Juntar o 13º ao salário.** É o que havia: dezembro parece ter o dobro de salário, e a média mensal sobe sem motivo.

## Consequências

- A 1ª parcela paga em novembro, antes do salário, não é reconhecida: entra como Salário e é preciso trocar à mão. Se isso acontecer e o salário de novembro atrasar para dezembro, o salário vira 13º.
- Os lançamentos já gravados não mudam sozinhos: a troca dos antigos foi feita uma vez, à mão.

## Como é verificado

- `ImportacaoTest::test_salario_de_01_a_20_de_dezembro_e_13`
- `ImportacaoTest::test_salario_de_novembro_pago_no_comeco_de_dezembro_continua_salario`
- `ImportacaoTest::test_sem_a_categoria_13_o_salario_de_dezembro_continua_salario`
- `ImportacaoTest::test_a_previa_ja_mostra_o_13`
- `RegraTest::test_aplicar_separa_o_13_do_salario_pela_data`
