# Deploy / Operação — CheckFood / PagFood

Servidor (desde 13/12/2026): `srv2251927`, o mesmo do Checkautomate e do PDV web · nginx 1.28 · PHP 8.5-FPM, num pool
próprio (`[checkfood]`, que roda como o usuário `checkfood` e não lê os arquivos do Checkautomate) · MariaDB · **sem
Redis** (cache e sessão no banco). Raiz do projeto: `/var/www/checkfood`. Quem instala é o
`infrastructure/mudanca/instalar-pagfood.sh` do repositório checkautomate (o site do nginx e o pool ficam ao lado dele,
em `infrastructure/mudanca/pagfood/`). O servidor antigo (72.61.46.146, `pagfood.online`) saiu; o domínio antigo não veio.

## Como cada parte é servida

### Backend + apps de loja — vhost `pagfood.checkautomate.tech` (HTTPS)
Arquivo: `/etc/nginx/sites-available/checkfood`. Serve, na mesma origem:

| Caminho | Origem |
|---|---|
| `/api` | Laravel (`api/public`, pool `[checkfood]` do php8.5-fpm) |
| `/storage` | `api/storage/app/public` (imagens) |
| `/admin/` | `frontend/apps/admin/dist` |
| `/garcom/` | `frontend/apps/garcom/dist` |
| `/cozinha/` | `frontend/apps/cozinha/dist` |
| `/caixa/` | `frontend/apps/caixa/dist` |
| `/produto` | `frontend/site/` — vitrine de produto, estática (snippet `deploy/vitrine.nginx.conf`) |
| `/` (catch-all) | `frontend/apps/cliente/dist` |

Cada app: `location /<app>/assets/` (cache 1 ano) + `location /<app>` (HTML, `try_files ... /<app>/index.html`, no-cache).

### App plataforma (super admin) — porta dedicada
Servido em **https://pagfood.checkautomate.tech:8088/** por um `server` block separado, com o certificado do `pagfood.checkautomate.tech` (até 12/2026, pelo IP do servidor antigo e com certificado self-signed). `base` do Vite é `/`. Artefatos em `deploy/` (ver abaixo).

## Vitrine de produto (`/produto`)

Página de vendas pública em **https://pagfood.checkautomate.tech/produto**, no mesmo formato da vitrine do CheckAutomate. É HTML/CSS puro em `frontend/site/` (`index.html`, `favicon.svg`, `og-pagfood.png` 1200×630 para o preview no WhatsApp/Instagram) — **sem build**: editou, está no ar. As cores são uma cópia local dos tokens do PagFood, de propósito, para a vitrine não quebrar quando os apps mudarem.

Publicação (uma vez, como root):
```bash
bash /var/www/checkfood/deploy/setup-vitrine.sh
```
O script copia `deploy/vitrine.nginx.conf` para `/etc/nginx/snippets/checkfood-vitrine.conf`, insere o `include` no vhost `checkfood` antes do bloco do app cliente (com backup `checkfood.bak-vitrine-<data>` em `sites-available`), roda `nginx -t` — restaurando o backup se falhar — e recarrega. É idempotente.

O CTA aponta para o WhatsApp `5591984211468` (atributo `data-whatsapp`, 3 ocorrências em `index.html`). Não há demonstração pública ainda: quando houver, entra como seção própria, como no CheckAutomate.

## Build dos apps de frontend

```bash
cd /var/www/checkfood/frontend/apps/<app>   # admin | garcom | cozinha | caixa | cliente | plataforma
npm install        # 1ª vez
npm run build      # gera dist/ (o nginx serve o dist/)
```
Não é preciso recarregar o nginx para arquivos estáticos — o novo `dist/` já passa a ser servido. Cada app lê a URL da API de `VITE_API_URL` no `.env` do próprio app (padrão: `https://pagfood.checkautomate.tech/api`; o `instalar-pagfood.sh` passa o valor na compilação).

## Deploy do app plataforma (porta 8088)

Artefatos versionados em `/var/www/checkfood/deploy/`:

| Arquivo | Destino | Função |
|---|---|---|
| `plataforma.nginx.conf` | `/etc/nginx/sites-available/checkfood-plataforma` | server block 8088 ssl http2 → `plataforma/dist` |
| `certs/plataforma.crt` / `.key` | — | certificado self-signed do IP do servidor antigo (não se usa mais) |
| `checkfood-scheduler.cron` | `/etc/cron.d/checkfood-scheduler` | agendador do Laravel |
| `setup-plataforma.sh` | — | aplica tudo (rodar como root) |

**Aplicar (como root):**
```bash
bash /var/www/checkfood/deploy/setup-plataforma.sh
```
O script: copia cert → instala/ativa o vhost → `nginx -t` → `reload` → `ufw allow 8088/tcp` → instala o cron. Aborta no 1º erro.

