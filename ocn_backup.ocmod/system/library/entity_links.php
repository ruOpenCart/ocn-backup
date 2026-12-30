<?php
declare(strict_types=1);
namespace OcnBackup;

trait EntityLinks {
    private function conflicts(string $name, array $row): void {
        $to = $this->table($this->target, $name);
        $primary = $this->schema[$name]['primary'];
        $args = [];
        foreach ($primary as $column) $args[] = $row[trim($column, '`')];
        $where = implode('=? AND ', $primary) . '=?';
        if ($this->query("SELECT 1 FROM $to WHERE $where LIMIT 1", $args)) {
            $this->blockers[] = 'duplicate:' . $name;
        }
        if ($name === 'seo_url') {
            if ($this->query("SELECT 1 FROM $to WHERE store_id=? AND language_id=? AND keyword=? LIMIT 1",
                [$row['store_id'], $row['language_id'], $row['keyword']])) $this->blockers[] = 'keyword';
        }
        if ($name === 'order') {
            if ((int)$row['invoice_no'] && $this->query("SELECT 1 FROM $to WHERE invoice_prefix=? AND invoice_no=? LIMIT 1",
                [$row['invoice_prefix'], $row['invoice_no']])) $this->blockers[] = 'invoice';
            if ((string)$row['transaction_id'] !== '' && $this->query("SELECT 1 FROM $to WHERE transaction_id=? LIMIT 1",
                [$row['transaction_id']])) $this->blockers[] = 'transaction';
        }
    }

    private function checkLinks(): void {
        $required = match ($this->type) {
            'order'=>['order_product','order_total'],
            'customer'=>[],
            'manufacturer'=>['manufacturer_to_store'],
            'information'=>['information_description','information_to_store'],
            default=>[$this->type.'_description']
        };
        foreach ($required as $name) {
            if (!$this->rows[$name]) $this->blockers[] = 'incomplete:' . $name;
        }
        $external = ['language', 'manufacturer', 'stock_status', 'weight_class', 'length_class', 'tax_class',
            'layout', 'store', 'attribute', 'customer_group', 'filter', 'option', 'option_value', 'subscription_plan',
            'category', 'download', 'product', 'customer', 'currency', 'marketing', 'order_status', 'subscription',
            'product_option', 'product_option_value'];
        if ($this->type==='customer') $external[]='country';
        $aliases = ['master_id' => 'product', 'related_id' => 'product', 'path_id' => 'category',
            'parent_id' => 'category', 'affiliate_id' => 'customer_affiliate'];
        foreach (['shipping', 'payment'] as $kind) {
            foreach (['country', 'zone', 'address'] as $ref) $aliases[$kind . '_' . $ref . '_id'] = $ref;
        }
        foreach ($external as $ref) $aliases[$ref . '_id'] = $ref;
        $options = array_column($this->rows['product_option'] ?? [], 'option_id', 'product_option_id');
        $products = array_column($this->rows['order_product'] ?? [], 'product_id', 'order_product_id');
        foreach ($this->rows as $table => $rows) {
            foreach ($rows as $row) {
                if ($table === 'product_option_value' && (!isset($options[$row['product_option_id']])
                    || $options[$row['product_option_id']] !== $row['option_id'])) $this->blockers[] = 'product_option';
                if (in_array($table, ['order_option', 'order_subscription'], true)
                    && (!isset($products[$row['order_product_id']]) || ($table === 'order_subscription'
                    && $products[$row['order_product_id']] !== $row['product_id']))) $this->blockers[] = 'order_product';
                foreach (array_intersect_key($row, $aliases) as $field => $value) {
                    $id = (int)$value;
                    $ref = $aliases[$field];
                    if (!$id) {
                        if (in_array($field, ['language_id', 'category_id', 'related_id', 'path_id', 'attribute_id',
                            'option_id', 'option_value_id', 'download_id', 'filter_id'], true)) {
                            $this->blockers[] = 'invalid:' . $field;
                        }
                        continue;
                    }
                    if ($this->type === 'product' && in_array($ref, ['product_option', 'product_option_value'], true)) continue;
                    if ($ref === $this->type && $id === $this->id) {
                        if (in_array($field, ['parent_id', 'master_id'], true)) $this->blockers[] = 'cycle';
                        continue;
                    }
                    $reference = $this->reference($ref, $id);
                    if (!$reference) continue;
                    if ($ref === 'option_value' && $reference['option_id'] !== $row['option_id']) $this->blockers[] = 'option_value';
                    if ($ref === 'address' && $reference['customer_id'] !== $row['customer_id']) $this->blockers[] = 'address';
                    if ($ref === 'product_option' && $reference['product_id'] !== ($products[$row['order_product_id']] ?? null)) {
                        $this->blockers[] = 'order_option';
                    }
                    if ($ref === 'product_option_value' && $reference['product_option_id'] !== $row['product_option_id']) {
                        $this->blockers[] = 'order_option_value';
                    }
                    if ($ref === 'category') $this->reference('category_path', $id);
                }
            }
        }
    }

    private function reference(string $table, int $id): ?array {
        $key = $table . ':' . $id;
        if (!isset($this->references[$key])) {
            $this->inspect($table);
            $field = match ($table) {
                'customer_affiliate' => 'customer_id',
                'category_path' => 'category_id',
                default => $table . '_id'
            };
            $order = implode(',', $this->schema[$table]['primary']);
            $read = fn(string $database) => $this->query('SELECT * FROM ' . $this->table($database, $table)
                . " WHERE `$field`=? ORDER BY $order LIMIT 501", [$id]);
            $source = $read($this->source);
            if (!$source || count($source) > 500 || $source !== $read($this->target)) {
                $this->blockers[] = 'dependency:' . $table;
            }
            $this->references[$key] = $source;
        }
        return $this->references[$key][0] ?? null;
    }
}
