<?php
declare(strict_types=1);
namespace OcnBackup;

require_once __DIR__ . '/control_file.php';
require_once __DIR__ . '/entity_images.php';
require_once __DIR__ . '/entity_links.php';
require_once __DIR__ . '/entity_undo.php';
require_once __DIR__ . '/entity_fields.php';
require_once __DIR__ . '/entity_extra.php';

require_once __DIR__ . '/entity_safety.php';

require_once __DIR__.'/entity_batch.php';

final class Entity {
    use EntityBatch;
    use EntityLinks, EntityUndo, EntitySafety, EntityFields, EntityExtra;

    // Neither column names nor replacement values come from a form.
    private const CARD = [
        'product'=>[null,['model','sku','location','price','quantity','minimum','status','sort_order','image']],
        'product_description'=>['language_id',['name','description','tag','meta_title','meta_description','meta_keyword']],
        'product_image'=>['product_image_id',['image','sort_order']]
    ];

    private const TABLES = [
        'product' => ['product', 'product_description', 'product_image', 'product_attribute',
            'product_code', 'product_discount', 'product_filter', 'product_option', 'product_option_value',
            'product_subscription', 'product_related', 'product_reward', 'product_to_category',
            'product_to_download', 'product_to_layout', 'product_to_store', 'seo_url'],
        'category' => ['category', 'category_description', 'category_filter', 'category_path',
            'category_to_layout', 'category_to_store', 'seo_url'],
        'customer'=>['customer','address'],
        'manufacturer'=>['manufacturer','manufacturer_to_store','manufacturer_to_layout','seo_url'],
        'information'=>['information','information_description','information_to_store','information_to_layout','seo_url'],
        'setting'=>['setting'],
        'order' => ['order', 'order_product', 'order_option', 'order_history', 'order_subscription', 'order_total']
    ];

    private array $rows = [];
    private array $blockers = [];
    private array $schema = [];
    private array $references = [];

    private function __construct(private \mysqli $db, private string $source, private string $target,
        private string $prefix, private string $type, private int $id, private EntityImages $images) {
    }

    public static function run(string $source, string $target, string $prefix, string $type, int $id,
        ?string $digest = null, string $confirmation = ''): array {
        if (PHP_SAPI !== 'cli' || !in_array($type,['product','category','order'],true)) throw new \InvalidArgumentException();
        return self::process($source, $target, $prefix, $type, $id, $digest, $confirmation,
            (string)getenv('OCN_WEBROOT'), (string)getenv('OCN_ENTITY_IMAGES'), (string)getenv('OCN_DB_HOST'),
            (int)(getenv('OCN_DB_PORT') ?: 3306), (string)getenv('OCN_DB_USER'), (string)getenv('OCN_DB_PASSWORD'));
    }

    public static function admin(string $type, int $id, ?string $digest, string $confirmation, ?array $undo = null,
        ?array $checkpoint = null, int $operator = 0, bool $allowUndo = false, string $fields = ''): array {
        $engine = self::adminEngine();
        if (!isset(self::TABLES[$type]) || $id < 1 || ($undo !== null && ($digest === null
            || getenv('OCN_ENTITY_UNDO') !== '1' || empty($undo['checkpoint'])))) throw new \InvalidArgumentException();
        $checkpoint = $undo['checkpoint'] ?? $checkpoint;
        $operation = '';
        if ($digest !== null) {
            if (!$checkpoint || $confirmation !== 'TESTED_BACKED_UP_OFFLINE') throw new \InvalidArgumentException();
            $operation = self::operationKey($type,$id,$operator,$checkpoint['id'],$undo !== null);
        }
        $engine->whileIdle(static function () use (&$result, $type, $id, $digest, $confirmation, $undo, $checkpoint, $engine, $operator, $operation, $allowUndo, $fields) {
            if ($digest !== null) {
                if (!$undo) {
                    $job = $engine->safetyStatus($checkpoint['id'],self::scope($type,$id,$operator,$digest));
                    if ($job['state'] !== 'done' || $job['sha256'] !== $checkpoint['digest']) throw new \RuntimeException('safety');
                }
                if ($engine->entityJournal($operation)) throw new \RuntimeException('duplicate');
                $point = $checkpoint['id'];
                $vault = (string)getenv('OCN_BACKUP_DIR');
                RestoreHistory::record($vault,$point,$type,'unknown',$undo !== null);
            }
            $run = static fn() => self::process((string)getenv('OCN_RESTORE_DATABASE'), DB_DATABASE, DB_PREFIX, $type, $id,
                $digest, $confirmation, dirname(DIR_APPLICATION), getenv('OCN_RESTORE_DIR') . '/web/image',
                DB_HOSTNAME, (int)DB_PORT, (string)getenv('OCN_ENTITY_USER'), getenv('OCN_ENTITY_PASSWORD'), true, $undo, $engine, $operation, $fields);
            if ($digest === null) {
                $result = $run();
                return;
            }
            try {
                $engine->assertSafetyCopy($point, $checkpoint['digest']);
                $result = Writers::pause($run);
            } catch (\Throwable $error) {
                // After durable intent only the receipt and an explicit outcome check can resolve ambiguity.
                if (!$engine->entityJournal($operation)) {
                    RestoreHistory::record($vault,$point,$type,'failed',$undo !== null,resolve:true);
                }
                throw $error;
            }
            if ($allowUndo && $result['state']==='applied' && getenv('OCN_ENTITY_UNDO')==='1') {
                $result['undo_until'] = time()+300;
            }
            RestoreHistory::record($vault,$point,$type,$result['state'],$undo !== null,$result['undo_until'] ?? null,true);
        });
        if ($checkpoint) $result['checkpoint'] = $checkpoint;
        return $result;
    }

