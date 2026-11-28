#!/bin/bash
# STO-N52 — crea l'istantanea e il manifest di un rilascio, poi invia il carico al server.
# Uso (Git Bash): bash mkmanifest.sh <Dx> <ambiente> <percorso relativo a wp-content>...
#   copia i file da ../wp-content/ in releases/<Dx>/wp-content/, legge gli MD5 attuali sul server ("prima", NEW se
#   il file non c'è), calcola quelli nuovi ("dopo"), scrive <Dx>.manifest e invia deploy/ e test/ in ~/sto-n52-payload/.
set -euo pipefail
DX="$1"; ENV="$2"; shift 2
BASE="$(cd "$(dirname "$0")/.." && pwd)"
SSH=(/c/Windows/System32/OpenSSH/ssh.exe -i 'C:\Users\abyss\.ssh\ID-55008200' -p 18765 -o BatchMode=yes u14-m8gd0jcnfdov@ssh.sterlinaoro.it)
REL="$BASE/deploy/releases/$DX/wp-content"; OUT="$BASE/deploy/$DX.manifest"
: > "$OUT"
for p in "$@"; do
	mkdir -p "$REL/$(dirname "$p")"; cp "$BASE/wp-content/$p" "$REL/$p"
	after=$(md5sum "$REL/$p" | cut -d' ' -f1)
	before=$("${SSH[@]}" "f=\$HOME/www/$ENV/public_html/wp-content/$p; if [ -f \"\$f\" ]; then md5sum \"\$f\" | cut -d' ' -f1; else echo NEW; fi")
	echo "$p $before $after" >> "$OUT"
done
cat "$OUT"
tar -C "$BASE" -cf - deploy test | "${SSH[@]}" 'mkdir -p ~/sto-n52-payload && tar -xf - -C ~/sto-n52-payload'
echo "carico inviato in ~/sto-n52-payload"
