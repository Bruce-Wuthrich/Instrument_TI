#!/usr/bin/env bash
# Hook SessionStart : démarre la stack Docker de dev et rafraîchit les images
# (pull des images + rebuild de l'image php), dans les versions fixées par compose.yaml.
# Journal complet : /tmp/instruments_ti-docker-up.log (côté WSL).

# Racine du dépôt déduite de l'emplacement du script (fonctionne quel que soit le PC).
PROJET="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

# Lancé côté Windows (Git-Bash, pas de docker) : on relance ce script dans WSL.
# Chemin WSL du dépôt : variable INSTRUMENTS_TI_WSL_PATH, par défaut celui du PC de l'école.
if ! command -v docker >/dev/null 2>&1; then
  PROJET_WSL="${INSTRUMENTS_TI_WSL_PATH:-/home/webdev/instruments_TI}"
  MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-22.04 --cd "$PROJET_WSL" bash .claude/hooks/docker-up.sh 2>&1 | tr -d '\0'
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
