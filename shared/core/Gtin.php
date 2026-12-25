<?php
namespace OpenCarter\Acquiring\Core;

/** GS1 trade item identifiers are strings, including all leading zeros. */
class Gtin
{
    /** Normalize GTIN-8/12/13/14 to 14 digits after verifying the GS1 check digit. */
    public static function normalize(string $value): ?string
    {
        $value = trim($value);
        if (!preg_match('/\A(?:[0-9]{8}|[0-9]{12,14})\z/D', $value) || trim($value, '0') === '') {
            return null;
        }
        $sum = 0;
        $weight = 3;
        for ($i = strlen($value) - 2; $i >= 0; --$i) {
            $sum += (int)$value[$i] * $weight;
            $weight = 4 - $weight;
        }
        if ((10 - $sum % 10) % 10 !== (int)substr($value, -1)) {
            return null;
        }
        return str_pad($value, 14, '0', STR_PAD_LEFT);
    }

    /** Remove scanner transport prefixes and convert unambiguous GS1 human-readable form to element strings. */
    public static function scannerData(string $code): string
    {
        $raw = preg_replace('/\A(?:\]d2)?\x1d?/', '', $code);
        if (preg_match('/\A01[0-9]{14}(?:\x1d)?21/', $raw)) {
            return preg_replace('/\A(01[0-9]{14})\x1d21/', '${1}21', $raw);
        }
        if (preg_match('/\A\(01\)([0-9]{14})\(21\)([^()\x1d]{1,20})'
            . '(?:(?:\(91\)([^()\x1d]+)(?:\(92\)([^()\x1d]+))?)|\(93\)([^()\x1d]+))?\z/D', $raw, $parts)) {
            $data = '01' . $parts[1] . '21' . $parts[2];
            foreach ([3 => '91', 4 => '92', 5 => '93'] as $index => $ai) {
                if (isset($parts[$index]) && $parts[$index] !== '') {
                    $data .= "\x1d" . $ai . $parts[$index];
                }
            }
            return $data;
        }
        return $code;
    }

    private static function gs1Identity(string $code): array
    {
        if (!preg_match('/\A01([0-9]{14})21([^\x1d]{1,20})(?=\x1d|\z)/D', self::scannerData($code), $parts)) {
            return [];
        }
        $gtin = self::normalize($parts[1]);
        return $gtin === null ? [] : ['gtin' => $gtin, 'serial' => $parts[2]];
    }

    /** Require AI (01) at the start and a serial in AI (21). */
    public static function fromMark(string $code): ?string
    {
        $identity = self::gs1Identity($code);
        return $identity['gtin'] ?? null;
    }

    public static function markIdentity(string $code): string
    {
        $identity = self::gs1Identity($code);
        return $identity ? 'gs1:' . $identity['gtin'] . ':' . $identity['serial'] : 'raw:' . $code;
    }

    public static function assertMatch(array $identity, string $code): void
    {
        if (!empty($identity['problem'])) {
            throw new \RuntimeException($identity['problem']);
        }
        $expected = $identity['gtin'] ?? '';
        if ($expected === '') {
            return;
        }
        $scanned = self::fromMark($code);
        if ($scanned === null) {
            throw new \RuntimeException('В DataMatrix не найден корректный GTIN товара (AI 01). Проверьте код и режим сканера.');
        }
        if (!hash_equals($expected, $scanned)) {
            throw new \RuntimeException('GTIN отсканированного DataMatrix относится к другому товару. Проверьте упаковку.');
        }
    }
}
