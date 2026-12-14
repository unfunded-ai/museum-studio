#!/usr/bin/env bash
# Makes the download an artist uses: museum-studio.zip
#   museum-studio/START HERE.txt   the guide (README.md)
#   museum-studio/LICENSE.txt
#   museum-studio/THIRD-PARTY.txt  what comes from others, and its licences (texts in museum-studio/licenses/)
#   museum-studio/website/         everything in here goes into the website folder at the web host
# Only files that are part of the project are packed, so no settings, uploads or test leftovers get in.
# Usage: tools/make-download.sh [output folder]     (default: ./dist)
set -eu
cd "$(dirname "$0")/.."
out="${1:-dist}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/museum-studio/website" "$out"
out="$(cd "$out" && pwd)"
git ls-files -z public | while IFS= read -r -d '' file; do
  target="$work/museum-studio/website/${file#public/}"
  mkdir -p "$(dirname "$target")"
  cp "$file" "$target"
done
sed -e 's#\[LICENSE\](LICENSE)#LICENSE.txt#g' -e 's#\[THIRD-PARTY.md\](THIRD-PARTY.md)#THIRD-PARTY.txt#g' -e 's#\[LICENSES-ASSETS.md\](LICENSES-ASSETS.md)#LICENSES-ASSETS.txt#g' -e 's#\[PolyForm Noncommercial License 1.0.0\](LICENSE)#PolyForm Noncommercial License 1.0.0 (LICENSE.txt)#g' README.md > "$work/museum-studio/START HERE.txt"
cp LICENSE "$work/museum-studio/LICENSE.txt"
cp THIRD-PARTY.md "$work/museum-studio/THIRD-PARTY.txt"
cp LICENSES-ASSETS.md "$work/museum-studio/LICENSES-ASSETS.txt"
cp -r licenses "$work/museum-studio/licenses"
rm -f "$out/museum-studio.zip"
(cd "$work" && zip -q -r -X "$out/museum-studio.zip" museum-studio)
echo "made $out/museum-studio.zip ($(du -h "$out/museum-studio.zip" | cut -f1), $(unzip -Z1 "$out/museum-studio.zip" | grep -vc '/$') files)"
