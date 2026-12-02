<?php
/** Build-only compiler for the trusted module views. Uses the OpenCart 3 Twig AST. */
use Twig\Node\Node;

function phpTag($code) {
    // PHP consumes one newline immediately after a closing tag.
    return '<?php ' . $code . " ?>\n";
}

function expr(Node $n) {
    $type = (new ReflectionClass($n))->getShortName();
    $child = static function ($key) use ($n) { return expr($n->getNode($key)); };
    $binary = ['AddBinary'=>'+', 'SubBinary'=>'-', 'DivBinary'=>'/', 'AndBinary'=>'&&', 'OrBinary'=>'||',
        'EqualBinary'=>'==', 'NotEqualBinary'=>'!=', 'GreaterBinary'=>'>', 'LessBinary'=>'<',
        'GreaterEqualBinary'=>'>=', 'LessEqualBinary'=>'<='];
    if (isset($binary[$type])) {
        return '(' . $child('left') . ' ' . $binary[$type] . ' ' . $child('right') . ')';
    }
    switch ($type) {
        case 'ConstantExpression': return var_export($n->getAttribute('value'), true);
        case 'NameExpression': return 'TbankTemplateValue::get($tbContext, ' . var_export($n->getAttribute('name'), true) . ')';
        case 'GetAttrExpression': return 'TbankTemplateValue::get(' . $child('node') . ', ' . $child('attribute') . ')';
        case 'DefinedTest':
            $ref = $n->getNode('node');
            if ($ref instanceof Twig\Node\Expression\NameExpression) {
                return 'array_key_exists(' . var_export($ref->getAttribute('name'), true) . ', $tbContext)';
            }
            if ($ref instanceof Twig\Node\Expression\GetAttrExpression) {
                return 'TbankTemplateValue::has(' . expr($ref->getNode('node')) . ', ' . expr($ref->getNode('attribute')) . ')';
            }
            break;
        case 'ArrayExpression':
            $pairs = [];
            foreach ($n->getKeyValuePairs() as $pair) {
                $pairs[] = expr($pair['key']) . ' => ' . expr($pair['value']);
            }
            return '[' . implode(', ', $pairs) . ']';
        case 'NotUnary': return '(!' . $child('node') . ')';
        case 'InBinary': return 'in_array(' . $child('left') . ', (array)' . $child('right') . ')';
        case 'StartsWithBinary': return '(strpos((string)' . $child('left') . ', ' . $child('right') . ') === 0)';
        case 'ConditionalExpression': return '(' . $child('expr1') . ' ? ' . $child('expr2') . ' : ' . $child('expr3') . ')';
        case 'DefaultFilter': return $child('node');
        case 'FilterExpression':
            $value = $child('node');
            $filter = $n->getNode('filter')->getAttribute('value');
            $args = array_map('expr', iterator_to_array($n->getNode('arguments')));
            switch ($filter) {
                case 'default': return 'TbankTemplateValue::fallback(' . $value . ', ' . ($args[0] ?? "''") . ')';
                case 'length': return 'TbankTemplateValue::length(' . $value . ')';
                case 'e': case 'escape':
                    $strategy = $n->getNode('arguments')->getNode(0)->getAttribute('value');
                    if ($strategy === 'js') return 'TbankTemplateValue::js(' . $value . ')';
                    if ($strategy === 'html') return "htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')";
                    break;
                case 'nl2br': return 'nl2br((string)' . $value . ')';
                case 'raw': return $value;
                case 'join': return 'implode(' . ($args[0] ?? "''") . ', (array)' . $value . ')';
                case 'number_format': return 'number_format((float)' . $value . ', ' . implode(', ', $args) . ')';
            }
            throw new RuntimeException("Unsupported Twig filter $filter");
        case 'MethodCallExpression':
            if ($n->getNode('node')->getAttribute('name') !== 'ui' || $n->getAttribute('method') !== 'macro_help_tip') break;
            $args = [];
            foreach ($n->getNode('arguments')->getKeyValuePairs() as $pair) $args[] = expr($pair['value']);
            return '$tbHelpTip(' . implode(', ', $args) . ')';
    }
    throw new RuntimeException("Unsupported Twig expression $type on line " . $n->getTemplateLine());
}

function nativeBody(Node $n, $depth = 0) {
    $type = (new ReflectionClass($n))->getShortName();
    switch ($type) {
        case 'BodyNode': case 'Node':
            $s = '';
            foreach ($n as $child) $s .= nativeBody($child, $depth);
            return $s;
        case 'TextNode':
            $text = $n->getAttribute('data');
            if (strpos($text, '<?') !== false) throw new RuntimeException('Unexpected PHP tag in literal markup');
            return $text;
        case 'PrintNode': return phpTag('echo ' . expr($n->getNode('expr')) . ';');
        case 'ImportNode':
            if ($n->getNode('expr')->getAttribute('name') === '_self' && $n->getNode('var')->getAttribute('name') === 'ui') return '';
            break;
        case 'ForLoopNode': return '';
        case 'ForNode':
            if ($n->hasNode('else') || $n->hasNode('ifexpr')) break;
            $key = var_export($n->getNode('value_target')->getAttribute('name'), true);
            $backup = '$tbParent' . $depth;
            return phpTag($backup . ' = $tbContext; foreach ((array)' . expr($n->getNode('seq')) . ' as $tbContext[' . $key . ']):')
                . nativeBody($n->getNode('body'), $depth + 1) . phpTag('endforeach; $tbContext = ' . $backup . '; unset(' . $backup . ');');
        case 'IfNode':
            $s = '';
            foreach ($n->getNode('tests') as $i => $item) {
                $s .= $i % 2 ? nativeBody($item, $depth) : phpTag(($i === 0 ? 'if (' : 'elseif (') . expr($item) . '):');
            }
            if ($n->hasNode('else')) $s .= phpTag('else:') . nativeBody($n->getNode('else'), $depth);
            return $s . phpTag('endif;');
        case 'SetNode':
            if ($n->getAttribute('capture') || count($n->getNode('names')) !== 1) break;
            $key = var_export($n->getNode('names')->getNode(0)->getAttribute('name'), true);
            return phpTag('$tbContext[' . $key . '] = ' . expr($n->getNode('values')->getNode(0)) . ';');
    }
    throw new RuntimeException("Unsupported Twig statement $type on line " . $n->getTemplateLine());
}

require $argv[1];
foreach (array_slice($argv, 2) as $file) {
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader(['template'=>file_get_contents($file)]), ['autoescape'=>false,'optimizations'=>0]);
    $root = $twig->parse($twig->tokenize($twig->getLoader()->getSourceContext('template')));
    $tpl = phpTag("require_once DIR_SYSTEM . 'library/tbank/TemplateValue.php'; " . '$tbContext = get_defined_vars();');
    foreach ($root->getNode('macros') as $name => $macro) {
        if ($name !== 'help_tip') throw new RuntimeException("Unsupported macro $name");
        $keys = array_keys(iterator_to_array($macro->getNode('arguments')));
        $tpl .= phpTag('$tbHelpTip = static function (' . implode(', ', array_map(static function ($k) { return '$' . $k . ' = null'; }, $keys))
            . ') { $tbContext = get_defined_vars(); ob_start();');
        $tpl .= nativeBody($macro->getNode('body')) . phpTag('return ob_get_clean(); };');
    }
    file_put_contents(substr($file, 0, -5) . '.tpl', $tpl . nativeBody($root->getNode('body')));
}
