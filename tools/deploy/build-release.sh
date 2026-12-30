#!/usr/bin/env bash
set -euo pipefail
umask 077

if [[ $# != 3 || ! "$2" =~ ^[0-9a-f]{40}$ ]]; then
    printf 'Usage: bash build-release.sh LOCAL_REPOSITORY FULL_COMMIT NEW_OUTPUT\n' >&2
    exit 64
fi
php -r 'if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500) { fwrite(STDERR, "Artifact build requires PHP 8.4.\n"); exit(78); }'
repository=$(realpath "$1")
commit=$2
output=$(realpath -m "$3")
tool_directory=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
if [[ -e "$output" || -L "$output" ]]; then
    printf 'Output already exists; refusing overwrite.\n' >&2
    exit 78
fi

# Clone committed objects only; never carry the caller's env, cache or vendor tree.
workspace=$(mktemp -d /tmp/caesar-crm-build.XXXXXXXX)
trap '[[ "$workspace" == /tmp/caesar-crm-build.* ]] && rm -rf -- "$workspace"' EXIT
git -c core.hooksPath=/dev/null clone --quiet --no-hardlinks --no-checkout -- "$repository" "$workspace/source"
git -C "$workspace/source" -c core.hooksPath=/dev/null checkout --quiet --detach "$commit"
[[ $(git -C "$workspace/source" rev-parse HEAD) == "$commit" ]]
(
    cd -- "$workspace/source"
    if [[ ! -f composer.lock ]]; then
        printf 'Committed composer.lock is required; refusing dependency resolution.\n' >&2
        exit 78
    fi
    composer validate --strict
    composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --no-plugins
    git diff --exit-code -- composer.json composer.lock
    cd tools/finance-lab/app
    npm ci --ignore-scripts --no-audit --no-fund
    npm run test:crm
    npm run build:crm
    git diff --exit-code -- package.json package-lock.json
)
php "$tool_directory/build-bundle.php" "$workspace/source" "$workspace/artifact" "$commit"
# The verification copy is disposable; only these two files are deliverables.
mkdir -- "$output"
cp -- "$workspace/artifact/bundle.zip" "$output/"
cp -- "$workspace/artifact/manifest.json" "$output/"
printf 'Built source %s; not deployed.\n' "$commit"