> ⚠️ Observações da 1ª tentativa: nginx 1.24 **não** aceita `http2 on;` (corrigido para `listen 8088 ssl http2;`); e colar comandos longos no terminal pode "comer" os `&&` — por isso o `setup-plataforma.sh` (um comando só).

## Uploads de imagem (`/storage`)

Fotos de produto e logo do restaurante vão para `api/storage/app/public/` (`products/`, `logos/`) e são servidas em `/storage` pelo symlink `api/public/storage` (`php artisan storage:link`, uma vez só).

⚠️ **Essas pastas precisam ser graváveis pelo grupo.** O php-fpm roda como `www-data`, mas o deploy/CLI (`artisan`, builds) roda como `checkfood` — e o cron do scheduler, como `www-data`. Uma pasta criada por um dos dois nasce somente-leitura para o outro. Por isso `api/storage/app/public` tem setgid e grupo `www-data` (`2775`):

```bash
chmod -R g+w /var/www/checkfood/api/storage/app/public
```

O disco `public` em `config/filesystems.php` declara `permissions` (dir `0775`, file `0664`) para que subpastas novas já nasçam certas. Como toda mudança de config em produção, **só vale depois de `php artisan config:cache`**.

> Sem a permissão de grupo o upload falha **em silêncio**: o disco usa `'throw' => false`, então `store()` devolve `false` sem exceção e sem log — e o que ia para o banco era a string `/storage/`, com a API respondendo 200. `AdminProductController::uploadImage` e `AdminRestaurantController::uploadLogo` hoje tratam esse retorno: respondem 500 e registram em `storage/logs/` o diretório que recusou a escrita. Se um upload disser que salvou e a foto não aparecer, confira estas permissões antes de qualquer outra coisa.

## Config de produção / cache

`api/.env` deve estar em produção: `APP_ENV=production` e `APP_DEBUG=false` (com debug ligado, qualquer erro 500 vaza stack trace, queries e trechos do `.env` — incluindo credenciais).

A config de produção fica **cacheada** em `bootstrap/cache/`:
```bash
cd /var/www/checkfood/api
php artisan config:cache    # gera bootstrap/cache/config.php
php artisan route:cache     # gera bootstrap/cache/routes-v7.php
```

> ⚠️ **Com o cache ativo, alterar o `.env` NÃO tem efeito** até rodar de novo `php artisan config:cache` (ou `php artisan config:clear` para voltar a ler o `.env` direto). Sempre que editar o `.env` em produção, rode `config:cache` em seguida.

Conferir em runtime: `php artisan tinker --execute="echo app()->environment().' debug='.var_export(config('app.debug'),true);"` → deve mostrar `production debug=false`.

## Agendador / cron (mensalidades)

`/etc/cron.d/checkfood-scheduler` roda, como `checkfood` (no servidor antigo era `www-data`), a cada minuto:
```
* * * * * checkfood cd /var/www/checkfood/api && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```
O scheduler do Laravel (`api/routes/console.php`) dispara `billing:check-overdue` **diariamente às 03:00 (horário de Brasília — fuso fixo do app)**, que suspende restaurantes com mensalidade vencida (`is_active=false`). Sem esse cron, a auto-suspensão não ocorre.

Verificar: `cd /var/www/checkfood/api && php artisan schedule:list`.

## Firewall

```bash
sudo ufw allow 8088/tcp
# Recomendado (HTTP/HTTPS por IP, painel sensível): restringir ao seu IP/VPN
# sudo ufw allow from SEU_IP to any port 8088 proto tcp
```
Se houver firewall no painel da VPS, abrir a 8088 lá também.

## Migrations aplicadas nesta entrega

```
2026_05_24_000001_add_deployment_to_restaurants      (deployment_mode, frontend_url)
2026_05_24_000002_create_subscriptions_table
2026_05_24_000003_create_subscription_payments_table
```
`users.restaurant_id` já era nullable (super admin não precisou de migration).

## Credenciais

| Acesso | URL | Login | Senha |
|---|---|---|---|
| Super admin | https://pagfood.checkautomate.tech:8088/ | `super@pagfood.online` (e-mail) | gerada na instalação: `/root/mudanca/segredos/pagfood-super-admin` |

No servidor novo não há demonstração: o `DatabaseSeeder` não roda, porque traz senhas conhecidas (`super@1234`, `admin123`).

Staff loga **só com telefone + senha** (sem código de restaurante). Trocar as senhas padrão.

## Pendências / atenção

- ✅ **`APP_ENV=production` + `APP_DEBUG=false`** (corrigido em 2026-06-04). Ver "Config de produção / cache" abaixo.
- **Sem `config/cors.php`** → CORS default `*`. O app plataforma (porta 8088, outra origem) chama a API em `pagfood.checkautomate.tech`; funciona com `*`. Restringir origens se desejar.
- Confirmar que `setup-plataforma.sh` foi executado com sucesso (`nginx -t` ok + `schedule:list` mostrando `billing:check-overdue`).
- Rebuild dos apps após cada alteração de frontend.
