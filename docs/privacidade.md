# Privacidade

O Finanças com IA é um app de uso pessoal e familiar. Não tem cadastro público: cada pessoa é criada no servidor por quem o administra (`php artisan usuario:criar`). Esta página diz o que o app guarda, quem chega ao app e o que sai do servidor.

## O que o app guarda

Contas, lançamentos, categorias, regras, importações e o histórico do assistente de cada pessoa. Cada pessoa tem um banco próprio no servidor ([0028](decisoes/0028-um-banco-por-pessoa.md)): a consulta de uma não alcança o dado da outra. As chaves do Open Finance ficam cifradas no banco de quem as configurou ([0029](decisoes/0029-open-finance-e-ia-por-pessoa.md)).

## Quem chega ao app

Só os aparelhos na rede do Tailscale de quem administra o servidor, ou com quem ele compartilhou a máquina ([0030](decisoes/0030-acesso-so-pelo-tailscale.md)). Pela internet aberta, nada responde, nem a tela de login. Para entrar, a pessoa usa a senha e a autenticação em dois fatores.

## O que sai do servidor

- **Open Finance:** com as chaves da própria pessoa, o app busca no Pluggy as transações das contas que ela mesma conectou no Meu Pluggy.
- **IA:** com a IA ligada, a pergunta e os números já calculados vão para o provedor configurado (Gemini ou Claude). Com a IA desligada, nada vai.
- **Backup:** uma vez por dia, um arquivo cifrado com [age](https://age-encryption.org) vai para a pasta `financas-backups` no Google Drive de quem administra, pelo [rclone](https://rclone.org). Só quem tem a chave privada, guardada fora do servidor, abre o arquivo.

## Google Drive

O acesso ao Google Drive pede só o escopo `drive.file`: o app enxerga apenas os arquivos que ele mesmo criou, e o resto do Drive fica fora de alcance. Ele só grava e lista os próprios backups. Não lê outros arquivos, não compartilha nada e não usa o dado para outro fim. O uso de dados recebidos das APIs do Google segue a [Política de Dados do Usuário dos Serviços de API do Google](https://developers.google.com/terms/api-services-user-data-policy), inclusive os requisitos de Uso Limitado.

A autorização pode ser revogada a qualquer momento em [myaccount.google.com/permissions](https://myaccount.google.com/permissions).

## O que não acontece

O app não tem anúncio nem analytics, e nenhum dado é vendido ou repassado a outra pessoa ou empresa além do listado acima.

## Apagar

Quem administra o servidor apaga o banco de uma pessoa e os backups no Drive. Dúvidas sobre esta página vão nas [issues do repositório](https://github.com/Canhao43/financas-com-ia/issues).
