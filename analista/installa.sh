#!/usr/bin/env bash
# Installa l'analista locale come servizio dell'utente, sul computer che ha Ollama (non sul
# server). Senza sudo. Serve un accesso SSH al server con chiave e senza passphrase da digitare.
#
#   bash analista/installa.sh SERVER MODELLO      es. bash analista/installa.sh server gemma4:12b-it-qat
#   bash analista/installa.sh --rimuovi
set -euo pipefail
QUI="$(cd "$(dirname "$(readlink -f "$0")")" && pwd)"
UNITA="$HOME/.config/systemd/user/milair-analista.service"
if [[ "${1:-}" == --rimuovi ]]; then
  systemctl --user disable --now milair-analista.service || true
  rm -f "$UNITA"; systemctl --user daemon-reload
  echo "rimosso (resta ~/.config/milair-analista.json)"; exit 0
fi
[[ $# -eq 2 ]] || { grep '^#  ' "$0"; exit 1; }
ssh -o BatchMode=yes "$1" true || { echo "!! ssh $1 non entra senza chiedere niente" >&2; exit 1; }
curl -fsS http://127.0.0.1:11434/api/show -d "{\"model\":\"$2\"}" >/dev/null || { echo "!! Ollama non ha il modello $2" >&2; exit 1; }
mkdir -p "$HOME/.config/systemd/user" "$HOME/.local/share/milair-analista"
install -m 755 "$QUI/analista.py" "$HOME/.local/share/milair-analista/analista.py"
CONF="$HOME/.config/milair-analista.json"
[[ -f "$CONF" ]] || echo '{}' > "$CONF"
python3 - "$CONF" "$1" "$2" <<'P'
import json, sys
p, ssh, modello = sys.argv[1:]
c = json.load(open(p)); c.update(ssh=ssh, modello=modello)
json.dump(c, open(p, "w"), indent=2, ensure_ascii=False)
P
cat > "$UNITA" <<U
[Unit]
Description=Analista locale di MilAir ITA
After=network-online.target ollama.service

[Service]
ExecStart=/usr/bin/python3 %h/.local/share/milair-analista/analista.py
Restart=on-failure
RestartSec=60
Nice=10

[Install]
WantedBy=default.target
U
systemctl --user daemon-reload
systemctl --user enable milair-analista.service
systemctl --user restart milair-analista.service
echo "attivo; per vedere che cosa fa: journalctl --user -u milair-analista -f"
