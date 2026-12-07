# 0028 — Um banco por pessoa

**Marco:** M9

## Contexto

O app foi feito para uma pessoa (0001): nenhuma tabela do domínio sabe de quem é a linha. Agora são duas, cada uma com as próprias contas e o próprio Open Finance, e uma não pode ver o dado da outra.

Separar por coluna seria pôr `user_id` em vinte tabelas e confiar que toda consulta filtra: as telas, os relatórios com SQL próprio, as validações `exists:` e `unique:`, as ferramentas do assistente, a importação e os comandos do terminal. Um filtro esquecido mostra o extrato de uma pessoa para a outra, e nada no código avisa.

## Decisão

- **Cada pessoa tem um arquivo SQLite** (`usuario-{id}.sqlite`), na pasta do banco central. A conexão padrão (`dados`) aponta para o arquivo de quem entrou: o middleware `AbreOBancoDoUsuario` faz a troca antes de a rota buscar o registro da URL. O dado da outra pessoa não está no arquivo aberto.
- **O banco central** (`DB_DATABASE`, conexão `central`) guarda o que é do app todo: quem pode entrar (usuários, passkeys, 2FA), sessões, cache, fila e o registro dos backups. Nenhum dado financeiro.
- **Sem ninguém logado, não há banco aberto.** A conexão `dados` nasce apontando para um arquivo que não existe, e a consulta falha em vez de cair no banco de alguém.
- **No terminal, o comando diz de quem é o banco** (`--usuario=e-mail`). Com uma pessoa só no app, é ela.
- `usuario:criar` cria a pessoa e o banco dela, já com as tabelas e as categorias de partida. `bancos:migrar` substitui o `migrate` e passa pelo central e pelo banco de cada pessoa. `bancos:separar` faz uma vez a passagem do banco antigo, com tudo num arquivo, e guarda uma cópia dele antes.
- **O backup leva todos os bancos num pacote só** (`.tar`, cifrado inteiro), copiados no mesmo instante e conferidos um a um.

## Alternativas descartadas

- **Coluna `user_id` com filtro global (global scope).** Um banco só, mas o isolamento dependeria de toda consulta passar pelo filtro. `DB::table`, as consultas cruas dos relatórios e as validações passam por fora dele. Também mudaria todas as migrations e os índices únicos, que passariam a incluir a pessoa.
- **Uma instalação do app para cada pessoa.** Isolamento total, mas dois servidores, dois deploys, dois backups e duas atualizações para manter.
- **Pacote de multi-tenancy** (stancl/tenancy, spatie/laravel-multitenancy). Resolve o mesmo com mais peças (domínio por inquilino, eventos, filas) do que duas pessoas precisam, e ainda pediria o mesmo cuidado com o banco central.

## Consequências

- Migration nova roda com `bancos:migrar` (no servidor, a subida do container já chama). O `migrate` sozinho falha, porque não há banco aberto.
- Relatório que junte as duas pessoas não existe. Se um dia for preciso, ele vai abrir os dois bancos de propósito.
- Restaurar um backup devolve todos os bancos juntos, do mesmo instante (roteiro em `docs/deploy.md`).
- Os testes de mais de uma pessoa usam arquivos de verdade (`Tests\BancosEmArquivo`). Os outros continuam com o banco em memória.
- O Open Finance e a IA ainda eram do app inteiro. Cada pessoa com o Open Finance dela e a IA ligada ou não veio na 0029.

## Como é verificado

- `DoisUsuariosTest::test_cada_pessoa_ve_so_o_proprio_dado_em_cada_tela`
- `DoisUsuariosTest::test_o_endereco_de_um_dado_da_outra_pessoa_da_404` — com a conexão apontando para o banco da outra pessoa antes do pedido, o que pega a troca de banco fora de ordem
- `DoisUsuariosTest::test_o_que_uma_pessoa_grava_vai_para_o_banco_dela`
- `DoisUsuariosTest::test_sem_ninguem_entrar_o_dado_financeiro_nao_abre`
- `DoisUsuariosTest::test_o_central_nao_tem_dado_financeiro_e_o_da_pessoa_nao_tem_o_que_e_do_central`
- `DoisUsuariosTest::test_o_comando_cria_mais_uma_pessoa_com_o_banco_dela_e_recusa_email_repetido`
- `OpenFinanceTest::test_com_duas_pessoas_no_app_o_comando_pergunta_de_quem_e_o_banco`
- `ComandosDosBancosTest::test_migrar_leva_as_tabelas_ao_banco_de_cada_pessoa`
- `ComandosDosBancosTest::test_migrar_nao_cria_um_banco_vazio_no_lugar_do_que_sumiu`
- `ComandosDosBancosTest::test_migrar_recusa_o_banco_de_antes_de_separar`
- `ComandosDosBancosTest::test_separar_divide_o_banco_antigo_em_central_e_banco_da_pessoa`
- `ComandosDosBancosTest::test_separar_nao_mexe_em_nada_se_o_banco_antigo_tem_mais_de_uma_pessoa`
- `BackupTest::test_copia_os_bancos_de_todo_mundo_cifra_e_envia_para_fora_do_servidor`
- `imagem.yml`: _O banco foi migrado na subida, e as categorias de partida entram_ — na imagem de produção, a pessoa nasce com o banco dela e o central fica sem dado financeiro
- `imagem.yml`: _Restaura com os comandos do docs/deploy.md_ — o pacote volta inteiro para a pasta dos bancos
