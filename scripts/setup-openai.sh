#!/usr/bin/env bash
# Keep the key out of command arguments, logs and shell history.
set +x
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ ! -t 0 ]]; then
  echo 'Run this command in a terminal to enter a new OpenAI key privately.' >&2
  exit 1
fi
IFS= read -r -s -p 'New OpenAI API key (hidden): ' canvas_key
printf '\n'
printf '%s\n' "$canvas_key" | ddev drush php:script /var/www/html/scripts/configure-canvas-openai.php
unset canvas_key
