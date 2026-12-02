<?php
/** Runtime helpers for the four precompiled OpenCart 2 templates. */
final class TbankTemplateValue {
    public static function get($values, $key) {
        return is_array($values) && isset($values[$key]) ? $values[$key] : null;
    }

    public static function has($values, $key) {
        return is_array($values) && array_key_exists($key, $values);
    }

    public static function fallback($value, $default) {
        return $value === null || $value === false || $value === '' || $value === [] ? $default : $value;
    }

    public static function length($value) {
        if (is_array($value) || $value instanceof Countable) return count($value);
        return mb_strlen((string)$value, 'UTF-8');
    }

    public static function js($value) {
        $escaped = preg_replace_callback('/[^a-zA-Z0-9,._]/u', static function ($match) {
            $char = $match[0];
            static $short = ["\n"=>'\n', "\r"=>'\r', "\t"=>'\t', "\x08"=>'\b', "\x0c"=>'\f', '\\'=>'\\\\', '/'=>'\/'];
            if (isset($short[$char])) return $short[$char];
            $units = unpack('n*', iconv('UTF-8', 'UTF-16BE', $char));
            $out = '';
            foreach ($units as $unit) $out .= sprintf('\\u%04X', $unit);
            return $out;
        }, (string)$value);
        if ($escaped === null) throw new InvalidArgumentException('Invalid UTF-8 in payment view');
        return $escaped;
    }
}
