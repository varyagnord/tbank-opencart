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
php tests/registers.php
php tests/receipt-documents.php
php tests/checkout-intent.php
php tests/gateway-transport.php
php tests/store-settings.php
php tests/fiscal-source.php
php tests/receipt-rules.php
php tests/order-status-defaults.php
php tests/settlement-parity.php
python3 tests/core-isolation.py
php tests/shared-profile.php
php tests/admin-components.php
