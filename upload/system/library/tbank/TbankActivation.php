<?php
require_once __DIR__.'/Application/DomainActivation.php';

final class TbankActivation extends \OpenCarter\Acquiring\Core\DomainActivation
{
    const MODULE = 'tbank_acquiring';

    public static function isTest($terminal, $environment, $customUrl)
    {
        if (strcasecmp(substr(trim((string)$terminal), -4), 'DEMO') === 0 || $environment === 'test') return true;
        return $environment === 'custom'
            && strtolower(rtrim((string)parse_url($customUrl, PHP_URL_HOST), '.')) === 'rest-api-test.tinkoff.ru';
    }

}
