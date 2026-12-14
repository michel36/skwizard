#!/usr/bin/env bash
# Builds dist/SK-Wizard-Setup.exe. Needs: composer, makensis (nsis), curl, unzip, cabextract.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$PWD
VERSION=${VERSION:-1.0.0}
PHPDESKTOP_URL=${PHPDESKTOP_URL:-https://github.com/cztomczak/phpdesktop/releases/download/chrome-v130.1/phpdesktop-chrome-130.1-php-8.3.zip}
CACHE=$ROOT/build/cache
STAGE=$ROOT/build/stage
mkdir -p "$CACHE" "$ROOT/dist"

if [ ! -d "$CACHE/phpdesktop" ]; then
  curl -fL --retry 3 -o "$CACHE/phpdesktop.zip" "$PHPDESKTOP_URL"
  rm -rf "$CACHE/unzip" && mkdir -p "$CACHE/unzip" && unzip -q "$CACHE/phpdesktop.zip" -d "$CACHE/unzip"
  mv "$(dirname "$(find "$CACHE/unzip" -name phpdesktop-chrome.exe | head -1)")" "$CACHE/phpdesktop"
fi

# PHP needs the Visual C++ 2015-2022 runtime; ship it app-local so users don't have to install it.
if [ ! -f "$CACHE/vcrt/vcruntime140.dll" ]; then
  curl -fL --retry 3 -o "$CACHE/vc_redist.x64.exe" https://aka.ms/vs/17/release/vc_redist.x64.exe
  rm -rf "$CACHE/vc" && mkdir -p "$CACHE/vc" "$CACHE/vcrt"
  cabextract -q -d "$CACHE/vc" "$CACHE/vc_redist.x64.exe"
  for c in "$CACHE"/vc/a*; do cabextract -q -d "$CACHE/vc/x" "$c" 2>/dev/null || true; done
  for f in vcruntime140 vcruntime140_1 msvcp140; do cp "$CACHE/vc/x/$f.dll_amd64" "$CACHE/vcrt/$f.dll"; done
fi

rm -rf "$STAGE" && mkdir -p "$STAGE"
cp -r "$CACHE/phpdesktop/." "$STAGE/"
rm -rf "$STAGE/www" "$STAGE/settings.json" "$STAGE/debug.log"
mv "$STAGE/phpdesktop-chrome.exe" "$STAGE/SK-Wizard.exe"
cp installer/settings.json installer/skwizard.ico "$STAGE/"
cp installer/php.ini "$STAGE/php/php.ini"
cp "$CACHE"/vcrt/*.dll "$STAGE/php/"
cp -r public "$STAGE/www"
cp -r src bin templates composer.json composer.lock "$STAGE/"
cp README.md "$STAGE/README.txt"
(cd "$STAGE" && composer install --no-dev --optimize-autoloader --no-interaction --quiet && rm composer.json composer.lock)

makensis -V2 -DVERSION="$VERSION" -DSTAGE="$STAGE" -DOUTFILE="$ROOT/dist/SK-Wizard-Setup.exe" installer/skwizard.nsi
ls -la "$ROOT/dist/SK-Wizard-Setup.exe"
