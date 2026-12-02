<?php
// Rebuild PHP string literals that contain a platform-specific setting, route or SQL identifier.
// Tokenization keeps model properties, comments, escaped characters and concatenation intact.
$tokens = token_get_all(stream_get_contents(STDIN));
$map = array(
    'payment_tbank' => 'TBANK_SETTINGS',
    'user_token' => 'TBANK_ADMIN_TOKEN',
    'marketplace/extension' => 'TBANK_EXTENSIONS_ROUTE',
    'marketplace/modification' => 'TBANK_MODIFICATIONS_ROUTE',
    'config_mail_engine' => 'TBANK_MAIL_ENGINE'
);
if (isset($argv[1]) && $argv[1] === 'affiliate') {
    $map = array(
        'customer_transaction_id' => 'TBANK_AFFILIATE_ROW_ID',
        'customer_transaction' => 'TBANK_AFFILIATE_TABLE',
        'customer_id' => 'TBANK_AFFILIATE_ID'
    );
}
$choices = array_map(function ($s) { return preg_quote($s, '~'); }, array_keys($map));
// The schema version is shared across generations and is independent of payment settings.
$pattern = '~(?<![A-Za-z0-9_])(' . implode('|', $choices) . ')(?![A-Za-z0-9]|_db_version\b|_meta\b)~';
foreach ($tokens as $t) {
    if (!is_array($t)) { echo $t; continue; }
    $literal = $t[1];
    if ($t[0] !== T_CONSTANT_ENCAPSED_STRING) {
        if ($t[0] === T_ENCAPSED_AND_WHITESPACE && preg_match($pattern, $literal)) {
            fwrite(STDERR, "Unmapped identifier in interpolated PHP string on line " . $t[2] . "\n");
            exit(1);
        }
        echo $literal;
        continue;
    }
    $quote = $literal[0];
    $parts = preg_split($pattern, substr($literal, 1, -1), -1, PREG_SPLIT_DELIM_CAPTURE);
    if (count($parts) === 1) { echo $literal; continue; }
    $expression = array();
    foreach ($parts as $i => $piece) {
        if ($i % 2) { $expression[] = $map[$piece]; }
        elseif ($piece !== '') { $expression[] = $quote . $piece . $quote; }
    }
    echo count($expression) === 1 ? $expression[0] : '(' . implode(' . ', $expression) . ')';
}
