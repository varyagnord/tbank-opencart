"""Generate a reviewable Strizh registration script, without database access or grants."""
import argparse
import re
from build import PRODUCTS, sku_for


def registration(code, product):
    sku = sku_for(code, product)
    if not sku:
        return ''
    cards = product.get('listings', {})
    if not cards:
        raise ValueError('Register marketplace listing IDs before publication')
    lines = ["BEGIN;", "SET LOCAL lock_timeout='3s';"]
    for market, listing in sorted(cards.items()):
        if market not in ('liveopencart', 'prodelo') or not re.fullmatch('[1-9][0-9]*', str(listing)):
            raise ValueError('Unknown marketplace or invalid listing ID')
        lines.append(f"""INSERT INTO sku_map(marketplace,sku,module_code,updated_at)
VALUES ('{market}','{listing}','{sku}',extract(epoch from now())::bigint)
ON CONFLICT (marketplace,sku) DO NOTHING;
DO $$ BEGIN
 IF NOT EXISTS (SELECT 1 FROM sku_map WHERE marketplace='{market}' AND sku='{listing}' AND module_code='{sku}')
 THEN RAISE EXCEPTION 'Listing already belongs to another product'; END IF;
END $$;""")
    return '\n'.join(lines + ['COMMIT;'])


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('provider', choices=sorted(PRODUCTS))
    code = parser.parse_args().provider
    print(registration(code, PRODUCTS[code]))
