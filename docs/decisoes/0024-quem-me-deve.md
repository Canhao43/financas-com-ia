# 0024 — Quem me deve: partes no gasto, baixa pelo reembolso

**Marco:** M8

## Contexto

Com os reembolsos ligados (ADR 0023), o app passou a saber quanto voltou de cada gasto, mas não **quem ainda não pagou**. Nos rachas do grupo (presente de aniversário dividido por 6 ou 7, pizza e bebidas com valor diferente para cada um), a lista de quem deve o quê ficava só no WhatsApp. Ao casar os PIX com os gastos por valor e data, dois PIX da mesma pessoa no mesmo dia eram de rachas diferentes, e só a lista do racha desfazia a dúvida. Ele também queria registrar o gasto feito para alguém sem cobrança (o presente da mãe) e o contrário: quando outro pagou e ele deve a parte dele.

## Decisão

- **Pessoa** (`pessoas`): nome e "como aparece no extrato", um por linha. Texto com menos de 5 letras não vale, porque casaria com qualquer descrição.
- **A parte fica no gasto** (`partes`: gasto, pessoa, valor). Zero quer dizer "foi para ela, sem cobrança". As partes são editadas no próprio formulário do gasto, com um botão que divide por igual entre as pessoas e ele, e a soma não passa do gasto.
- **O pagamento é o reembolso que já existe**, com quem pagou (`lancamentos.pessoa_id`). A parte de uma pessoa num gasto está paga na medida dos reembolsos dela para esse gasto. O que ela pagar a mais não vira crédito para outro gasto. Não há tabela de pagamentos: o dinheiro que voltou continua num lugar só, e o relatório não muda.
- **O app sugere o PIX que paga a parte.** É uma entrada solta, sem transferência, com o nome da pessoa e depois do gasto, que caiba no que falta do gasto. Se houver mais de uma parte, ganha a de valor mais próximo e, no empate, a do gasto mais recente. Ligar é um clique na tela "Quem me deve".
- **O que ele deve** (`dividas`): descrição, valor e data, paga quando ligada à saída com que ele pagou. Uma saída paga uma dívida só.
- **As contas ficam num lugar só,** a classe `App\Acertos\Acertos`, como o relatório na ADR 0014.

## Alternativas descartadas

- **Tabela de pagamentos à parte.** Duplicaria o que o reembolso já guarda, e o mesmo PIX poderia abater o gasto sem dar baixa na parte, ou o contrário.
- **Ligar o PIX sozinho, sem clique.** A sugestão erra quando a mesma pessoa tem duas partes parecidas em aberto. Um clique por PIX é pouco e evita vínculo errado no relatório.
- **Contar o que a pessoa deve no relatório do mês** (como receita a receber). O relatório é de caixa: só o que voltou abate o gasto. A parte em aberto aparece em "Quem me deve" e, na lista de lançamentos, como "A receber".

## Consequências

- Excluir uma pessoa apaga as partes e as dívidas dela. Os reembolsos que ela mandou continuam abatendo os gastos, sem a pessoa.
- Desfazer a importação apaga os gastos importados, e as partes deles vão junto.
- O empréstimo para alguém é um gasto com a parte inteira dessa pessoa. Ele aparece como despesa até o dinheiro voltar.

## Como é verificado

- `QuemMeDeveTest`: partes no gasto (zero, soma, pessoa repetida, edição), quem pagou só no reembolso, saldo por pessoa e total, sugestão (nome, data, parte mais próxima, apelido curto), receber (limites), pessoa (cadastro e exclusão) e dívida (anotar, pagar, reabrir).
