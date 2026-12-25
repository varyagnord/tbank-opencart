<?php
/** Emit an optional legacy implementation without weakening types on modern PHP. */
require __DIR__ . '/../vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Node\Name;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

final class LegacySyntax extends NodeVisitorAbstract {
    public $changed = false;

    public function leaveNode(Node $n) {
        if ($n instanceof Node\FunctionLike && $n->returnType !== null) {
            $n->returnType = null;
        } elseif ($n instanceof Node\Param && $n->type !== null) {
            $type = $n->type instanceof Node\NullableType ? $n->type->type : $n->type;
            if ($type instanceof Node\Identifier && in_array($type->name, ['int', 'bool', 'float', 'string'], true)) {
                $n->type = null;
            } elseif ($n->type instanceof Node\NullableType && $n->default instanceof Expr\ConstFetch && $n->default->name->toLowerString() === 'null') {
                $n->type = $type;
            } elseif ($n->type instanceof Node\NullableType) {
                $n->type = null;
            } else {
                return null;
            }
        } elseif ($n instanceof Stmt\ClassConst && $n->flags) {
            $n->flags = 0;
        } elseif ($n instanceof Stmt\Property && $n->type !== null) {
            $n->type = null;
        } elseif ($n instanceof Expr\List_ && $n->getAttribute('kind') === Expr\List_::KIND_ARRAY) {
            $n->setAttribute('kind', Expr\List_::KIND_LIST);
        } elseif ($n instanceof Expr\BinaryOp\Coalesce) {
            if (!$n->left instanceof Expr\ArrayDimFetch && !$n->left instanceof Expr\Variable && !$n->left instanceof Expr\PropertyFetch) {
                throw new LogicException('Unsupported coalesce operand on line ' . $n->getStartLine());
            }
            // Avoid invoking a method, increment or computed key twice.
            $sideEffects = (new PhpParser\NodeFinder())->findFirst([$n->left], static function (Node $item) {
                return $item instanceof Expr\CallLike || $item instanceof Expr\Assign || $item instanceof Expr\PostInc || $item instanceof Expr\PreInc;
            });
            if ($sideEffects) throw new LogicException('Coalesced key requires single evaluation at line ' . $n->getStartLine());
            $isset = $n->left instanceof Expr\ArrayDimFetch && $n->left->var instanceof Expr\ClassConstFetch
                ? new Expr\StaticCall(new Name\FullyQualified(PRODUCT_COMPAT), 'hasValue', [new Node\Arg($n->left->var), new Node\Arg($n->left->dim)])
                : new Expr\Isset_([$n->left]);
            $n = new Expr\Ternary($isset, $n->left, $n->right);
        } elseif ($n instanceof Expr\BinaryOp\Spaceship) {
            $n = new Expr\StaticCall(new Name\FullyQualified(PRODUCT_COMPAT), 'compare', [new Node\Arg($n->left), new Node\Arg($n->right)]);
        } elseif ($n instanceof Expr\FuncCall && $n->name instanceof Name && $n->name->toLowerString() === 'random_bytes') {
            $n = new Expr\StaticCall(new Name\FullyQualified(PRODUCT_COMPAT), 'randomBytes', $n->args);
        } elseif ($n instanceof Expr\FuncCall && $n->name instanceof Name && $n->name->toLowerString() === 'dirname' && count($n->args) === 2) {
            if (!$n->args[1]->value instanceof Node\Scalar\Int_ || $n->args[1]->value->value < 1) throw new LogicException('Expected literal dirname depth');
            $value = $n->args[0]->value;
            for ($i = 0; $i < $n->args[1]->value->value; $i++) $value = new Expr\FuncCall(new Name('dirname'), [new Node\Arg($value)]);
            $n = $value;
        } elseif ($n instanceof Stmt\Catch_ && count($n->types) === 1 && $n->types[0]->toLowerString() === 'throwable') {
            $exception = clone $n;
            $exception->types = [new Name\FullyQualified('Exception')];
            $this->changed = true;
            return [$exception, $n];
        } else {
            return null;
        }
        $this->changed = true;
        return $n;
    }
}

$code = $argv[2] ?? 'tbank';
if (!preg_match('/^[a-z][a-z0-9_]+$/D', $code)) exit(2);
define('PRODUCT_COMPAT', ucfirst($code).'LegacyPhp');
$upload = realpath($argv[1]);
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($upload, FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($iterator as $entry) if ($entry->getExtension() === 'php') $files[] = $entry->getPathname();
$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
$printer = new PhpParser\PrettyPrinter\Standard(['phpVersion'=>PhpParser\PhpVersion::fromString('5.6')]);
foreach ($files as $file) {
    if ($file === $upload . '/system/library/'.$code.'/LegacyPhp.php') continue;
    $source = file_get_contents($file);
    $relocated = '';
    foreach (token_get_all($source) as $token) {
        if (!is_array($token)) { $relocated .= $token; continue; }
        if ($token[0] === T_DIR) $relocated .= 'dirname(__DIR__)';
        elseif ($token[0] === T_FILE) $relocated .= '(dirname(__DIR__) . ' . var_export('/' . basename($file), true) . ')';
        else $relocated .= $token[1];
    }
    $visitor = new LegacySyntax();
    try {
        $legacy = (new NodeTraverser($visitor))->traverse($parser->parse($relocated));
    } catch (Throwable $e) {
        throw new RuntimeException($file . ': ' . $e->getMessage(), 0, $e);
    }
    if (!$visitor->changed) continue;
    $name = basename($file);
    $dir = dirname($file);
    foreach ([$code.'_native', $code.'_legacy'] as $sub) if (!is_dir("$dir/$sub")) mkdir("$dir/$sub", 0755);
    file_put_contents("$dir/{$code}_native/$name", $relocated);
    // PHP 5.6 warns when a standalone command formats dates without an ini timezone.
    // The certificate command starts outside the OpenCart front controller.
    if ($file === $upload . '/system/library/tbank/certs/update_mincifry_certs.php') {
        $cliSetup = $parser->parse("<?php if (PHP_SAPI === 'cli' && !ini_get('date.timezone')) { date_default_timezone_set('UTC'); }");
        $legacy = array_merge($cliSetup, $legacy);
    }
    file_put_contents("$dir/{$code}_legacy/$name", $printer->prettyPrintFile($legacy) . "\n");
    $library = $upload . '/system/library/'.$code;
    $helper = strpos($dir . '/', $library . '/') === 0
        ? "__DIR__ . '" . str_repeat('/..', substr_count(substr($dir, strlen($library)), '/')) . "/LegacyPhp.php'"
        : "DIR_SYSTEM . 'library/{$code}/LegacyPhp.php'";
    file_put_contents($file, "<?php\nif (PHP_VERSION_ID < 70200) {\n    require_once $helper;\n    return require __DIR__ . '/{$code}_legacy/$name';\n}\nreturn require __DIR__ . '/{$code}_native/$name';\n");
}
