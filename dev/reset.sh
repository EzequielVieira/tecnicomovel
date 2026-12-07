#!/bin/sh
# Recria do zero o ambiente de TESTE deste projeto, com os dados de dev/seed.php.
# Para um segundo ambiente ao lado do primeiro:
#   COMPOSE_PROJECT_NAME=glpi-tecnicomovel-2 GLPI_PORT=8096 sh dev/reset.sh
set -e
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"
url="http://localhost:${GLPI_PORT:-8095}"
glpi="docker compose exec -T -u www-data glpi"
docker compose down -v
docker compose up -d
echo "Aguardando a instalação do GLPI..."
until [ "$(curl -s -o /dev/null -w '%{http_code}' "$url/")" = 200 ]; do sleep 2; done
for plugin in templateforms tecnicomovel; do
    $glpi test -f "plugins/$plugin/setup.php" </dev/null || continue
    $glpi php bin/console plugin:install -u glpi -n "$plugin" </dev/null
    $glpi php bin/console plugin:activate -n "$plugin" </dev/null
done
$glpi php plugins/tecnicomovel/dev/seed.php "$url" </dev/null
$glpi php front/cron.php --force RecurrentItems </dev/null
