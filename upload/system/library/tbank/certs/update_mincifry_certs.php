<?php
/**
 * CLI Helper: Download and merge official Russian Trusted Root CA & Sub CA (Минцифры РФ)
 * Usage from server shell:
 *   php system/library/tbank/certs/update_mincifry_certs.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

require_once dirname(__DIR__) . '/TbankApi.php';

echo "Проверка и обновление сертификатов НУЦ Минцифры РФ (Russian Trusted Root CA + Sub CA)...\n";
$result = TbankApi::refreshMincifryCertificates();

if (!empty($result['success'])) {
    $info = $result['info'] ?? [];
    if (isset($result['bytes'], $result['has_system'])) {
        echo "Связка сохранена в " . $result['path'] . " (" . $result['bytes'] . " байт)\n";
        echo $result['has_system'] ? "Добавлены системные CA.\n" : "Связка содержит сертификаты Минцифры.\n";
    } else {
        echo "Установленная связка актуальна.\n";
    }
    if (!empty($info['valid_to'])) {
        echo "Действителен до: " . $info['valid_to'] . " (осталось " . (int)$info['days_left'] . " дн.)\n";
    }
    exit(0);
}

fwrite(STDERR, "Ошибка обновления сертификатов: " . ($result['error'] ?? 'Unknown error') . "\n");
exit(1);
