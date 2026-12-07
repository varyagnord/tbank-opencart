#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
python3 tests/acquiring-links.py
python3 tests/marking-help.py
php tests/admin-gateway.php
php tests/checkout-boundaries.php
php tests/gtin-and-init.php
php tests/fiscal-notification.php
php tests/payment-state.php
php tests/refund-items.php
php tests/marking.php
php tests/receipt-documents.php
