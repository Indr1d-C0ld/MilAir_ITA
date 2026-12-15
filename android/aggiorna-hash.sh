#!/bin/bash
# Riscrive nel README l'hash SHA-256 dell'APK pubblicato, da lanciare a ogni rilascio
# dopo aver copiato il nuovo APK in questa cartella. Prima l'hash era scritto a mano e
# a un certo punto e' rimasto quello della 1.4: chi verificava scartava l'APK buono.
#   bash android/aggiorna-hash.sh
set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")"
apk=$(ls -1 MilAir_ITA-Android-*.apk | sort -V | tail -1)
h=$(sha256sum "$apk" | cut -d' ' -f1)
sed -i -E "s/(SHA-256 \`)[0-9a-f]{64}(\`)/\1$h\2/" README.md
grep -q "$h" README.md && echo "README: $apk, SHA-256 $h" || { echo "riga SHA-256 non trovata nel README" >&2; exit 1; }
