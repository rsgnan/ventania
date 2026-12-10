#!/usr/bin/env bash
set -e

echo "🚀 Sincronizando alterações do GitHub..."
git checkout -- .
git pull origin main

echo "📦 Atualizando pacotes PHP..."
php8.5 /usr/local/bin/composer install --no-dev --optimize-autoloader

echo "🎨 Compilando Frontend (Vue 3 + Vite)..."
npm install && npm run build

echo "🗄️ Verificando banco de dados PostgreSQL..."
php8.5 artisan migrate --force

echo "⚡ Otimizando cache de produção..."
php8.5 artisan optimize

echo "✅ Deploy concluído com sucesso!"
