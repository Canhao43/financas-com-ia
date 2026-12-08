# 0029 — Open Finance e IA por pessoa

**Marco:** M9

## Contexto

Com um banco por pessoa (0028), o dado de cada uma ficou separado, mas o Open Finance e a IA continuavam sendo do app inteiro: as chaves do Pluggy eram um `.env` só, e o assistente e a análise do mês valiam para quem entrasse.

O uso pessoal grátis do Pluggy é para ler as próprias contas. Cada pessoa precisa do próprio Meu Pluggy e da própria Application, e o app precisa guardar as chaves de cada uma. A IA manda o dado da pessoa para o Claude ou o Gemini, e no plano grátis do Gemini o Google pode usar o que recebe. Nem toda pessoa do app quer isso.

## Decisão

- **As chaves do Pluggy ficam no banco de cada pessoa** (tabela `chaves_do_pluggy`), cifradas com a `APP_KEY`. `openfinance:configurar` grava as chaves no terminal do servidor, como o cadastro. Elas saem do `.env`.
- **Um cliente do Pluggy por pessoa.** A chave de acesso que a API devolve (vale 2 h) nunca serve para ler as conexões de outra pessoa.
- **A sincronização roda todo dia às 16h30** (`openfinance:sincronizar --todos`, no agendador). Ela passa por cada pessoa que configurou o Open Finance, uma de cada vez. A falha de uma não impede as outras. Até 07/12/2026 rodava às 6h. Mas o Meu Pluggy atualiza cada conexão uma vez por dia, perto do meio-dia (de 11h30 a 15h15 nas conexões do primeiro usuário), e às 6h o app ficava um dia atrás.
- **A IA liga e desliga por pessoa** (`users.ia_ligada`, no banco central), pelo comando `usuario:ia`. Com ela desligada:
    - o menu do assistente e o cartão da análise somem;
    - as rotas dão 404 antes de qualquer chamada.

    Quem é criado começa com a IA desligada. A migration liga a IA só quando o app tem uma pessoa, o dono, que já usava o assistente.

- **A chave do Claude e a do Gemini continuam uma só, do app.** Quem paga a API é o dono.

## Alternativas descartadas

- **Uma variável no `.env` para cada pessoa** (`PLUGGY_CLIENT_ID_2`…). Cada pessoa nova vira variável nova, e a ligação entre o e-mail e a variável fica só na cabeça de quem configurou.
- **Uma tela para a pessoa colar as chaves.** Seria mais uma tela recebendo segredo pela internet, e o cadastro já é pelo terminal. Pode vir depois, se fizer falta.
- **As chaves no banco central.** O central não guarda nada financeiro (0028), e a chave que lê o extrato é financeira.
- **Desligar a IA só escondendo o menu.** O endereço digitado à mão ainda chamaria a API.
- **Sincronizar só quando alguém roda o comando, como antes.** Com o app num servidor e mais de uma pessoa, alguém teria de lembrar de rodar para cada uma.

## Consequências

- Quem tinha `PLUGGY_CLIENT_ID`, `PLUGGY_CLIENT_SECRET` e `PLUGGY_ITEMS` no `.env` roda `openfinance:configurar` uma vez e apaga as três linhas.
- Perder a `APP_KEY` perde as chaves do Pluggy, como já perdia o segredo do 2FA. Elas são digitadas de novo.
- Uma conta nova no Open Finance não é vinculada pelo agendador, que não tem terminal para perguntar qual é a conta do app. Na primeira vez, o comando roda à mão.

## Como é verificado

- `IaPorPessoaTest::test_sem_ia_o_menu_e_a_analise_somem_da_tela`
- `IaPorPessoaTest::test_sem_ia_as_rotas_da_ia_dao_404_e_nada_vai_ao_gemini` — o Gemini tem chave e nenhuma chamada sai. Tirar o middleware das rotas faz o teste falhar.
- `IaPorPessoaTest::test_com_ia_a_mesma_pergunta_e_a_analise_chegam_ao_gemini` — o controle: o mesmo caminho, com a IA ligada, chama o Gemini
- `IaPorPessoaTest::test_o_comando_liga_e_desliga_a_ia_de_uma_pessoa`
- `DoisUsuariosTest::test_o_comando_cria_mais_uma_pessoa_com_o_banco_dela_e_recusa_email_repetido` — a pessoa nasce com a IA desligada
- `DoisUsuariosTest::test_o_open_finance_de_cada_pessoa_usa_as_chaves_dela_e_grava_no_banco_dela` — reaproveitar o cliente do Pluggy da primeira pessoa faz o teste falhar
- `OpenFinanceTest::test_configurar_guarda_as_chaves_cifradas_no_banco_da_pessoa`
- `OpenFinanceTest::test_configurar_de_novo_troca_os_itens_e_o_segredo_em_branco_fica`
- `OpenFinanceTest::test_a_sincronizacao_de_todos_roda_todo_dia_depois_da_atualizacao_do_meu_pluggy`
