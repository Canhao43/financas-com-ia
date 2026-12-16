# 0021 — Open Finance pelo Meu Pluggy, pela mesma importação do OFX

**Marco:** M8 · revista no M9 pela [0029](0029-open-finance-e-ia-por-pessoa.md): as chaves e os Item IDs saíram do `.env` e foram para o banco de cada pessoa, e a sincronização passou a rodar todo dia. O resto continua valendo.

## Contexto

Baixar o OFX de cada banco e de cada cartão todo mês é o tipo de tarefa que para de ser feita. O Open Finance entrega as contas e os cartões direto, mas só para instituições autorizadas pelo Banco Central: uma pessoa não acessa a API sozinha. Os agregadores (Pluggy, Belvo) cobram de empresa, na casa de milhares de reais por mês. O Pluggy tem uma saída para uso pessoal: as conexões feitas no **Meu Pluggy** são grátis, atualizadas por eles a cada 24 horas, e um desenvolvedor lê os próprios dados pela API com o conector MeuPluggy.

## Decisão

- **Fonte: Meu Pluggy**, lido pela API do Pluggy (`/auth`, `/accounts`, `/v2/transactions` com cursor, tirado do `after` que vem dentro do `next`). Credenciais e Item IDs no `.env` (`PLUGGY_CLIENT_ID`, `PLUGGY_CLIENT_SECRET`, `PLUGGY_ITEMS`). O app só lê.
- **O Pluggy vira um `Extrato`, o mesmo que o leitor de OFX produz.** Deduplicação (o id do Pluggy faz o papel do FITID), vínculo com lançamento manual, regras de categoria e desfazer são os mesmos para as duas origens.
- **Comando, sem prévia:** `php artisan openfinance:sincronizar` prepara e confirma com as decisões padrão da prévia (nova entra, parecida com manual vincula, repetida fica de fora). Cada conta sincronizada vira uma importação que se desfaz na tela de Importações.
- **Cada conta do Open Finance é vinculada a uma conta do app uma vez**, escolhida no terminal (`contas.pluggy_conta_id`, único). A conta do app é criada na tela, com o saldo inicial que a pessoa conhece.
- **O sinal sai do tipo, não do valor.** No cartão, compra vem positiva (aumenta a fatura) e pagamento negativo, o contrário da conta corrente. `DEBIT` vira saída e `CREDIT` entrada nos dois casos.
- **Na conta, só lançamento `POSTED`.** O pendente ainda pode mudar de valor ou sumir.
- **No cartão, `PENDING` também entra.** O Carrefour só marca como lançadas as duas últimas faturas fechadas: a fatura aberta inteira (e faturas antigas) vem como pendente, e sem ela o saldo do cartão no app nunca bate com a fatura. Quando o pendente volta lançado, a deduplicação pela impressão (data, valor, descrição) o reconhece.
- **No cartão, pagamento de fatura é sempre entrada, e conta uma vez só.** Descrição que começa com "PAGAMENTO" abate a fatura mesmo vindo como `DEBIT`. O Carrefour registra cada pagamento duas vezes, um `DEBIT` "PAGAMENTO PIX" (que já existe enquanto pendente) e um `CREDIT` "Pagamento recebido" de mesmo valor: o `CREDIT` com um `DEBIT` de mesmo valor até 5 dias antes ou depois fica de fora.
- **No cartão, desconto também abate a fatura.** O "Desconto Exclusivo Cartão" do Carrefour vem como `DEBIT`, mas a fatura de out/26 só fecha com ele abatendo. Descrição que começa com "DESCONTO" é entrada no cartão.
- **No cartão, parcela repetida conta uma vez.** O Carrefour às vezes manda a mesma parcela duas vezes: uma no mês dela e outra, pendente, com a data da compra. Mesma descrição, mesma data de compra, mesmo número de parcela e mesmo valor é uma parcela só, e fica a que está no mês dela. Compra à vista de mesmo valor no mesmo dia não é afetada: ela não tem número de parcela.
- **Compra no exterior vale pelo valor convertido** (`amountInAccountCurrency`).
- **Data:** meia-noite UTC em ponto é "só o dia" e fica como veio. Com hora de verdade, converte para São Paulo (a compra das 22h já é o dia seguinte em UTC).
- **Janela:** da segunda vez em diante, a partir de 10 dias antes do fim da última sincronização; na primeira, 90 dias ou o `--desde`. O que vier repetido a deduplicação reconhece.
- **Valor:** a API manda número JSON, que o PHP lê como float; vira centavos com `round` logo na entrada, exato para qualquer valor de duas casas, e daí em diante é só inteiro.
- **Cofrinhos ao lado do saldo, não dentro.** A cada sincronização, a soma dos investimentos da conexão (`/investments`: CDB, RDB, caixinhas, fundo de reserva) fica na primeira conta (não cartão) vinculada daquele banco (`contas.cofrinhos`, com a data em `cofrinhos_em`) e aparece na tela de Contas. Não entra no saldo: o dinheiro que entra e sai deles já aparece como transferência. Se o banco não informar, os lançamentos entram mesmo assim e os cofrinhos ficam como estavam.
- **Posição velha dos cofrinhos é acertada pela conta** (desde 07/12/2026). Há banco, como o PicPay, que leva dias para atualizar a posição dos investimentos, enquanto o resgate já aparece na conta no dia seguinte. O app somava a posição velha e mostrava como guardado um dinheiro que já tinha saído. Cada investimento vem com a data da posição (`date`). Quando a mais recente é de antes de hoje, os movimentos de investimento lançados na conta depois desse dia acertam o total: o resgate (`CREDIT`) desconta e o aporte (`DEBIT`) soma.
    - O movimento é reconhecido pela categoria do Pluggy, o grupo Investimentos (`categoryId` 03...). A descrição muda de banco para banco.
    - Ficam de fora o movimento do próprio dia da posição, que ela pode já contar, o pendente e o rendimento pago na conta (`operationType` `RENDIMENTO...`), que não tira nada da aplicação.
    - O total nunca fica negativo. O resgate traz o rendimento dos dias depois da posição, e por isso o acerto pode ficar alguns centavos abaixo do real até o banco atualizar.
