#!/usr/bin/env bash
set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
bash -n spike/run.sh
php -l spike/Hooks.php
php -l spike/Probe.php
php -r 'json_decode(file_get_contents("spike/extension.json"), true, 512, JSON_THROW_ON_ERROR);'
