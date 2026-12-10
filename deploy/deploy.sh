#!/usr/bin/env bash
# Rilascio del servizio su SiteGround via SSH.
# Uso: deploy/deploy.sh <prova|produzione> [--conferma-produzione] [--branch <nome>] [--dry-run]
# Variabili (con valori predefiniti): SSH_BIN, SSH_KEY, SSH_USER, SSH_HOST, SSH_PORT, PHP_BIN, COMPOSER_PHAR, REPO_BRANCH
set -euo pipefail

SSH_BIN="${SSH_BIN:-/c/Windows/System32/OpenSSH/ssh.exe}"
SSH_KEY="${SSH_KEY:-C:/Users/abyss/.ssh/ID-55008200}"
SSH_USER="${SSH_USER:-u14-m8gd0jcnfdov}"
SSH_HOST="${SSH_HOST:-ssh.sterlinaoro.it}"
SSH_PORT="${SSH_PORT:-18765}"
PHP_BIN="${PHP_BIN:-/usr/local/bin/php84}"
COMPOSER_PHAR="${COMPOSER_PHAR:-\$HOME/bin/composer.phar}"
BRANCH="${REPO_BRANCH:-main}"

usage() { echo "Uso: $0 <prova|produzione> [--conferma-produzione] [--branch <nome>] [--dry-run]" >&2; exit 2; }

[ $# -ge 1 ] || usage
ENV_NAME="$1"; shift
CONFERMA=0; DRY=0
while [ $# -gt 0 ]; do
  case "$1" in
    --conferma-produzione) CONFERMA=1 ;;
    --dry-run) DRY=1 ;;
    --branch) [ $# -ge 2 ] || usage; BRANCH="$2"; shift ;;
    *) usage ;;
  esac
  shift
done

case "$ENV_NAME" in
  prova) SITE="api-prova.sterlinaoro.it" ;;
  produzione)
    SITE="api.sterlinaoro.it"
    if [ "$CONFERMA" -ne 1 ]; then
      echo "Rifiutato: il rilascio in produzione richiede l'ok esplicito del titolare. Aggiungi --conferma-produzione solo dopo averlo ottenuto." >&2
      exit 1
    fi ;;
  *) usage ;;
esac

# Il nome del ramo finisce in un comando remoto: ammessi solo caratteri sicuri.
case "$BRANCH" in
  *[!A-Za-z0-9._/-]*|"") echo "Nome ramo non valido." >&2; exit 2 ;;
esac

APP_DIR="\$HOME/www/${SITE}/app"
HEALTH_URL="https://${SITE}/v1/health"

read -r -d '' REMOTE <<REMOTE_EOF || true
set -euo pipefail
cd ${APP_DIR}
git fetch origin
git reset --hard origin/${BRANCH}
# </dev/null: questo script arriva da stdin (bash -s) e composer non deve consumarne il resto.
${PHP_BIN} ${COMPOSER_PHAR} install --no-dev --optimize-autoloader --no-interaction </dev/null
# Via la configurazione in cache della versione precedente: le migrazioni devono leggere il .env attuale.
${PHP_BIN} artisan config:clear
${PHP_BIN} artisan migrate --force
${PHP_BIN} artisan config:cache
# La configurazione in cache contiene tutti i segreti del .env: leggibile solo dal proprietario.
chmod 600 bootstrap/cache/config.php
${PHP_BIN} artisan route:cache
echo "Commit rilasciato: \$(git rev-parse --short HEAD)"
echo "GET /v1/health:"
SALUTE_OK=1
curl -fsS -A "okhttp/4.12.0" -w "\nHTTP %{http_code}\n" --max-time 20 ${HEALTH_URL} || SALUTE_OK=0
if [ "\$SALUTE_OK" -eq 1 ]; then
  echo "Rilascio completato: /v1/health risponde."
else
  echo "ERRORE: rilascio applicato ma GET /v1/health non è riuscita (errore HTTP o servizio non raggiungibile)."
  echo "Controllare storage/logs/laravel.log; se serve, rollback come da docs/rilascio.md §7."
  exit 1
fi
REMOTE_EOF

SSH_CMD=("$SSH_BIN" -i "$SSH_KEY" -p "$SSH_PORT" -o IdentitiesOnly=yes "${SSH_USER}@${SSH_HOST}")

echo "Ambiente: ${ENV_NAME} (${SITE}), ramo: ${BRANCH}"
if [ "$DRY" -eq 1 ]; then
  echo "[dry-run] ${SSH_CMD[*]} bash -s"
  echo "[dry-run] comandi remoti:"
  echo "$REMOTE" | sed 's/^/    /'
  exit 0
fi

echo "$REMOTE" | "${SSH_CMD[@]}" bash -s