- **Saldo para conferir só na conta corrente.** O saldo do cartão é a fatura, que não é o saldo da conta no app.

## Alternativas descartadas

- **Pluggy, Belvo ou outro agregador no plano pago.** Custo de empresa para uso de uma pessoa.
- **Raspar o internet banking.** Frágil, contra os termos dos bancos, e pede a senha do banco no app.
- **Prévia a cada sincronização.** Atrito em toda sincronização para decidir o que o padrão já decide; o desfazer cobre o erro.
- **Sincronizar sozinho, com agendamento.** Exigiria algo ligado o tempo todo; o comando roda quando a pessoa quiser (ou pelo Agendador de Tarefas do Windows).
- **Cofrinho como conta do app, com lançamentos.** O Open Finance dá o saldo de cada investimento, não um extrato que bata com as transferências; e um banco tem dezenas deles (um por aplicação), a maioria zerada.
- **Criar a conta do app a partir do Open Finance.** O saldo inicial certo só a pessoa sabe.
- **O sinal pelo valor.** Erraria todo lançamento de cartão.
- **Pendente no cartão só da fatura aberta.** Os pendentes antigos do Carrefour nunca viram lançados; ficariam de fora para sempre.
- **Ficar com o `CREDIT` do pagamento em dobro.** Ele só aparece quando a fatura fecha; o `DEBIT` pendente já teria entrado antes, e o pagamento contaria duas vezes.

## Consequências

- O Open Finance depende do Meu Pluggy continuar grátis para uso pessoal. Se acabar, o OFX continua funcionando igual.
- O consentimento do Open Finance vence (no máximo 12 meses) e é renovado no Meu Pluggy, não no app.
- Banco conectado depois no Meu Pluggy precisa ser autorizado de novo no dashboard do Pluggy, e o Item ID novo entra no `.env`.
- Uma sincronização descarta a prévia de OFX que estiver pendente (o app tem uma prévia por vez).
- Se o Pluggy recriar um lançamento com id novo e outra descrição, ele entra duplicado; o desfazer e a edição resolvem.
- Compra pendente no cartão que o banco cancela (pré-autorização) ou que volta lançada com outra data ou valor fica no app; o desfazer e a edição resolvem.
- Compra de cartão cuja descrição começa com "PAGAMENTO" viraria entrada; não apareceu em nenhum dos cartões conectados.

## Como é verificado

- `OpenFinanceTest::test_vincula_as_contas_e_importa_com_o_sinal_do_app`
- `OpenFinanceTest::test_no_cartao_o_pendente_entra_e_o_pagamento_nao_conta_em_dobro`
- `OpenFinanceTest::test_o_pagamento_pendente_nao_duplica_quando_a_fatura_fecha`
- `OpenFinanceTest::test_os_cofrinhos_do_banco_vao_para_a_conta_e_nao_para_o_cartao`
- `OpenFinanceTest::test_sem_os_cofrinhos_os_lancamentos_entram_mesmo_assim`
- `OpenFinanceTest::test_o_que_entrou_e_saiu_dos_cofrinhos_depois_da_posicao_do_banco_e_acertado`
- `OpenFinanceTest::test_com_a_posicao_de_hoje_os_cofrinhos_ficam_como_o_banco_informa`
- `ContaTest::test_os_cofrinhos_aparecem_ao_lado_do_saldo_sem_entrar_nele`
- `OpenFinanceTest::test_a_data_so_dia_nao_vira_o_dia_anterior_e_a_com_hora_vira_o_dia_de_sao_paulo`
- `OpenFinanceTest::test_cada_conta_vira_uma_importacao_e_so_a_corrente_leva_o_saldo_para_conferir`
- `OpenFinanceTest::test_de_novo_nao_duplica_e_busca_a_partir_do_fim_da_ultima_menos_a_margem`
- `OpenFinanceTest::test_segue_o_cursor_ate_a_ultima_pagina`
- `OpenFinanceTest::test_desde_vale_na_primeira_vez`
- `OpenFinanceTest::test_pular_deixa_a_conta_sem_vinculo`
- `OpenFinanceTest::test_chave_recusada_vira_mensagem`
