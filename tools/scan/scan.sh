#!/usr/bin/env bash
# Leak check: secrets (gitleaks, trufflehog) and private words.
# Usage: tools/scan/scan.sh   (run from the repository root)
# Exit code 1 if anything is found.
set -u
cd "$(dirname "$0")/../.."
status=0
echo "== gitleaks"
gitleaks dir . --no-banner --redact --config .gitleaks.toml || status=1
echo "== trufflehog"
out=$(trufflehog filesystem . --no-update --no-verification --json 2>/dev/null \
  | grep '"DetectorName"' | grep -v -E '"DetectorName":"(URI|FTP)"' || true)
if [ -n "$out" ]; then echo "$out"; status=1; else echo "no findings"; fi
echo "== private words"
list="${PRIVATE_WORDS_FILE:-}"
if [ -z "$list" ] || [ ! -f "$list" ]; then echo "set PRIVATE_WORDS_FILE to the private word list (kept outside the repository)"; exit 1; fi
words=$(grep -v -E '^\s*(#|$)' "$list" | paste -sd'|' -)
hits=$(grep -r -n -i -E -- "$words" . --exclude-dir=.git \
  --exclude=LICENSE --exclude=NOTICE || true)
count=$(printf '%s' "$hits" | grep -c . || true)
echo "$count lines"
[ "$count" -gt 0 ] && status=1
exit $status
