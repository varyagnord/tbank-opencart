#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
: "${OC3_ROOT:?Set OC3_ROOT to an OpenCart 3 document root}"
export TWIG_AUTOLOAD="${TWIG_AUTOLOAD:-${OC3_TWIG_AUTOLOAD:?Set TWIG_AUTOLOAD}}"
for scenario in fiscal-settings-ui adjustments-ui closing-receipt-dialog marking-dialog receipt-documents-ui sbp-status; do
    "${PYTHON:-python3}" "tests/$scenario.py"
done
