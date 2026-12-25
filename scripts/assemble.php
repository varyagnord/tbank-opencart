<?php
/** Isolate the shared source at build time. Never rewrite a string literal, path or historic database key. */
if (PHP_SAPI !== 'cli' || $argc !== 3 || !preg_match('/^[A-Z][A-Za-z0-9]+$/D', $argv[2])) exit(2);
$source = 'OpenCarter\\Acquiring\\Core';
$target = 'OpenCarter\\' . $argv[2] . '\\Core';
$names = [T_STRING];
foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED'] as $name) {
    if (defined($name)) $names[] = constant($name);
}
$rewritten = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1])) as $file) {
    if ($file->getExtension() !== 'php') continue;
    $original = file_get_contents($file->getPathname());
    if (strpos($original, $source) === false) continue;
    $output = '';
    foreach (token_get_all($original) as $token) {
        if (!is_array($token)) {
            $output .= $token;
            continue;
        }
        $text = $token[1];
        if (in_array($token[0], $names, true)) {
            $name = ltrim($text, '\\');
            if ($name === $source || strpos($name, $source . '\\') === 0) {
                $text = ($name === $text ? '' : '\\') . $target . substr($name, strlen($source));
                $rewritten++;
            }
        }
        $output .= $text;
    }
    if ($original !== $output && file_put_contents($file->getPathname(), $output) === false) exit(1);
}
if (!$rewritten) throw new RuntimeException('No shared PHP symbols found. Build with PHP 8 or later.');
