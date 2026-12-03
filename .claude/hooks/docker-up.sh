#!/usr/bin/env bash
# Hook SessionStart : démarre la stack Docker de dev et rafraîchit les images
# (pull des images + rebuild de l'image php), dans les versions fixées par compose.yaml.
# Journal complet : /tmp/instruments_ti-docker-up.log (côté WSL).

PROJET=/home/webdev/instruments_TI

# Lancé côté Windows (Git-Bash) : on relance ce script dans WSL.
if ! command -v docker >/dev/null 2>&1 || [ ! -d "$PROJET" ]; then
  MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-22.04 --cd "$PROJET" bash .claude/hooks/docker-up.sh 2>&1 | tr -d '\0'
  exit 0
fi

# Contournement du credsStore « desktop.exe » (voir .claude/MEMORY.md).
mkdir -p /tmp/dockercfg
[ -f /tmp/dockercfg/config.json ] || echo '{}' > /tmp/dockercfg/config.json
export DOCKER_CONFIG=/tmp/dockercfg

cd "$PROJET" || exit 0
LOG=/tmp/instruments_ti-docker-up.log
if docker compose up -d --build --pull always --quiet-pull >"$LOG" 2>&1; then
  echo "Stack Docker démarrée et images rafraîchies :"
  docker compose ps --format '{{.Service}}: {{.Status}}'
else
  echo "Échec du démarrage de la stack Docker (journal : $LOG) :"
  tail -n 15 "$LOG"
fi
exit 0