    private static function process(string $source, string $target, string $prefix, string $type, int $id,
        ?string $digest, string $confirmation, string $web, string $images, string $host, int $port,
        string $user, string $password, bool $held = false, ?array $undo = null, ?Engine $engine = null, string $operation = '', string $fields = ''): array {
        foreach ([$source, $target, $prefix] as $name) {
            if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $name)) throw new \InvalidArgumentException();
        }
        $vault = (string)getenv('OCN_BACKUP_DIR');
        if (DIRECTORY_SEPARATOR !== '/' || !isset(self::TABLES[$type])
            || $id < 1 || $id > 2147483647 || strcasecmp($source, $target) === 0
            || $web === '' || $web === '/' || realpath($web) !== $web || !is_dir($web)
            || !$vault || realpath($vault) !== $vault || !is_dir($vault) || (fileperms($vault) & 0077)
            || str_starts_with($vault . '/', $web . '/') || !$host || !$user) {
            throw new \InvalidArgumentException();
        }
        if (!$held) {
            $lock = ControlFile::open($vault . '/.lock', 'c');
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new \RuntimeException('busy');
        }
        try {
            mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
            $db = new \mysqli($host, $user, $password, $target, $port);
            $db->set_charset('utf8mb4');
            $db->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO', innodb_lock_wait_timeout=10");
            $db->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
            $db->begin_transaction();
            $job = new self($db, $source, $target, $prefix, $type, $id,
                new EntityImages($images, $web));
            if ($held) {
                $job->journal = $engine;
                $job->operation = $operation;
                $job->maintenance();
                $names = [];
                foreach (self::TABLES[$type] as $table) {
                    $names[] = $prefix.$table;
                    $db->query('SELECT 1 FROM ' . $job->table($target, $table) . ' LIMIT 0')->free();
                }
                $engine->assertEntityTriggers($names);
            }
            if ($type==='setting') return $undo ? $job->undoSetting($undo) : $job->setting($fields,$digest,$confirmation);
            if (isset($undo['fields'])) return $job->undoFields($undo);
            if ($undo !== null) return $job->reverseInsert($undo);
            if ($fields !== '') return $job->fields($fields,$digest,$confirmation,[$web,$images,$host,$port]);
            return $job->execute($digest, $confirmation, [$web, $images, $host, $port], $held);
        } finally {
            // Closing the dedicated session rolls back previews and uncommitted failures.
            if (isset($db)) $db->close();
            if (isset($lock)) fclose($lock);
        }
    }

    private function execute(?string $digest, string $confirmation, array $location, bool $admin): array {
        $tables = [];
        $count = 0;
        foreach (self::TABLES[$this->type] as $table) {
            $this->inspect($table, true);
            [$where, $args] = $this->condition($table);
            $from = $this->table($this->source, $table);
            $to = $this->table($this->target, $table);
            $order = implode(',', $this->schema[$table]['primary']);
            $columns=$this->importColumns($table);
            $rows = $this->query("SELECT $columns FROM $from WHERE $where ORDER BY $order LIMIT 5001", $args);
            $rows = $this->protectRows($table,$rows);
            $count += count($rows);
            if ($count > 5000) throw new \RuntimeException('size');
            $this->rows[$table] = $rows;
            $tables[$this->prefix . $table] = count($rows);
            if ($this->query("SELECT 1 FROM $to WHERE $where LIMIT 1", $args)) {
                $this->blockers[] = 'occupied:' . $table;
            }
            foreach ($rows as $row) {
                $this->conflicts($table, $row);
                if (isset($row['image']) && $row['image'] !== '') $this->images->add($row['image']);
            }
        }
        if (count($this->rows[$this->type]) !== 1) $this->blockers[] = 'missing_entity';
        $this->checkLinks();
        $this->extraLinks();
        $this->blockers = array_merge($this->blockers, $this->images->blockers);
        $plan = ['source' => $this->source, 'target' => $this->target, 'type' => $this->type, 'id' => $this->id,
            'tables' => $tables, 'files' => array_values($this->images->files)];
        $plan['components'] = [
            'attributes'=>count($this->rows['product_attribute'] ?? []),
            'options'=>count($this->rows['product_option'] ?? []),
            'values'=>count($this->rows['product_option_value'] ?? []),
            'images'=>count($this->images->files)
        ];
        $hash = hash('sha256', serialize([$plan, $this->rows, $this->schema, $this->references,
            $location,
            $this->query('SELECT @@hostname, @@port, CURRENT_USER()')]));
        if ($digest !== null) {
            if (!hash_equals($hash, $digest)) $this->blockers[] = 'changed';
            if ($confirmation !== 'TESTED_BACKED_UP_OFFLINE') $this->blockers[] = 'confirmation';
        }
        if ($this->blockers) {
            return $plan + ['state' => 'blocked', 'blockers' => array_values(array_unique($this->blockers)), 'digest' => null];
        }
        if ($digest !== null) {
            try {
                if ($admin) $before = $this->storeDigest();
                $this->insert();
                if ($admin) $plan['receipt'] = ['before'=>$before,'after'=>$this->storeDigest(),'counts'=>$tables];
                $this->images->publish();
            } catch (\Throwable $error) {
                $this->images->cleanup();
                throw $error;
            }
            // Lost replies during COMMIT are ambiguous. Never delete potentially referenced files then.
            if ($admin) $this->commitEntity($plan['receipt'], false);
            elseif (!$this->db->commit()) throw new \RuntimeException('commit');
        }
        return $plan + ['state' => $digest === null ? 'ready' : 'applied', 'digest' => $hash, 'blockers' => []];
    }

    private function condition(string $table): array {
        if ($table === 'product_related') return ['product_id=? OR related_id=?', [$this->id, $this->id]];
        if ($table !== 'seo_url') return [$this->type . '_id=?', [$this->id]];
        if (in_array($this->type,['manufacturer','information'],true)) return ["`key`=? AND `value`=?",[$this->type.'_id',(string)$this->id]];
        if ($this->type === 'product') return ["`key`='product_id' AND `value`=?", [(string)$this->id]];
        $path = $this->rows['category_path'];
        usort($path, static fn($a, $b) => $a['level'] <=> $b['level']);
        $ids = array_column($path, 'path_id');
        if ((int)end($ids) !== $this->id || count(array_unique($ids)) !== count($ids)
            || array_map('intval', array_column($path, 'level')) !== array_keys($path)
            || (int)($ids[count($ids)-2] ?? 0) !== (int)($this->rows['category'][0]['parent_id'] ?? 0)) {
            $this->blockers[] = 'category_path';
        }
        return ["`key`='path' AND `value`=?", [implode('_', $ids)]];
    }

    private function table(string $database, string $name): string {
        return "`$database`.`$this->prefix$name`";
    }

    private function query(string $sql, array $args = []): array {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    private function inspect(string $name, bool $write = false): void {
        if (isset($this->schema[$name])) return;
        $table = $this->prefix . $name;
        $metadata = [];
        foreach ([$this->source, $this->target] as $database) {
            $engine = $this->query('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?',
                [$database, $table]);
            if (($engine[0]['ENGINE'] ?? '') !== 'InnoDB') throw new \RuntimeException('schema');
            $columns = $this->db->query('SHOW FULL COLUMNS FROM ' . $this->table($database, $name))->fetch_all(MYSQLI_ASSOC);
            $primary = [];
            foreach ($columns as &$column) {
                if (!preg_match('/^[a-zA-Z0-9_]+$/D', $column['Field'])) throw new \RuntimeException('column');
                if (preg_match('/VIRTUAL|STORED|PERSISTENT|INVISIBLE/i', $column['Extra'])) throw new \RuntimeException('column');
                if ($column['Key'] === 'PRI') $primary[] = '`' . $column['Field'] . '`';
                if ($write && $database === $this->target && !in_array('insert', explode(',', $column['Privileges']), true)) {
                    $this->blockers[] = 'permission:' . $name;
                }
                unset($column['Privileges'], $column['Comment']);
            }
            unset($column);
            if (!$primary) throw new \RuntimeException('primary');
            $metadata[] = compact('columns', 'primary');
        }
        if ($metadata[0] !== $metadata[1]) throw new \RuntimeException('schema');
        if ($write && $this->query('SELECT 1 FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA=? AND EVENT_OBJECT_TABLE=?',
            [$this->target, $table])) $this->blockers[] = 'trigger:' . $name;
        $this->schema[$name] = $metadata[0];
    }

    private function insert(): void {
        foreach ($this->rows as $name => $rows) {
            if (!$rows) continue;
            $table = $this->table($this->target, $name);
            $columns = '`' . implode('`,`', array_keys($rows[0])) . '`';
            $params = implode(',', array_fill(0, count($rows[0]), '?'));
            $stmt = $this->db->prepare("INSERT INTO $table ($columns) VALUES ($params)");
            foreach ($rows as $row) {
                $stmt->execute(array_values($row));
                if ($stmt->affected_rows !== 1 || $this->db->warning_count) throw new \RuntimeException('insert');
            }
        }
    }
}
