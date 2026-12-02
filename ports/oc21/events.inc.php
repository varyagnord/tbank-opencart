    private function eventRoutes()
    {
        return [
            'tbank_auto_closing_receipt' => ['post.order.history.add', 'payment/tbank/onOrderHistoryAfter'],
            'tbank_layout_add'           => ['post.admin.layout.add', 'payment/tbank/onLayoutChanged'],
            'tbank_layout_edit'          => ['post.admin.layout.edit', 'payment/tbank/onLayoutChanged'],
            'tbank_store_add'            => ['post.admin.store.add', 'payment/tbank/onLayoutChanged'],
            'tbank_store_edit'           => ['post.admin.store.edit', 'payment/tbank/onLayoutChanged'],
        ];
    }

    public function ensureEvents()
    {
        $this->load->model('extension/event');
        foreach ($this->eventRoutes() as $code => $event) {
            $rows = $this->db->query(
                "SELECT `trigger`, `action` FROM `" . DB_PREFIX . "event` WHERE `code` = '" . $this->db->escape($code) . "'"
            )->rows;
            if (count($rows) === 1 && $rows[0]['trigger'] === $event[0] && $rows[0]['action'] === $event[1]) {
                continue;
            }
            $this->model_extension_event->deleteEvent($code);
            $this->model_extension_event->addEvent($code, $event[0], $event[1]);
        }
        $this->ensureAccountLayouts();
    }

    // OpenCart 2.1 calls layout modules directly and has no view/after event.
    // Include default layouts for stores that do not have a dedicated account route.
    public function ensureAccountLayouts()
    {
        $this->db->query(
            "INSERT INTO `" . DB_PREFIX . "layout_module` (`layout_id`, `code`, `position`, `sort_order`) " .
            "SELECT l.layout_id, 'tbank', 'content_bottom', 0 FROM `" . DB_PREFIX . "layout` l " .
            "WHERE (EXISTS (SELECT 1 FROM `" . DB_PREFIX . "layout_route` r WHERE r.layout_id = l.layout_id " .
            "AND ('account/account' LIKE r.route OR 'account/order/info' LIKE r.route)) " .
            "OR EXISTS (SELECT 1 FROM `" . DB_PREFIX . "setting` s WHERE s.`key` = 'config_layout_id' AND s.value = l.layout_id)) " .
            "AND NOT EXISTS (SELECT 1 FROM `" . DB_PREFIX . "layout_module` m WHERE m.layout_id = l.layout_id AND m.code = 'tbank')"
        );
    }

    public function deleteEvents()
    {
        $this->load->model('extension/event');
        foreach (array_keys($this->eventRoutes()) as $code) {
            $this->model_extension_event->deleteEvent($code);
        }
        $this->db->query("DELETE FROM `" . DB_PREFIX . "layout_module` WHERE `code` = 'tbank'");
    }
