#!/bin/bash
# STO-N52 — rilascio dei file di un manifest dal carico ~/sto-n52-payload/deploy/releases/<Dx>/wp-content/.
# Uso (da Windows): ssh … 'bash -s' < sto-n52-deploy.sh <ambiente> <Dx> [apply | rollback <cartella backup>]
#   ambiente: staging27.sterlinaoro.it | sterlinaoro.it
#   senza "apply" è un dry-run: controlla e stampa, non scrive nulla.
# Manifest ~/sto-n52-payload/deploy/<Dx>.manifest, una riga per file:
#   <percorso relativo a wp-content> <md5 prima | NEW> <md5 dopo>
# Garanzie: MD5 di partenza e del carico controllati, php -l sui .php, token_get_all(TOKEN_PARSE) su functions.php,
# backup in uploads/sto-backups/ prima di scrivere, scrittura atomica (temp + mv), rilettura degli MD5,
# ripristino automatico se una scrittura non torna, svuotamento della cache.
set -euo pipefail
ENV="${1:-}"; DX="${2:-}"; MODE="${3:-dry}"; RB="${4:-}"
case "$ENV" in staging27.sterlinaoro.it|sterlinaoro.it) ;; *) echo "ambiente non valido: $ENV"; exit 1;; esac
[[ "$DX" =~ ^D[0-9]+$ ]] || { echo "rilascio non valido: $DX"; exit 1; }
case "$MODE" in dry|apply|rollback) ;; *) echo "modo non valido: $MODE"; exit 1;; esac
ROOT="$HOME/www/$ENV/public_html"; WPC="$ROOT/wp-content"
P="$HOME/sto-n52-payload"; MAN="$P/deploy/$DX.manifest"; SRC="$P/deploy/releases/$DX/wp-content"
md5() { md5sum "$1" | cut -d' ' -f1; }
purge() { (cd "$ROOT" && wp sg purge 2>&1 | tail -1) || true; }
safe_rel() { case "$1" in ''|/*|*..*) return 1;; *) return 0;; esac; }

# I backup stanno sotto uploads, raggiungibile via web: la cartella si crea (se manca) e si chiude con un .htaccess
# (Apache 2.4) e un index.html vuoto, senza sovrascrivere quelli già presenti. Si chiama ogni volta che la si usa.
proteggi_backup() {
	local d="$WPC/uploads/sto-backups"
	mkdir -p "$d"
	[ -f "$d/.htaccess" ] || printf 'Require all denied\n' > "$d/.htaccess"
	[ -f "$d/index.html" ] || : > "$d/index.html"
}

restore() {  # $1 = cartella di backup
	local b="$1" f
	if [ -d "$b/files" ]; then
		# niente process substitution: sul server /dev/fd non esiste
		(cd "$b/files" && find . -type f) | while IFS= read -r f; do
			f="${f#./}"; safe_rel "$f" || continue
			cp -p "$b/files/$f" "$WPC/$f.n52tmp" && mv -f "$WPC/$f.n52tmp" "$WPC/$f" && echo "ripristinato $f"
		done
	fi
	if [ -f "$b/NEW-FILES.txt" ]; then
		while IFS= read -r f; do
			safe_rel "$f" || continue
			if [ -f "$WPC/$f" ]; then rm -f -- "$WPC/$f" && echo "cancellato $f (era nuovo)"; fi
		done < "$b/NEW-FILES.txt"
	fi
}

if [ "$MODE" = rollback ]; then
	[ -n "$RB" ] && [ -d "$RB" ] || { echo "cartella di backup non valida: $RB"; exit 1; }
	case "$RB" in "$WPC/uploads/sto-backups/n52-$DX-"*) ;; *) echo "non è un backup di $DX in questo ambiente: $RB"; exit 1;; esac
	proteggi_backup
	restore "$RB"; purge; echo "rollback di $DX completato"; exit 0
fi

[ -f "$MAN" ] || { echo "manifest mancante: $MAN"; exit 1; }
echo "== $DX su $ENV ($MODE)"
ERR=0; TODO=0
while read -r path before after; do
	{ [ -z "${path:-}" ] || [ "${path:0:1}" = "#" ]; } && continue
	safe_rel "$path" || { echo "ERRORE percorso non ammesso: $path"; ERR=1; continue; }
	s="$SRC/$path"; d="$WPC/$path"
	if [ ! -f "$s" ]; then echo "ERRORE $path: manca nel carico"; ERR=1; continue; fi
	sm=$(md5 "$s"); [ "$sm" = "$after" ] || { echo "ERRORE $path: carico $sm, atteso $after"; ERR=1; }
	if [ -f "$d" ]; then cur=$(md5 "$d"); else cur=NEW; fi
	if [ "$cur" = "$after" ]; then st="già al nuovo"
	elif [ "$cur" = "$before" ]; then st="da aggiornare ($cur → $after)"; TODO=1
	else st="DIVERSO: attuale $cur, atteso $before"; ERR=1; fi
	case "$path" in *.php) php -l "$s" >/dev/null 2>&1 || { echo "ERRORE $path: php -l"; ERR=1; };; esac
	case "$path" in */functions.php)
		php -r 'try { token_get_all(file_get_contents($argv[1]), TOKEN_PARSE); } catch (ParseError $e) { fwrite(STDERR, $e->getMessage()."\n"); exit(1); }' "$s" \
			|| { echo "ERRORE $path: token_get_all"; ERR=1; };;
	esac
	printf '%-62s %s\n' "$path" "$st"
done < "$MAN"

[ "$ERR" -eq 0 ] || { echo "controlli falliti: mi fermo, nessuna scrittura"; exit 1; }
[ "$TODO" -eq 1 ] || { echo "già applicato: niente da fare"; exit 0; }
[ "$MODE" = apply ] || { echo "--- dry-run: nessuna scrittura"; exit 0; }

TS=$(date -u +%Y%m%d-%H%M%S); B="$WPC/uploads/sto-backups/n52-$DX-${ENV%%.*}-$TS"
proteggi_backup
mkdir -p "$B/files"; : > "$B/NEW-FILES.txt"; cp "$MAN" "$B/"
FAILW=0
while read -r path before after; do
	{ [ -z "${path:-}" ] || [ "${path:0:1}" = "#" ]; } && continue
	s="$SRC/$path"; d="$WPC/$path"
	if [ -f "$d" ] && [ "$(md5 "$d")" = "$after" ]; then continue; fi
	if [ -f "$d" ]; then mkdir -p "$B/files/$(dirname "$path")"; cp -p "$d" "$B/files/$path"; else echo "$path" >> "$B/NEW-FILES.txt"; fi
	mkdir -p "$(dirname "$d")"; cp "$s" "$d.n52tmp"; mv -f "$d.n52tmp" "$d"
	if [ "$(md5 "$d")" = "$after" ]; then echo "scritto $path"; else echo "ERRORE dopo la scrittura: $path"; FAILW=1; fi
done < "$MAN"
if [ "$FAILW" -eq 1 ]; then echo "scrittura non riuscita: ripristino dal backup"; restore "$B"; purge; exit 1; fi
echo "backup: $B"
purge
echo "$DX applicato su $ENV"
