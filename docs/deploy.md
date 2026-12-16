# Deploy

Como o app roda em produção, e como subir, fazer backup, restaurar e atualizar. Tudo é gratuito: uma VM do Always Free da Oracle Cloud e a rede do Tailscale, que dá o HTTPS. Nada fica aberto na internet, nem a tela de login: só os aparelhos na rede do Tailscale chegam ao app ([0030](decisoes/0030-acesso-so-pelo-tailscale.md)).

## O que roda

```
   celular ou PC com o Tailscale ligado
                     │  https://financas.SEU-TAILNET.ts.net
                     │  (pela rede do Tailscale, cifrada)
┌─ VM Oracle Always Free (São Paulo) ───────────────────────┐
│  tailscale serve   HTTPS com o certificado do Tailscale   │
│        └─► 127.0.0.1:8080 (só dentro da VM)               │
│  app         FrankenPHP: Caddy + PHP, só HTTP             │
│  agendador   php artisan schedule:work                    │
│                ├─ todo dia às 03:00: backup:criar         │
│                └─ às 16:30: openfinance:sincronizar       │
│                                                           │
│  volume "dados": central.sqlite · usuario-N.sqlite        │
│                  (um por pessoa) · backups/ · rclone.conf │
└────────────────────┼──────────────────────────────────────┘
                     │  cifrado com age, enviado pelo rclone
                     ▼
              Google Drive (pasta financas-backups)
```

Os dois serviços usam a mesma imagem, `ghcr.io/canhao43/financas-com-ia`. O CI a publica a cada merge no `main`, depois de subi-la como em produção e testar de fora: o site responde só no `127.0.0.1`, com os cabeçalhos de segurança, a migration roda, um backup de verdade abre com a chave privada, e esse backup é restaurado ([`imagem.yml`](../.github/workflows/imagem.yml)).

**O risco de ser grátis:** a Oracle pode recuperar uma VM do Always Free que fique ociosa por 7 dias (CPU e rede abaixo de 20%), e um app de poucas pessoas fica assim quase sempre. Por isso o backup sai do servidor todo dia: se a VM sumir, o pior caso é o site fora do ar até recriar a VM e restaurar o backup da madrugada (passos 1 a 4), não dado perdido.

## Antes de começar

