#!/usr/bin/env bash
# Run only disposable, offline containers using PHP images already installed on the QA host.
set -euo pipefail
cd "$(dirname "$0")/.."
archives=${1:?directory containing the three installers}
work=$(mktemp -d)
cleanup_archives() {
    python3 -c 'import shutil, sys; shutil.rmtree(sys.argv[1])' "$work"
}
trap cleanup_archives EXIT
shopt -s nullglob
mkdir -p "$work/tests"
cp tests/*.php "$work/tests/"
php scripts/assemble.php "$work/tests" Tbank
for target in 21 23 4; do
    case "$target" in
      21) files=("$archives"/tbank_opencart21_v*.zip) ;;
      23) files=("$archives"/tbank_opencart23-3x_v*.zip) ;;
      4) files=("$archives"/tbank.ocmod.zip) ;;
    esac
    [[ ${#files[@]} == 1 ]] || { echo "Expected one archive for $target" >&2; exit 1; }
    python3 -m zipfile -e "${files[0]}" "$work/$target"
done
while read -r container version root; do
    echo "$container · OpenCart $version"
    image=$(docker inspect "$container" --format '{{.Image}}')
    docker run --rm --network none --entrypoint sh -v "$work/$root:/tbank:ro" -v "$work/tests:/tests:ro" \
      -e TBANK_TEST_UPLOAD=/tbank -e TBANK_TEST_OC_VERSION="$version" "$image" -ec '
        php -r "echo PHP_VERSION, PHP_EOL;"
        skip="*/tbank_native/*"
        if php -r "exit(PHP_VERSION_ID >= 70200 ? 0 : 1);"; then skip="*/tbank_legacy/*"; fi
        find /tbank -name "*.php" ! -path "$skip" -print | while read f; do php -l "$f" >/dev/null || { echo "$f"; exit 1; }; done
        php -d date.timezone=Europe/Moscow /tests/hold-schema.php admin
        php -d date.timezone=Europe/Moscow /tests/hold-schema.php catalog
        php -d date.timezone=Europe/Moscow /tests/fiscal-notification.php
        php -d date.timezone=Europe/Moscow /tests/receipt-documents.php
        php -d date.timezone=Europe/Moscow /tests/receipt-rules.php
        php -d date.timezone=Europe/Moscow /tests/provider-contracts.php
        php -d date.timezone=Europe/Moscow /tests/registers.php
        php -d date.timezone=Europe/Moscow /tests/settlement-parity.php
    '
done <<'MATRIX'
ocstore-21021-indexing-qa-web-1 2.1.0.2 21/upload
oc_php56_apache 2.3.0.2 23/upload
oc23_74_apache 2.3.0.2 23/upload
oc3_apache 3.0.3.7 23/upload
oc4_apache 4.1.0.3 4
MATRIX
