<?php
/** Expand only versioned local sources before Twig -> TPL / OpenCart 4 transformations. */
function composeAdminTemplate($source,$provider,$prefix)
{
    if (!preg_match('/^[a-z][a-z0-9_]*$/D',$provider) || !preg_match('/^[A-Z][A-Za-z0-9]*$/D',$prefix)) {
        throw new LogicException('Invalid package');
    }
    $root = dirname(__DIR__);
    $folders = ['common'=>$root.'/shared/admin','provider'=>$root.'/providers/'.$provider.'/admin'];
    $pattern = '~\{% include \'(common|provider)/([a-z0-9-]+\.(?:twig|js|css))\' %\}~';
    $expanded = preg_replace_callback($pattern,static function($match) use ($folders,$provider,$prefix) {
        $path = $folders[$match[1]].'/'.$match[2];
        if (!is_file($path) || is_link($path)) throw new LogicException('Missing component '.$match[2]);
        $body = file_get_contents($path);
        if ($body===false || $body==='') throw new LogicException('Empty component '.$match[2]);
        return strtr(rtrim($body),['@code@'=>$provider,'@namespace@'=>$prefix]);
    },$source);
    if ($expanded===null || preg_match('/\{%\s*include\b|@code@|@namespace@/',$expanded)) {
        throw new LogicException('Unknown or nested admin component');
    }
    return $expanded;
}

if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    if ($argc!==4) exit(2);
    foreach (glob($argv[1].'/*.twig') as $path) {
        $output = composeAdminTemplate(file_get_contents($path),$argv[2],$argv[3]);
        if (file_put_contents($path,$output)!==strlen($output)) throw new RuntimeException('Template write failed');
    }
}
