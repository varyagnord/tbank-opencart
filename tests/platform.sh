#!/usr/bin/env bash
# Run in a disposable QA environment. The T-Bank and Tochka test databases are separate.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${OC3_ROOT:?Set OC3_ROOT}" "${QA_NETWORK:?Internal Docker network with qadb}" "${QA_DATABASE_CONTAINER:?Disposable MariaDB}"
: "${UAPI_SCHEMA:?Bank schema}" "${DK_SCHEMA:?Fiscal schema}" "${TOCHKA_DISPOSABLE:?Confirm disposable QA}"
test "$TOCHKA_DISPOSABLE" = yes
test "$(docker network inspect --format '{{.Internal}}' "$QA_NETWORK")" = true
test "$(docker inspect --format '{{range $name,$info := .NetworkSettings.Networks}}{{$name}}{{end}}' "$QA_DATABASE_CONTAINER")" = "$QA_NETWORK"
out=${1:?Output directory}
mkdir -p "$out"
out=$(realpath "$out")
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
bash .agents/checks/run.sh
python3 scripts/build.py --all --output "$out"
bash tests/archives.sh "$out/tbank"
python3 tests/dual-products.py "$out"
docker run --rm --network "container:$QA_DATABASE_CONTAINER" -e TBANK_TEST_HOST=127.0.0.1 -e TBANK_TEST_DATABASE=qa \
  -e OC3_ROOT=/oc -v "$PWD:/qa:ro" -v "$OC3_ROOT:/oc:ro" -w /qa --entrypoint bash \
  "$(docker inspect oc3_apache --format '{{.Image}}')" tests/integration.sh
bash tests/browser.sh
"${PYTHON:-python3}" tests/payment-panel.py "$out"
"${PYTHON:-python3}" tests/access-ui.py "$out"
"${PYTHON:-python3}" tests/documentation-ui.py "$out"
while read -r host version id archive; do
    target="$work/$id"
    mkdir "$target"
    case "$archive" in
      4) path=("$out"/tochka/tochka.ocmod.zip); lib=system/library/tochka ;;
      *) path=("$out"/tochka/tochka_opencart"$archive"*.zip); lib=upload/system/library/tochka ;;
    esac
    test "${#path[@]}" = 1
    python3 -m zipfile -e "${path[0]}" "$target"
    docker run --rm --network "$QA_NETWORK" -e TOCHKA_DISPOSABLE=yes \
      -v "$PWD/tests:/tests:ro" -v "$target:/qa:ro" --entrypoint php \
      "$(docker inspect "$host" --format '{{.Image}}')" -d display_errors=1 -d error_reporting=32767 \
      /tests/tochka-flow.php "qa$id" "$version" "/qa/$lib" >"$work/fixture-$id.json"
done <<'MATRIX'
ocstore-21021-indexing-qa-web-1 2.1.0.2 21 21
oc_php56_apache 2.3.0.2 56 23
oc23_74_apache 2.3.0.2 74 23
oc3_apache 3.0.3.7 3 23
oc4_apache 4.1.0.3 4 4
MATRIX
python3 tests/tochka-schema.py "$UAPI_SCHEMA" "$DK_SCHEMA" "$work"/fixture-*.json
(cd "$out" && sha256sum tbank/*.zip tochka/*.zip >SHA256SUMS && sha256sum -c SHA256SUMS)
