#!/usr/bin/env bash
set -euo pipefail

# Impede execução acidental como root (evita quebrar permissões do usuário isolado do CloudPanel)
if [ "$(id -u)" -eq 0 ]; then
    echo "Erro: não execute o deploy.sh como root. Troque para o usuário do site (su - ventania)." >&2
    exit 1
fi

APP_DIR="${APP_DIR:-/home/ventania/htdocs/ventania.magiados7fios.com.br}"
BRANCH="${BRANCH:-main}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.4-fpm}"

cd "$APP_DIR"

# Aborta antes de entrar em manutenção caso exista alguma alteração local não esperada na VPS
if ! git diff --quiet || ! git diff --cached --quiet; then
    echo "Erro: existem alterações locais no repositório da VPS. Verifique com 'git status' antes do deploy." >&2
    exit 1
fi

echo "==> [1/7] Colocando aplicação em modo de manutenção..."
php artisan down --retry=60 --refresh=15 || true

# Garante que a aplicação sempre volte ao ar mesmo se algum passo falhar
cleanup() {
    echo "==> Retirando aplicação do modo de manutenção..."
    php artisan up || true
}
trap cleanup EXIT

echo "==> [2/7] Atualizando código a partir do GitHub ($BRANCH)..."
git pull --ff-only origin "$BRANCH"

echo "==> [3/7] Instalando dependências PHP de produção..."
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

echo "==> [4/7] Instalando dependências Node e compilando frontend..."
npm ci --no-audit --no-fund
npm run build

echo "==> [5/7] Aplicando migrations incrementais..."
php artisan migrate --force

# Garante o link simbólico de imagens caso ainda não exista
if [ ! -L public/storage ]; then
    php artisan storage:link
fi

echo "==> [6/7] Reconstruindo caches de produção..."
php artisan optimize
php artisan queue:restart

echo "==> [7/7] Recarregando PHP-FPM ($PHP_FPM_SERVICE)..."
if sudo -n systemctl reload "$PHP_FPM_SERVICE" 2>/dev/null; then
    echo "    PHP-FPM recarregado com sucesso."
else
    echo "    Aviso: execute 'sudo systemctl reload $PHP_FPM_SERVICE' manualmente se necessário."
fi

echo "==> Deploy concluído com sucesso!"