- **Conta na Oracle Cloud**, no plano Always Free, com **São Paulo** como região inicial. Ela não muda depois, e a VM grátis só pode ser criada nela. **Não faça upgrade da conta** para Pay As You Go: na conta grátis, a Oracle não tem como cobrar nada.
- **Conta no Tailscale** ([tailscale.com](https://tailscale.com), entra com a conta do Google), no plano pessoal, grátis. No painel ([login.tailscale.com](https://login.tailscale.com/admin/dns)), em _DNS_, o MagicDNS e os _HTTPS Certificates_ precisam estar ligados. Em conta nova, os dois já vêm ligados.
- **O Tailscale no celular e no PC**, com a mesma conta: o app da loja no celular, e `winget install Tailscale.Tailscale` no PC.
- **No seu PC:** uma chave SSH só para este servidor, e o `age` e o `rclone` para o backup.

```bash
ssh-keygen -t ed25519 -f ~/.ssh/financas -C financas
winget install FiloSottile.age Rclone.Rclone
```

## 1. Criar a VM

No console da Oracle, em _Compute → Instances → Create instance_:

| Campo        | Valor                                                                                              |
| ------------ | -------------------------------------------------------------------------------------------------- |
| Image        | **Canonical Ubuntu 26.04 ou 24.04**: a normal, não a Minimal                                       |
| Shape        | **VM.Standard.E2.1.Micro** (AMD, "Always Free-eligible"). Não use Ampere: a imagem do app é só x86 |
| Networking   | Criar uma VCN nova, com sub-rede pública, e marcar _Assign a public IPv4 address_                  |
| Add SSH keys | Colar o conteúdo de `~/.ssh/financas.pub`                                                          |
| Boot volume  | O padrão (50 GB, dentro dos 200 GB grátis)                                                         |

**Confira o shape antes de criar.** O formulário pode vir com outro shape escolhido, como o VM.Standard.E3.Flex, que é pago: ele gasta o crédito do teste, e a VM é apagada quando o teste acaba. A E2.1.Micro fica em _Change shape → Virtual machine → Specialty and previous generation_, e o resumo da instância precisa mostrar "Always Free-eligible". Escolha a imagem antes do shape, porque trocar a imagem pode trocar o shape. Depois de criar, o shape aparece nos detalhes da instância.

**Não abra porta nenhuma** na rede da Oracle. Ela vem só com o SSH (porta 22), e o firewall da VM também. O site chega pelo Tailscale, que sai da VM para a internet e não precisa de porta de entrada.

## 2. Preparar o servidor

```bash
ssh -i ~/.ssh/financas ubuntu@IP-DA-VM
```

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y unattended-upgrades   # atualizações de segurança automáticas

# SSH só com chave (a imagem já vem assim; isto garante).
echo 'PasswordAuthentication no' | sudo tee /etc/ssh/sshd_config.d/00-so-chave.conf
sudo systemctl reload ssh

# Memória de troca: 1 GB de RAM é justo para o Docker, o site e o agendador juntos.
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab

# Docker, pelo repositório oficial.
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" \
  | sudo tee /etc/apt/sources.list.d/docker.list
sudo apt update && sudo apt install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin
sudo usermod -aG docker "$USER"   # saia e entre de novo para valer

# Tailscale, pelo instalador oficial. O "up" mostra um link: abra no PC e entre com a sua conta.
curl -fsSL https://tailscale.com/install.sh | sh
sudo tailscale up --hostname=financas
```

**A chave da VM no Tailscale vence em 180 dias**, e aí o servidor sai da rede até alguém entrar de novo. No painel do Tailscale, em _Machines_, abra o menu `⋯` da máquina `financas` e escolha _Disable key expiry_.

## 3. Subir o app

```bash
sudo mkdir -p /opt/financas && sudo chown "$USER" /opt/financas && cd /opt/financas
base=https://raw.githubusercontent.com/Canhao43/financas-com-ia/main/deploy
curl -fsSLO "$base/compose.yaml"
curl -fsSLO "$base/atualizar.sh" && chmod +x atualizar.sh
curl -fsSL -o .env "$base/.env.producao.example" && chmod 600 .env

docker run --rm ghcr.io/canhao43/financas-com-ia php artisan key:generate --show
nano .env   # cole a chave em APP_KEY

docker compose up -d --wait
sudo tailscale serve --bg 8080
```

O último comando responde com o endereço do app, `https://financas.SEU-TAILNET.ts.net`, e continua valendo depois de reiniciar a VM. Se ele pedir para ligar o HTTPS, abra o link que aparece e confirme. Ponha o endereço em `APP_URL` no `.env`, porque as passkeys valem só para esse nome, e recrie os containers:

```bash
nano .env && docker compose up -d --wait
docker compose exec app php artisan usuario:criar   # cada pessoa do app, com o banco dela
docker compose exec app php artisan usuario:ia seu@email.com ligada         # a IA começa desligada
docker compose exec app php artisan openfinance:configurar --usuario=seu@email.com   # se usar o Open Finance
```

Com o Tailscale ligado no celular ou no PC, abra `https://financas.SEU-TAILNET.ts.net`, entre e ative a autenticação em dois fatores em _Configurações → Segurança_. Os códigos de recuperação vão para o mesmo lugar da chave do backup. O painel vai avisar que nenhum backup deu certo ainda: é o passo seguinte.

**Outra pessoa da família:**

1. No painel do Tailscale, em _Machines_, abra o menu `⋯` da máquina `financas`, escolha _Share_ e mande o convite para o e-mail dela. É o compartilhamento da máquina, não o convite para a sua rede: ela enxerga só o servidor do app, e não os seus outros aparelhos.
2. Ela cria a conta dela no Tailscale, instala o app no celular e aceita o convite.
3. No servidor, `usuario:criar` cria a pessoa dela. A IA dela começa desligada, e o `openfinance:configurar --usuario=e-mail-dela` guarda as chaves da Application dela.

## 4. Backup

**A chave.** No seu PC, nunca no servidor:

```bash
age-keygen -pq=false -o financas-backup.key
```

O `-pq=false` pede a chave clássica. Desde a versão 1.3, o `age-keygen` gera por padrão uma chave pós-quântica (`age1pq1...`), e o `age` da imagem, que vem do Debian, ainda não sabe cifrar para ela: o backup falharia. O comando mostra a chave pública (`age1...`), que vai em `BACKUP_CHAVE_PUBLICA` no `.env` do servidor. O arquivo `financas-backup.key` é a chave privada: guarde no gerenciador de senhas e numa cópia fora do PC. **Sem ele, nenhum backup abre.** E é por ele não estar no servidor que quem invadir o servidor também não abre os backups.

**O acesso ao Drive.** O rclone precisa de um client OAuth seu. O dele, compartilhado por todo mundo, está sendo aposentado em 2026 e já responde `Erro 403: rate_limit_exceeded`. Na conta Google dos backups, em [console.cloud.google.com](https://console.cloud.google.com), sem cartão:

1. Crie um projeto (`financas-backup`) e ative nele a **Google Drive API** (_APIs e serviços → Biblioteca_).
2. Em [_Google Auth Platform_](https://console.cloud.google.com/auth/overview), configure a tela de consentimento: público **Externo**, com o seu e-mail como suporte e contato. Em _Branding_, a página inicial é `https://github.com/Canhao43/financas-com-ia`, a política de privacidade é `https://github.com/Canhao43/financas-com-ia/blob/main/docs/privacidade.md` e o domínio autorizado é `github.com`.
3. Em _Acesso a dados_, adicione só o escopo `.../auth/drive.file`. Em _Público-alvo_, ponha o seu e-mail como usuário de teste e clique em **Publicar app**. Em teste, a autorização vence em 7 dias e o backup para. Com o `drive.file`, publicar não pede verificação do Google.
4. Em _Clientes_, crie um client do tipo **App para computador** e guarde o ID e o segredo junto com a chave do backup.

**O destino.** No servidor:

```bash
docker compose exec agendador rclone config
```

Crie um remoto novo (`n`) chamado `gdrive`, do tipo `drive`. Preencha client_id e client_secret com os do seu client e escolha o **scope `drive.file`**: com ele, o servidor só enxerga os arquivos que ele mesmo criou, e o resto do seu Drive fica fora de alcance. Recuse a configuração avançada e, quando perguntar se pode abrir o navegador, responda `n`. Ele mostra um comando `rclone authorize "drive" "..."`: rode esse comando no seu PC, autorize no navegador e cole a resposta de volta no servidor.

**O teste.** Com `BACKUP_CHAVE_PUBLICA` e `BACKUP_DESTINO=gdrive:financas-backups` no `.env`:

```bash
docker compose up -d --wait   # recria os containers com o .env novo
docker compose exec agendador php artisan backup:criar
```

A resposta é `Backup financas-AAAA-MM-DD-HHMMSS.tar.age enviado (N KB).`, e o arquivo aparece na pasta `financas-backups` do Drive. A partir daí ele roda sozinho todo dia às 3h, e o painel avisa se o último que deu certo passar de 36 horas.

## 5. Restaurar

Backup que nunca foi restaurado é só uma suposição. Faça o ensaio logo depois do passo 4, e de novo a cada alguns meses.

**Abrir um backup**, no seu PC, com o `.age` baixado do Drive:

```bash
age -d -i financas-backup.key -o financas.tar financas-AAAA-MM-DD-HHMMSS.tar.age
mkdir restaurado && tar -xf financas.tar -C restaurado
```

Na pasta `restaurado` ficam o `central.sqlite` (quem entra no app) e um `usuario-N.sqlite` por pessoa (o dado financeiro dela; o N é o `id` na tabela `users` do central). Cada um abre em qualquer leitor de SQLite (o DB Browser for SQLite, por exemplo).

**Pôr de volta no servidor**, com o `financas.tar` já copiado para `/opt/financas` (`scp -i ~/.ssh/financas financas.tar ubuntu@IP-DA-VM:/opt/financas/`):

```bash
docker compose stop
docker compose run --rm --no-deps -T agendador \
  sh -c 'rm -f /dados/*.sqlite /dados/*.sqlite-wal /dados/*.sqlite-shm && tar -x -C /dados' < financas.tar
docker compose up -d --wait
rm financas.tar
```

Os dois cuidados do segundo comando: apagar os bancos em uso com o `-wal` e o `-shm` deles, que o SQLite tentaria aplicar por cima dos restaurados, e gravar pelo container, como o usuário do app (com `docker cp`, os arquivos ficariam do root e o app não conseguiria escrever neles). O pacote volta inteiro: o central e o banco de cada pessoa são do mesmo instante.

## 6. Atualizar

Depois de cada merge no `main`, o CI publica a imagem nova. No servidor:

```bash
/opt/financas/atualizar.sh
```

O script faz um backup antes de tudo (se o backup falhar, não atualiza), baixa a imagem, recria os containers e espera o site responder. As migrations rodam na subida.

**Voltar para uma versão anterior:** cada imagem também é publicada com o hash do commit (`sha-1a2b3c4`, na aba _Packages_ do GitHub).

```bash
VERSAO=sha-1a2b3c4 docker compose up -d --wait
```

Se a versão nova estragou dados com uma migration, restaure também o backup que o `atualizar.sh` fez antes dela (passo 5).

## Quando algo dá errado

| Sintoma                           | Onde olhar                                                                                                                                                                                                                                                             |
| --------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Qualquer erro                     | `docker compose logs -f app` ou `agendador`                                                                                                                                                                                                                            |
| O endereço não abre               | O Tailscale do aparelho está desligado, ou o servidor saiu da rede (_Machines_, no painel do Tailscale). No servidor, `sudo tailscale serve status` tem que mostrar o proxy para `http://127.0.0.1:8080`; se não mostrar, rode de novo o `tailscale serve` do passo 3  |
| A Oracle parou ou apagou a VM     | Parada: religar no console. Apagada: apagar a máquina antiga em _Machines_, no painel do Tailscale, refazer os passos 1 a 4 e restaurar o backup mais recente do Drive (passo 5). Com o mesmo nome, `financas`, o endereço continua o mesmo                            |
| O painel avisa de backup atrasado | O aviso traz a última falha. Para ver de novo: `docker compose exec agendador php artisan backup:criar`                                                                                                                                                                |
| Esqueceu a senha                  | Não há servidor de e-mail configurado, então o "Esqueci a senha" não envia nada. Pelo servidor: `docker compose exec app php artisan tinker` e, dentro dele, `App\Models\User::where('email', 'seu@email.com')->firstOrFail()->update(['password' => 'a senha nova'])` |
| Perdeu o celular do 2FA           | Os códigos de recuperação mostrados quando o 2FA foi ativado                                                                                                                                                                                                           |
