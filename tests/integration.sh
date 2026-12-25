#!/usr/bin/env bash
# The database must be disposable. No checkout or connection to a real bank.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${OC3_ROOT:?Set OC3_ROOT to an OpenCart 3 document root}"
: "${TBANK_TEST_DATABASE:?Use a disposable test database}"
for scenario in payment-attempts concurrent-charge operations hold-accounting hold-capture fiscal-delivery; do
    php "tests/$scenario.php"
done
php tests/hold-schema.php admin
php tests/hold-schema.php catalog
