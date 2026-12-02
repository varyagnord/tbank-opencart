    /** OpenCart 4 moves both variant and master stock. Give each master its own stable movement key. */
    public static function stockOrderProductsSql(string $prefix, int $orderId): string
    {
        $table = '`' . str_replace('`', '``', $prefix) . 'order_product`';
        $scope = ' WHERE `order_id` = ' . $orderId;
        return '(SELECT `order_id`, `order_product_id`, `product_id`, `quantity`, `name`, `model` FROM ' . $table . $scope
            . ' UNION ALL SELECT `order_id`, 4294967296 + `order_product_id`, `master_id`, `quantity`, `name`, `model` FROM '
            . $table . $scope . ' AND `master_id` > 0)';
    }
