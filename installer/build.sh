#!/usr/bin/env bash
# Builds dist/SK-Wizard-Setup.exe. Needs: composer, makensis (nsis), curl, unzip.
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

rm -rf "$STAGE" && mkdir -p "$STAGE"
cp -r "$CACHE/phpdesktop/." "$STAGE/"
rm -rf "$STAGE/www" "$STAGE/settings.json" "$STAGE/debug.log"
mv "$STAGE/phpdesktop-chrome.exe" "$STAGE/SK-Wizard.exe"
cp installer/settings.json installer/skwizard.ico "$STAGE/"
cp installer/php.ini "$STAGE/php/php.ini"
cp -r public "$STAGE/www"
cp -r src bin templates composer.json composer.lock "$STAGE/"
cp README.md "$STAGE/README.txt"
(cd "$STAGE" && composer install --no-dev --optimize-autoloader --no-interaction --quiet && rm composer.json composer.lock)

makensis -V2 -DVERSION="$VERSION" -DSTAGE="$STAGE" -DOUTFILE="$ROOT/dist/SK-Wizard-Setup.exe" installer/skwizard.nsi
ls -la "$ROOT/dist/SK-Wizard-Setup.exe"
