#!/bin/sh
# Pest derives the project root from its executable. Its parallel runner finds
# worker.php relative to its own source, so Composer must load Pest locally too.
set -eu
vendor=$1
dest=$2
mkdir "$dest"
for entry in "$vendor"/*; do
    case ${entry##*/} in
        autoload.php|bin|composer|pestphp) cp -R "$entry" "$dest/" ;;
        *) ln -s "$entry" "$dest/" ;;
    esac
done
