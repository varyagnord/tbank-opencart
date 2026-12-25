<?php
require_once __DIR__.'/Core/MarkQuantity.php';
final class TbankMarkQuantity
{
    public static function matches($quantity, array $entry)
    {
        return \OpenCarter\Acquiring\Core\MarkQuantity::matches($quantity, $entry);
    }
}
