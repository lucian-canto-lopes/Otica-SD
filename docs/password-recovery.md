# Recuperação de senha (PHPMailer + Brevo)

O Ocular envia links de recuperação por e-mail para a conta cadastrada, incluindo proprietários, funcionários e administradores da plataforma. A senha é recriada na interface sem necessidade de acesso à conta.

## Configurar a Brevo

1. Crie uma conta Brevo, autentique o domínio de envio e cadastre o remetente em **Senders, Domains & Dedicated IPs**.
2. Na página **SMTP & API**, copie o login SMTP e gere uma chave SMTP. Use a chave SMTP, e mantenha-a em segredo.
3. No servidor do Ocular, gere a chave privada usada para os links de recuperação:

```bash
openssl rand -hex 32
```

4. Adicione as configurações abaixo ao arquivo privado `.env`. Substitua os valores de exemplo.

```dotenv
PASSWORD_RESET_ENABLED=1
PASSWORD_RESET_BASE_URL=https://ocular.seudominio.com.br
PASSWORD_RESET_KEY=
MAIL_HOST=smtp-relay.brevo.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_EMAIL=contato@seudominio.com.br
MAIL_FROM_NAME=Ocular
```

A URL deve ser a raiz da interface web publicada, inclusive o subdiretório quando houver. Use HTTPS. A configuração é compartilhada pela API e pelo worker. Guarde a chave privada e a chave SMTP fora do Git. A instalação começa com a recuperação desabilitada.

5. Recrie a API e o worker para instalar as dependências e aplicar as migrações:

```bash
docker compose up -d --build api worker
```

Em uma instalação sem Docker, execute `composer install --no-dev` na pasta `app/`, preencha `app/config/local.php`, aplique `php app/migrate.php` e execute o worker continuamente ou pelo agendador (`php app/worker.php --once`).

O e-mail de recuperação pode conter um link sensível de curta duração. Restrinja o acesso aos logs e às prévias transacionais da Brevo e configure sua retenção.

Referências: [configuração de SMTP Brevo](https://help.brevo.com/hc/en-us/articles/7924908994450-Send-transactional-emails-using-Brevo-SMTP) e [gerenciamento de chaves SMTP](https://help.brevo.com/hc/en-us/articles/7959631848850-Create-and-manage-your-SMTP-keys).

## Como funciona

- A tela de login encaminha para `/esqueci-senha` no roteamento da interface. A API aceita `POST forgot_password` com o e-mail e retorna uma mensagem uniforme.
- O worker envia os e-mails pendentes. O link expira 30 minutos após a solicitação, e o banco guarda o hash do token. O envio tem três tentativas e uma retomada automática de tentativas interrompidas.
- A tela `/redefinir-senha` usa `POST reset_password` com o token e a nova senha. O token é de uso único. A operação encerra as sessões em todas as óticas vinculadas à conta, invalida os demais links e registra a auditoria.
- O sistema limita solicitações por endereço IP e por conta, e limita tentativas de redefinição por IP. Caso o usuário tenha mudado a senha ou o e-mail desde a solicitação, o link anterior fica inválido.

## Testar localmente sem uma conta Brevo

Use um projeto Docker isolado com o Mailpit para capturar os e-mails de teste. O serviço SMTP fica restrito à rede local de teste.

```bash
export PASSWORD_RESET_TEST_KEY="$(openssl rand -hex 32)"
docker compose -p ocular-recovery-local -f compose.yaml -f tests/compose.password-recovery.yaml up -d --build db api frontend mailpit
python3 tests/password_recovery_http.py
docker compose -p ocular-recovery-local -f compose.yaml -f tests/compose.password-recovery.yaml down
```

Interface de teste: `http://localhost:18091`. Caixa de e-mails: `http://localhost:18092`. O teste automatizado chama o worker uma vez para enviar os e-mails de cada etapa. Para usar a interface manualmente, inicie também o serviço `worker` com os mesmos arquivos de Compose.
