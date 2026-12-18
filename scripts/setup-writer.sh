#!/usr/bin/env bash
# Run on the DDEV host. Model files stay outside the public web root.
set -euo pipefail
cd "$(dirname "$0")/.."
model=.ddev/sfa-models/qwen.gguf
digest=6a1a2eb6d15622bf3c96857206351ba97e1af16c30d7a74ee38970e434e9407e
mkdir -p "$(dirname "$model")"
if [[ ! -f "$model" ]]; then
  curl --fail --location --retry 2 -o "$model.part" https://huggingface.co/Qwen/Qwen2.5-1.5B-Instruct-GGUF/resolve/main/qwen2.5-1.5b-instruct-q4_k_m.gguf
  echo "$digest  $model.part" | sha256sum --check
  mv "$model.part" "$model"
else
  echo "$digest  $model" | sha256sum --check
fi
cp scripts/docker-compose.sfa-writer.yaml .ddev/
ddev start
ddev exec 'curl --fail --silent --show-error --retry 10 --retry-connrefused --retry-delay 2 http://sfa-writer:8080/health'
