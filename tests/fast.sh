#!/usr/bin/env bash
set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
bash -n spike/run.sh
php -l spike/Hooks.php
php -l spike/Probe.php
php -l spike/Benchmark.php
php -r 'json_decode(file_get_contents("spike/extension.json"), true, 512, JSON_THROW_ON_ERROR);'
bash -n tests/schema.sh
find includes maintenance -name '*.php' -print0 | while IFS= read -r -d '' source; do
    php -l "$source"
done
for probe in tests/*Probe.php; do
    php -l "$probe"
done
php -r 'json_decode(file_get_contents("extension.json"), true, 512, JSON_THROW_ON_ERROR);'
for test in tests/unit/*Test.php; do
    php "$test"
done
