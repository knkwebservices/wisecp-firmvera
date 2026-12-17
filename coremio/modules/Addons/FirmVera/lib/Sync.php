<?php
defined('CORE_FOLDER') or exit('You can not get in here!');
/**
 * FirmVera for WISECP: settings, queue, change scan and the records sent to FirmVera.
 *
 * Every external ID is built from the WISECP record ID, so it never changes when
 * names or emails change: {prefix}-client-12, {prefix}-invoice-1042 ...
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 * @link https://knkws.com
 */
class FirmveraWisecpSync
{
    const PRIORITY = [
        'company' => 10,
        'contact' => 20,
        'service' => 30,
        'renewal' => 35,
        'invoice' => 40,
        'payment' => 50,
        'refund' => 60,
        'event_ticket' => 70,
        'event_order' => 71,
    ];

    const MAX_ATTEMPTS = 8;
    const WRITE_GAP_US = 2200000; // about 27 writes a minute

    const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** WISECP invoice statuses that are real invoices FirmVera should have */
    const SENDABLE_INVOICE = ['unpaid', 'paid', 'refund', 'waiting'];

    const DEFAULTS = [
        'workspace_host' => '',
        'api_key' => '',
        'sync_clients' => '1',
        'sync_invoices' => '1',
        'sync_payments' => '1',
        'sync_services' => '1',
        'sync_renewals' => '1',
        'sync_timeline' => '0',
        'id_prefix' => 'wisecp',
        'invoice_prefix' => '',
        'debug_log' => '0',
    ];

    /** @var PDO */
    private $pdo;
    private $prefix = 'wisecp';
    /** @var FirmveraWisecpApiClient|null */
    private $api = null;
    private $writes = 0;
    private $settingsCache = null;
    private $currencyCache = [];
    private $errors = [];

    public function __construct()
    {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'ApiClient.php';
        $this->pdo = \WDB::PDO()->pdo;
    }

    // ================================================================ database

    /**
     * Runs a prepared statement. Rows come back as objects.
     */
    private function q($sql, array $params = [])
    {
        $st = $this->pdo->prepare($sql);
        $st->setFetchMode(PDO::FETCH_OBJ);
        $i = 1;
        foreach ($params as $v) {
            if ($v === null) {
                $st->bindValue($i, null, PDO::PARAM_NULL);
            } elseif (is_int($v) || is_bool($v)) {
                $st->bindValue($i, (int)$v, PDO::PARAM_INT);
            } else {
                $st->bindValue($i, (string)$v);
            }
            $i++;
        }
        $st->execute();
        return $st;
    }

    private function one($sql, array $params = [])
    {
        $row = $this->q($sql, $params)->fetch();
        return $row ?: null;
    }

    private function all($sql, array $params = [])
    {
        return $this->q($sql, $params)->fetchAll();
    }

    public static function tables()
    {
        $e = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            'CREATE TABLE IF NOT EXISTS `firmvera_settings` (
                `setting_key` varchar(64) NOT NULL,
                `setting_value` text NULL,
                `encrypted` tinyint(1) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`setting_key`)
            )' . $e,
            'CREATE TABLE IF NOT EXISTS `firmvera_queue` (
                `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `entity` varchar(32) NOT NULL,
                `local_key` varchar(64) NOT NULL,
                `priority` smallint(5) unsigned NOT NULL DEFAULT 50,
                `status` varchar(16) NOT NULL DEFAULT \'pending\',
                `attempts` smallint(5) unsigned NOT NULL DEFAULT 0,
                `last_error` text NULL,
                `link_id` varchar(80) NULL DEFAULT NULL,
                `available_at` int(10) unsigned NOT NULL DEFAULT 0,
                `created_at` int(10) unsigned NOT NULL DEFAULT 0,
                `updated_at` int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `fv_queue_item` (`entity`, `local_key`),
                KEY `fv_queue_next` (`status`, `available_at`, `priority`)
            )' . $e,
            'CREATE TABLE IF NOT EXISTS `firmvera_map` (
                `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `entity` varchar(32) NOT NULL,
                `local_key` varchar(64) NOT NULL,
                `external_id` varchar(128) NOT NULL,
                `remote_id` varchar(80) NULL DEFAULT NULL,
                `remote_state` varchar(32) NULL DEFAULT NULL,
                `payload_hash` char(40) NULL DEFAULT NULL,
                `parent_key` varchar(64) NULL DEFAULT NULL,
                `amount_cents` bigint(20) NOT NULL DEFAULT 0,
                `synced_at` int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `fv_map_item` (`entity`, `local_key`),
                KEY `fv_map_parent` (`entity`, `parent_key`)
            )' . $e,
            'CREATE TABLE IF NOT EXISTS `firmvera_log` (
                `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `level` varchar(10) NOT NULL,
                `entity` varchar(32) NULL DEFAULT NULL,
                `local_key` varchar(64) NULL DEFAULT NULL,
                `message` text NOT NULL,
                `created_at` int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `fv_log_time` (`created_at`)
            )' . $e,
        ];
    }

    public function install()
    {
        foreach (self::tables() as $sql) {
            $this->pdo->exec($sql);
        }
        if ($this->state('start_date') === null) {
            // New invoices and payments are sent from today. Older ones use the backfill buttons.
            $this->setState('start_date', date('Y-m-d H:i:s'));
        }
        $this->startInvoiceId();
    }

    /**
     * Invoices with a higher ID than this were created after the addon was turned on.
     * (WISECP saves an invoice's date as midnight, so the date can't tell.)
     */
    private function startInvoiceId()
    {
        $v = $this->state('start_invoice_id');
        if ($v === null) {
            $start = $this->state('start_date', date('Y-m-d H:i:s'));
            $row = $this->one('SELECT MAX(id) AS m FROM invoices WHERE cdate < ?', [substr($start, 0, 10) . ' 00:00:00']);
            $v = $row ? (int)$row->m : 0;
            $this->setState('start_invoice_id', $v);
        }
        return (int)$v;
    }

    public function uninstall()
    {
        foreach (['firmvera_queue', 'firmvera_map', 'firmvera_log', 'firmvera_settings'] as $t) {
            $this->pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
        }
    }

    // ================================================================ settings

    public function getSettings()
    {
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }
        $out = self::DEFAULTS;
        foreach ($this->all('SELECT setting_key, setting_value, encrypted FROM firmvera_settings') as $row) {
            if (substr($row->setting_key, 0, 1) === '_') {
                continue;
            }
            $value = (string)$row->setting_value;
            if ($row->encrypted && $value !== '') {
                $value = $this->decrypt($value);
            }
            $out[$row->setting_key] = $value;
        }
        if ($out['id_prefix'] === '') {
            $out['id_prefix'] = 'wisecp';
        }
        return $this->settingsCache = $out;
    }

    private function encrypt($value)
    {
        return (string)\Crypt::encode($value, \Config::get('crypt/system'));
    }

    private function decrypt($value)
    {
        $plain = \Crypt::decode($value, \Config::get('crypt/system'));
        return is_string($plain) ? $plain : '';
    }

    private function setSetting($key, $value, $encrypt = false)
    {
        $value = (string)$value;
        $stored = ($encrypt && $value !== '') ? $this->encrypt($value) : $value;
        $this->q(
            'INSERT INTO firmvera_settings (setting_key, setting_value, encrypted) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), encrypted = VALUES(encrypted)',
            [$key, $stored, $encrypt ? 1 : 0]
        );
        $this->settingsCache = null;
    }

    public function errors()
    {
        return $this->errors;
    }

    /**
     * Save the settings form. A blank API key keeps the saved one.
     */
    public function saveSettings(array $vars)
    {
        $this->errors = [];
        $host = strtolower(trim((string)($vars['workspace_host'] ?? '')));
        $host = rtrim(preg_replace('#^https?://#i', '', $host), '/');
        if ($host !== '' && !FirmveraWisecpApiClient::validHost($host)) {
            $this->errors[] = 'Enter just the workspace address, for example yourcompany.firmvera.com';
        }
        $prefix = strtolower(trim((string)($vars['id_prefix'] ?? '')));
        if ($prefix !== '' && !preg_match('/^[a-z0-9_.:@-]{1,30}$/', $prefix)) {
            $this->errors[] = 'The external ID prefix can use lowercase letters, numbers and . _ : @ - (up to 30 characters).';
        }
        $inv_prefix = trim((string)($vars['invoice_prefix'] ?? ''));
        if ($inv_prefix !== '' && !preg_match('/^[A-Za-z0-9_.\/#-]{1,20}$/', $inv_prefix)) {
            $this->errors[] = 'The invoice number prefix can use letters, numbers and . _ - / # (up to 20 characters).';
        }
        if ($this->errors) {
            return false;
        }

        $this->setSetting('workspace_host', $host);
        $key = trim((string)($vars['api_key'] ?? ''));
        if ($key !== '') {
            $this->setSetting('api_key', $key, true);
        }
        if ($prefix !== '') {
            $this->setSetting('id_prefix', $prefix);
        }
        $this->setSetting('invoice_prefix', $inv_prefix);
        foreach (['sync_clients', 'sync_invoices', 'sync_payments', 'sync_services', 'sync_renewals', 'sync_timeline', 'debug_log'] as $k) {
            $this->setSetting($k, !empty($vars[$k]) ? '1' : '0');
        }
        return true;
    }

    public function hasApiKey()
    {
        return $this->getSettings()['api_key'] !== '';
    }

    private function enabled($key)
    {
        return ($this->getSettings()[$key] ?? '0') === '1';
    }

    private function settingOn($key)
    {
        return $this->enabled($key) && $this->getSettings()['workspace_host'] !== '';
    }

    public function state($key, $default = null)
    {
        $row = $this->one('SELECT setting_value FROM firmvera_settings WHERE setting_key = ?', ['_' . $key]);
        return $row ? $row->setting_value : $default;
    }

    public function setState($key, $value)
    {
        $this->q(
            'INSERT INTO firmvera_settings (setting_key, setting_value, encrypted) VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            ['_' . $key, (string)$value]
        );
    }

    public function api()
    {
        $s = $this->getSettings();
        return new FirmveraWisecpApiClient($s['workspace_host'], $s['api_key']);
    }

    private function boot()
    {
        $this->prefix = $this->getSettings()['id_prefix'];
        $this->api = $this->api();
    }

    // =================================================================== queue

    public function add($entity, $key, $delay = 0)
    {
        $key = (string)$key;
        if (!isset(self::PRIORITY[$entity]) || $key === '' || $key === '0') {
            return;
        }
        $now = time();
        try {
            $row = $this->one('SELECT id, status FROM firmvera_queue WHERE entity = ? AND local_key = ?', [$entity, $key]);
            if ($row) {
                if ($row->status === 'failed') {
                    $this->q(
                        'UPDATE firmvera_queue SET status = \'pending\', attempts = 0, available_at = ?, updated_at = ? WHERE id = ?',
                        [$now + $delay, $now, (int)$row->id]
                    );
                }
                return;
            }
            $this->q(
                'INSERT INTO firmvera_queue (entity, local_key, priority, status, attempts, available_at, created_at, updated_at)
                 VALUES (?, ?, ?, \'pending\', 0, ?, ?, ?)',
                [$entity, $key, self::PRIORITY[$entity], $now + $delay, $now, $now]
            );
        } catch (\Throwable $e) {
            $this->log('error', 'Could not queue ' . $entity . ' #' . $key . ': ' . $e->getMessage());
        }
    }

    public function counts()
    {
        $out = ['pending' => 0, 'failed' => 0, 'needs_link' => 0];
        foreach ($this->all('SELECT status, COUNT(*) AS n FROM firmvera_queue GROUP BY status') as $r) {
            $out[$r->status] = (int)$r->n;
        }
        return $out;
    }

    public function syncedCount()
    {
        $row = $this->one('SELECT COUNT(*) AS n FROM firmvera_map');
        return $row ? (int)$row->n : 0;
    }

    /**
     * Send queued work.
     *
     * @return array writes, done, failed, paused
     */
    public function run($max_writes = 25, $throttle = false, $max_seconds = 50)
    {
        $summary = ['writes' => 0, 'done' => 0, 'failed' => 0, 'paused' => false];
        $this->boot();
        if (!$this->api->isConfigured()) {
            return $summary;
        }

        $this->scan();

        if ((int)$this->state('pause_until', 0) > time()) {
            $summary['paused'] = true;
            return $summary;
        }
        if ((int)$this->state('lock', 0) > time() - 600) {
            return $summary;
        }
        $this->setState('lock', time());

        $started = time();
        try {
            while ($summary['writes'] < $max_writes && (time() - $started) < $max_seconds) {
                $row = $this->one(
                    'SELECT * FROM firmvera_queue WHERE status = \'pending\' AND available_at <= ?
                     ORDER BY priority ASC, id ASC LIMIT 1',
                    [time()]
                );
                if (!$row) {
                    break;
                }

                $res = $this->runOne($row->entity, $row->local_key, $row->link_id);
                $summary['writes'] += $res['writes'];
                $now = time();

                switch ($res['result']) {
                    case 'done':
                    case 'skip':
                        $this->q('DELETE FROM firmvera_queue WHERE id = ?', [(int)$row->id]);
                        $summary['done']++;
                        break;

                    case 'paused':
                        $wait = max(60, (int)$res['retryAfter']);
                        $this->setState('pause_until', $now + $wait);
                        $this->q('UPDATE firmvera_queue SET available_at = ?, updated_at = ? WHERE id = ?', [$now + $wait, $now, (int)$row->id]);
                        $this->log('info', 'FirmVera rate limit reached. Pausing for ' . $wait . ' seconds.');
                        $summary['paused'] = true;
                        break 2;

                    case 'needs_link':
                        $this->q(
                            'UPDATE firmvera_queue SET status = \'needs_link\', last_error = ?, updated_at = ? WHERE id = ?',
                            [$res['error'], $now, (int)$row->id]
                        );
                        $summary['failed']++;
                        break;

                    case 'retry':
                        $attempts = (int)$row->attempts + 1;
                        $failed = $attempts >= self::MAX_ATTEMPTS;
                        $this->q(
                            'UPDATE firmvera_queue SET status = ?, attempts = ?, last_error = ?, available_at = ?, updated_at = ? WHERE id = ?',
                            [$failed ? 'failed' : 'pending', $attempts, $res['error'], $now + min(21600, 60 * (1 << min($attempts, 9))), $now, (int)$row->id]
                        );
                        if ($failed) {
                            $summary['failed']++;
                        }
                        break;

                    default:
                        $this->q(
                            'UPDATE firmvera_queue SET status = \'failed\', attempts = attempts + 1, last_error = ?, updated_at = ? WHERE id = ?',
                            [$res['error'], $now, (int)$row->id]
                        );
                        $summary['failed']++;
                }

                if ($throttle && $res['writes'] > 0) {
                    usleep(self::WRITE_GAP_US * $res['writes']);
                }
                $this->setState('lock', time());
            }
        } finally {
            $this->setState('lock', 0);
            $this->setState('last_run', time());
        }
        return $summary;
    }

    /**
     * Called by the WISECP cron (every minute). Sends at most every 2 minutes,
     * 25 records at a time, which stays under FirmVera's 30 writes a minute.
     *
     * @return array A short summary for WISECP's cron log
     */
    public function cronRun()
    {
        $this->boot();
        if (!$this->api->isConfigured()) {
            return ['skipped' => 'not-configured'];
        }
        if ((int)$this->state('last_run', 0) > time() - 110) {
            return ['skipped' => 'too-soon'];
        }

        // Once a day: refresh clients and services (unchanged ones are skipped
        // without an API call) and prune the log.
        $today = date('Y-m-d');
        if ($this->state('last_daily') !== $today) {
            $this->setState('last_daily', $today);
            $this->backfill('clients');
            $this->backfill('services');
            $this->q('DELETE FROM firmvera_log WHERE created_at < ?', [time() - 30 * 86400]);
        }

        return $this->run(25, false, 50);
    }

    // ================================================================= queueing

    public function queueClient($user_id)
    {
        if ($this->settingOn('sync_clients') && $this->clientRow($user_id)) {
            $this->add('company', $user_id);
            $this->add('contact', $user_id);
        }
    }

    /** Only new invoices, or ones already in FirmVera. Older ones are sent with the backfill button. */
    public function queueInvoice($invoice_id)
    {
        $invoice_id = (int)$invoice_id;
        if (!$this->settingOn('sync_invoices') || $invoice_id <= 0) {
            return;
        }
        if ($invoice_id > $this->startInvoiceId() || $this->map('invoice', $invoice_id)) {
            $this->add('invoice', $invoice_id);
        }
    }

    public function queueService($service_id)
    {
        if ($this->settingOn('sync_services')) {
            $this->add('service', $service_id);
        }
        if ($this->settingOn('sync_renewals')) {
            $this->add('renewal', $service_id);
        }
    }

    /**
     * Pick up changes WISECP raised no hook for: new invoices, payments and refunds on
     * invoices already in FirmVera, cancelled invoices, new clients, and new tickets
     * and orders. Only looks at records from the start date or already sent, so it
     * never starts an unwanted backfill. Records already in the
     * queue are left alone: one that FirmVera rejected stays failed until it changes in WISECP or
     * staff click Retry.
     */
    public function scan()
    {
        $s = $this->getSettings();
        try {
            if ($s['sync_clients'] === '1') {
                $this->scanNew('users', 'last_user_id', 'company', "type = 'member'");
            }

            if ($s['sync_invoices'] === '1') {
                $rows = $this->all(
                    "SELECT i.id FROM invoices i
                     LEFT JOIN firmvera_map m ON m.entity = 'invoice' AND m.local_key = i.id
                     LEFT JOIN firmvera_queue q ON q.entity = 'invoice' AND q.local_key = i.id
                     WHERE i.status IN ('unpaid','paid','refund','waiting') AND i.id > ? AND m.id IS NULL AND q.id IS NULL
                     LIMIT 500",
                    [$this->startInvoiceId()]
                );
                foreach ($rows as $r) {
                    $this->add('invoice', $r->id);
                }

                // Cancelled after being sent
                $rows = $this->all(
                    "SELECT i.id FROM invoices i
                     INNER JOIN firmvera_map m ON m.entity = 'invoice' AND m.local_key = i.id
                     LEFT JOIN firmvera_queue q ON q.entity = 'invoice' AND q.local_key = i.id
                     WHERE i.status = 'cancelled' AND m.remote_state = 'issued' AND q.id IS NULL"
                );
                foreach ($rows as $r) {
                    $this->add('invoice', $r->id);
                }
            }

            if ($s['sync_invoices'] === '1' && $s['sync_payments'] === '1') {
                // Payments and refunds in the ledger for invoices already in FirmVera
                $rows = $this->all(
                    "SELECT p.id, p.amount_in, p.amount_out FROM invoices_payments p
                     INNER JOIN firmvera_map inv ON inv.entity = 'invoice' AND inv.local_key = p.owner_id AND inv.remote_state = 'issued'
                     LEFT JOIN firmvera_map pm ON pm.entity IN ('payment','refund') AND pm.local_key = p.id
                     LEFT JOIN firmvera_queue q ON q.entity IN ('payment','refund') AND q.local_key = p.id
                     WHERE pm.id IS NULL AND q.id IS NULL
                     LIMIT 500"
                );
                foreach ($rows as $r) {
                    if ((float)$r->amount_in > 0) {
                        $this->add('payment', $r->id);
                    } elseif ((float)$r->amount_out > 0) {
                        $this->add('refund', $r->id);
                    }
                }

                // Paid or refunded invoices with nothing in the ledger (marked paid or refunded by hand)
                $rows = $this->all(
                    "SELECT i.id, i.status FROM invoices i
                     INNER JOIN firmvera_map m ON m.entity = 'invoice' AND m.local_key = i.id AND m.remote_state = 'issued'
                     LEFT JOIN firmvera_map pm ON pm.entity = 'payment' AND pm.local_key = CONCAT('inv', i.id)
                     LEFT JOIN firmvera_map rm ON rm.entity = 'refund' AND rm.local_key = CONCAT('inv', i.id)
                     LEFT JOIN firmvera_queue pq ON pq.entity = 'payment' AND pq.local_key = CONCAT('inv', i.id)
                     LEFT JOIN firmvera_queue rq ON rq.entity = 'refund' AND rq.local_key = CONCAT('inv', i.id)
                     WHERE (i.status = 'paid' AND pm.id IS NULL AND pq.id IS NULL) OR (i.status = 'refund' AND rm.id IS NULL AND rq.id IS NULL)
                     LIMIT 500"
                );
                foreach ($rows as $r) {
                    $ledger = $this->one(
                        'SELECT COUNT(*) AS n FROM invoices_payments WHERE owner_id = ? AND ' . ($r->status === 'paid' ? 'amount_in > 0' : 'amount_out > 0'),
                        [(int)$r->id]
                    );
                    if ($ledger && (int)$ledger->n === 0) {
                        $this->add($r->status === 'paid' ? 'payment' : 'refund', 'inv' . $r->id);
                    }
                }
            }

            if ($s['sync_timeline'] === '1') {
                $this->scanNew('tickets', 'last_ticket_id', 'event_ticket', 'user_id > 0');
                $this->scanNew('orders', 'last_order_id', 'event_order', 'user_id > 0');
            }
        } catch (\Throwable $e) {
            $this->log('error', 'Scan for changes failed: ' . $e->getMessage());
        }
    }

    /** New rows since the last scan. The first scan only records where to start. */
    private function scanNew($table, $stateKey, $entity, $where)
    {
        $max = $this->one('SELECT MAX(id) AS m FROM `' . $table . '`');
        $max = $max ? (int)$max->m : 0;
        $last = $this->state($stateKey);
        if ($last === null) {
            $this->setState($stateKey, $max);
            return;
        }
        if ($max > (int)$last) {
            $rows = $this->all('SELECT id FROM `' . $table . '` WHERE id > ? AND ' . $where . ' ORDER BY id ASC LIMIT 200', [(int)$last]);
            foreach ($rows as $r) {
                if ($entity === 'company') {
                    $this->queueClient($r->id);
                } else {
                    $this->add($entity, $r->id);
                }
            }
            $this->setState($stateKey, $max);
        }
    }

    /**
     * Queue existing records once.
     *
     * @param string $type clients, services or invoices
     * @param string|null $since Y-m-d, invoices only
     * @return int number of records queued
     */
    public function backfill($type, $since = null)
    {
        $s = $this->getSettings();
        $n = 0;

        if ($type === 'clients' && $s['sync_clients'] === '1') {
            foreach ($this->all("SELECT id FROM users WHERE type = 'member'") as $r) {
                $this->add('company', $r->id);
                $this->add('contact', $r->id);
                $n++;
            }
        }

        if ($type === 'services') {
            $rows = $this->all("SELECT id FROM users_products WHERE status IN ('active','suspended')");
            // Plus anything sent before that has closed since
            $closed = $this->all("SELECT local_key AS id FROM firmvera_map WHERE entity = 'service'");
            foreach (array_merge($rows, $closed) as $r) {
                if ($s['sync_services'] === '1') {
                    $this->add('service', $r->id);
                }
                if ($s['sync_renewals'] === '1') {
                    $this->add('renewal', $r->id);
                }
                $n++;
            }
        }

        if ($type === 'invoices' && $s['sync_invoices'] === '1') {
            $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$since) ? $since : '1970-01-01';
            $rows = $this->all(
                "SELECT id FROM invoices WHERE status IN ('unpaid','paid','refund','waiting') AND cdate >= ? ORDER BY id ASC",
                [$since . ' 00:00:00']
            );
            foreach ($rows as $r) {
                $this->add('invoice', $r->id);
                $n++;
            }
        }
        return $n;
    }

    // ======================================================= admin page helpers

    public function attention()
    {
        return $this->all("SELECT * FROM firmvera_queue WHERE status IN ('failed','needs_link') ORDER BY updated_at DESC LIMIT 100");
    }

    public function logs($limit = 100)
    {
        return $this->all('SELECT * FROM firmvera_log ORDER BY id DESC LIMIT ' . max(1, min(500, (int)$limit)));
    }

    public function retryAll()
    {
        $this->q("UPDATE firmvera_queue SET status = 'pending', attempts = 0, available_at = ?, updated_at = ? WHERE status = 'failed'", [time(), time()]);
    }

    public function retryItem($id)
    {
        $this->q("UPDATE firmvera_queue SET status = 'pending', attempts = 0, available_at = ?, updated_at = ? WHERE id = ?", [time(), time(), (int)$id]);
    }

    public function removeItem($id)
    {
        $this->q('DELETE FROM firmvera_queue WHERE id = ?', [(int)$id]);
    }

    public function linkItem($id, $link_id)
    {
        $link_id = trim((string)$link_id);
        if (!preg_match('/^(?!\.{1,2}$)[A-Za-z0-9_.:@-]{1,80}$/', $link_id)) {
            $this->errors = ['Enter the FirmVera ID exactly as FirmVera shows it.'];
            return false;
        }
        $this->q(
            "UPDATE firmvera_queue SET status = 'pending', link_id = ?, attempts = 0, available_at = ?, updated_at = ? WHERE id = ?",
            [$link_id, time(), time(), (int)$id]
        );
        // Records that were waiting on this one can go straight away
        $this->q("UPDATE firmvera_queue SET attempts = 0, available_at = ? WHERE status = 'pending'", [time()]);
        return true;
    }

    public function log($level, $message, $entity = null, $key = null)
    {
        if ($level === 'debug' && !$this->enabled('debug_log')) {
            return;
        }
        try {
            $this->q(
                'INSERT INTO firmvera_log (level, entity, local_key, message, created_at) VALUES (?, ?, ?, ?, ?)',
                [$level, $entity, $key === null ? null : (string)$key, mb_substr((string)$message, 0, 4000), time()]
            );
        } catch (\Throwable $e) {
            // Logging must never break a page or the cron
        }
    }

    // ================================================================ records

    private function runOne($entity, $key, $link_id = null)
    {
        $this->writes = 0;
        try {
            switch ($entity) {
                case 'company':
                    $r = $this->company((int)$key, $link_id);
                    break;
                case 'contact':
                    $r = $this->contact((int)$key, $link_id);
                    break;
                case 'invoice':
                    $r = $this->invoice((int)$key);
                    break;
                case 'payment':
                    $r = $this->payment((string)$key);
                    break;
                case 'refund':
                    $r = $this->refund((string)$key);
                    break;
                case 'service':
                    $r = $this->service((int)$key);
                    break;
                case 'renewal':
                    $r = $this->renewal((int)$key);
                    break;
                case 'event_ticket':
                    $r = $this->ticketEvent((int)$key);
                    break;
                case 'event_order':
                    $r = $this->orderEvent((int)$key);
                    break;
                default:
                    $r = $this->res('skip');
            }
        } catch (\Throwable $e) {
            $this->log('error', 'Internal error: ' . $e->getMessage(), $entity, $key);
            $r = $this->res('retry', 'Internal error: ' . $e->getMessage());
        }
        $r['writes'] = $this->writes;
        return $r;
    }

    private function clientRow($user_id)
    {
        return $this->one("SELECT * FROM users WHERE id = ? AND type = 'member'", [(int)$user_id]);
    }

    private function company($user_id, $link_id = null)
    {
        $u = $this->clientRow($user_id);
        if (!$u) {
            return $this->res('skip');
        }
        $person = trim($u->name . ' ' . $u->surname);
        if ($person === '') {
            $person = trim((string)$u->full_name);
        }
        $companyName = trim((string)$u->company_name);
        $name = $companyName !== '' ? $companyName : $person;
        if (mb_strlen($name) < 2) {
            $name = 'Client ' . $user_id;
        }
        $body = [
            'name' => $this->cut($name, 160),
            'legalName' => $companyName !== '' ? $this->cut($companyName, 160) : null,
            'email' => $this->email($u->email, 200),
            'phone' => $this->phone($u->phone),
            'status' => 'customer',
        ];
        if ($link_id) {
            $body['linkId'] = $link_id;
        }
        return $this->send('companies', 'company', $user_id, $this->ext('client', $user_id), $body);
    }

    /** The client's own login is their main contact */
    private function contact($user_id, $link_id = null)
    {
        $u = $this->clientRow($user_id);
        if (!$u) {
            return $this->res('skip');
        }
        $first = trim((string)$u->name);
        $last = trim((string)$u->surname);
        if ($first === '') {
            $parts = preg_split('/\s+/', trim((string)$u->full_name), 2);
            $first = $parts[0] ?? '';
            $last = $parts[1] ?? $last;
        }
        if ($first === '') {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($user_id);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $user_id),
            'firstName' => $this->cut($first, 80),
            'lastName' => $this->nullIfEmpty($this->cut($last, 80)),
            'email' => $this->email($u->email, 200),
            'workPhone' => $this->phone($u->phone),
        ];
        if ($link_id) {
            $body['linkId'] = $link_id;
        }
        return $this->send('contacts', 'contact', $user_id, $this->ext('client', $user_id) . '-primary', $body);
    }

    private function invoice($invoice_id)
    {
        $inv = $this->one('SELECT * FROM invoices WHERE id = ?', [(int)$invoice_id]);
        if (!$inv || !$this->clientRow($inv->user_id)) {
            return $this->res('skip');
        }
        $map = $this->map('invoice', $invoice_id);

        if ($inv->status === 'cancelled') {
            if (!$map || $map->remote_state !== 'issued') {
                return $this->res('skip');
            }
            $r = $this->call('invoices', $map->external_id, ['status' => 'cancelled']);
            if ($r['ok']) {
                $this->saveMap('invoice', $invoice_id, $map->external_id, $map->remote_id, 'cancelled', $map->payload_hash, $map->amount_cents);
                $this->log('debug', 'Cancelled invoices/' . $map->external_id, 'invoice', $invoice_id);
                return $this->res('done');
            }
            return $this->fromError($r, 'invoice', $invoice_id);
        }

        if (!in_array($inv->status, self::SENDABLE_INVOICE, true)) {
            return $this->res('skip'); // drafts and anything not yet a real invoice
        }
        if ($map && $map->remote_state === 'issued') {
            $this->queuePaymentsFor($invoice_id);
            return $this->res('skip');
        }

        $dep = $this->ensureCompany($inv->user_id);
        if ($dep !== true) {
            return $dep;
        }

        $currency = $this->currencyCode($inv->currency);
        $raw = [];
        $itemSum = 0;
        $items = $this->all('SELECT * FROM invoices_items WHERE owner_id = ? ORDER BY `rank` ASC, id ASC', [(int)$invoice_id]);
        foreach ($items as $it) {
            $qty = max(1, (int)$it->quantity);
            $amount = (float)$it->total_amount > 0 ? (float)$it->total_amount : (float)$it->amount * $qty;
            $desc = (string)$it->description;
            if ($qty > 1) {
                $desc .= ' (x' . $qty . ')';
            }
            $cents = $this->cents($amount, $currency);
            $itemSum += $cents;
            $raw[] = ['description' => $desc, 'cents' => $cents];
        }
        // WISECP keeps coupons and promotions on the invoice, not as lines
        $subtotal = $this->cents($inv->subtotal, $currency);
        if ($raw && $itemSum - $subtotal > 1) {
            $codes = trim(implode(', ', array_filter(array_map('trim', explode(',', (string)$inv->used_coupons)))));
            $raw[] = ['description' => $codes !== '' ? 'Discount ' . $codes : 'Discount', 'cents' => -($itemSum - $subtotal)];
        }
        $lines = $this->foldDiscounts($raw);
        if ($lines === null) {
            return $this->res('failed', 'Invoice lines add up to less than zero, so FirmVera cannot accept them.');
        }

        $lineTotal = 0;
        foreach ($lines as $l) {
            $lineTotal += $l['unitPriceCents'];
        }
        $total = $this->cents($inv->total, $currency);
        $tax = max(0, $total - $lineTotal);
        $bps = ($tax > 0 && $lineTotal > 0) ? (int)min(10000, round($tax / $lineTotal * 10000)) : 0;

        $issued = $this->ts($inv->cdate);
        $number = ltrim(trim((string)$inv->number), '#');
        if ($number === '') {
            $number = (string)$inv->id;
        }
        $body = [
            'status' => 'issued',
            'companyExternalId' => $this->ext('client', $inv->user_id),
            'number' => $this->cut($this->getSettings()['invoice_prefix'] . $number, 80),
            'currency' => $currency,
            'issuedAt' => $issued ? min($issued, time()) : time(),
            'dueDate' => $this->ts($inv->duedate),
            'recipientEmail' => $this->clientEmail($inv->user_id),
            'notes' => $this->nullIfEmpty($this->cut(strip_tags((string)$inv->notes), 2000)),
            'taxRateBps' => $bps,
            'lines' => $lines,
        ];

        $ext = $this->ext('invoice', $invoice_id);
        $r = $this->call('invoices', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'invoice', $invoice_id);
        }
        $data = $this->data($r);
        $remote_total = isset($data['totalCents']) ? (int)$data['totalCents'] : $total;
        $this->saveMap('invoice', $invoice_id, $ext, $data['id'] ?? null, 'issued', self::hash($body), $remote_total);
        $this->log('debug', 'Created invoices/' . $ext . ' (total ' . $remote_total . ')', 'invoice', $invoice_id);
        if (abs($remote_total - $total) > 1) {
            $this->log('info', 'Invoice total differs: WISECP ' . $total . ', FirmVera ' . $remote_total
                . ' (minor units). Usually a tax rounding difference.', 'invoice', $invoice_id);
        }
        $this->queuePaymentsFor($invoice_id);
        return $this->res('done');
    }

    private function queuePaymentsFor($invoice_id)
    {
        if (!$this->enabled('sync_payments')) {
            return;
        }
        $rows = $this->all('SELECT id, amount_in, amount_out FROM invoices_payments WHERE owner_id = ? ORDER BY id ASC', [(int)$invoice_id]);
        $hasIn = false;
        $hasOut = false;
        foreach ($rows as $r) {
            if ((float)$r->amount_in > 0) {
                $this->add('payment', $r->id);
                $hasIn = true;
            } elseif ((float)$r->amount_out > 0) {
                $this->add('refund', $r->id);
                $hasOut = true;
            }
        }
        $inv = $this->one('SELECT status FROM invoices WHERE id = ?', [(int)$invoice_id]);
        if ($inv && !$hasIn && in_array($inv->status, ['paid', 'refund'], true)) {
            $this->add('payment', 'inv' . (int)$invoice_id);
        }
        if ($inv && !$hasOut && $inv->status === 'refund') {
            $this->add('refund', 'inv' . (int)$invoice_id);
        }
    }

    /**
     * FirmVera lines can't be negative, so each discount is taken off the item
     * above it (or the largest items).
     */
    private function foldDiscounts(array $raw)
    {
        $lines = [];
        $negatives = [];
        foreach ($raw as $l) {
            if ($l['cents'] < 0) {
                $negatives[] = ['at' => count($lines) - 1, 'cents' => -$l['cents'], 'description' => $l['description']];
            } else {
                $lines[] = $l;
            }
        }
        foreach ($negatives as $neg) {
            $left = $neg['cents'];
            $order = $neg['at'] >= 0 ? [$neg['at']] : [];
            $byAmount = array_keys($lines);
            usort($byAmount, function ($a, $b) use ($lines) {
                return $lines[$b]['cents'] <=> $lines[$a]['cents'];
            });
            foreach ($byAmount as $i) {
                if (!in_array($i, $order, true)) {
                    $order[] = $i;
                }
            }
            foreach ($order as $i) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, $lines[$i]['cents']);
                if ($take <= 0) {
                    continue;
                }
                $lines[$i]['cents'] -= $take;
                $left -= $take;
                $label = trim(preg_replace('/\s+/', ' ', $neg['description']));
                $lines[$i]['description'] .= ' (less ' . ($label !== '' ? $label : 'discount') . ')';
            }
            if ($left > 0) {
                return null;
            }
        }
        if (!$lines) {
            $lines[] = ['description' => 'Invoice total', 'cents' => 0];
        }
        if (count($lines) > 100) {
            $extra = array_splice($lines, 99);
            $sum = 0;
            foreach ($extra as $e) {
                $sum += $e['cents'];
            }
            $lines[] = ['description' => count($extra) . ' more items', 'cents' => $sum];
        }
        $out = [];
        foreach ($lines as $l) {
            $desc = trim(preg_replace('/\s+/', ' ', strip_tags((string)$l['description'])));
            $out[] = [
                'description' => $this->cut($desc !== '' ? $desc : 'Item', 500),
                'quantity' => 1,
                'unitPriceCents' => max(0, min(100000000, (int)$l['cents'])),
            ];
        }
        return $out;
    }

    /**
     * A payment: a row in WISECP's payment ledger (local key is the row ID), or
     * "inv{id}" for an invoice marked paid with nothing in the ledger.
     */
    private function payment($key)
    {
        if ($this->map('payment', $key)) {
            return $this->res('skip');
        }
        if (strpos($key, 'inv') === 0) {
            $invoice_id = (int)substr($key, 3);
            $inv = $this->one('SELECT * FROM invoices WHERE id = ?', [$invoice_id]);
            if (!$inv || !in_array($inv->status, ['paid', 'refund'], true)) {
                return $this->res('skip');
            }
            $amountRaw = (float)$inv->total;
            $settledRaw = $inv->datepaid;
            $txRef = (string)$inv->pmethod;
            $user_id = (int)$inv->user_id;
        } else {
            $p = $this->one('SELECT * FROM invoices_payments WHERE id = ?', [(int)$key]);
            if (!$p || (float)$p->amount_in <= 0) {
                return $this->res('skip');
            }
            $invoice_id = (int)$p->owner_id;
            $inv = $this->one('SELECT * FROM invoices WHERE id = ?', [$invoice_id]);
            if (!$inv) {
                return $this->res('skip');
            }
            $amountRaw = (float)$p->amount_in;
            $settledRaw = $p->paid_at ?: $p->created_at;
            $txRef = trim((string)$p->pmethod . ' ' . (string)$p->transaction_id);
            $user_id = (int)$inv->user_id;
        }
        if (!$this->clientRow($user_id)) {
            return $this->res('skip');
        }
        $dep = $this->ensureInvoice($invoice_id);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->currencyCode($inv->currency);
        $amount = $this->cents($amountRaw, $currency);
        $remaining = $this->remaining($invoice_id);
        if ($remaining <= 0) {
            $this->log('info', 'Payment not sent: the FirmVera invoice is already fully paid.', 'payment', $key);
            return $this->res('skip');
        }
        if ($amount > $remaining) {
            $amount = $remaining;
        }
        if ($amount <= 0) {
            return $this->res('skip');
        }
        $ref = $this->prefix . '-pay-' . $key;
        $txRef = preg_replace('/\s+/', ' ', trim($txRef));
        if ($txRef !== '') {
            $ref .= ':' . str_replace(' ', '-', $txRef);
        }
        $settled = $this->ts($settledRaw) ?: time();
        $ext = $this->ext('payment', $key);
        $body = [
            'invoiceExternalId' => $this->ext('invoice', $invoice_id),
            'status' => 'settled',
            'transactionReference' => $this->cut($ref, 160),
            'settledAt' => min($settled, time()),
            'amountCents' => $amount,
            'currency' => $currency,
        ];
        $r = $this->call('payments', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'payment', $key);
        }
        $data = $this->data($r);
        $this->saveMap('payment', $key, $ext, $data['id'] ?? null, 'settled', null, $amount, (string)$invoice_id);
        $this->log('debug', 'Recorded payments/' . $ext . ' (' . $amount . ')', 'payment', $key);
        return $this->res('done');
    }

    /**
     * A refund: a ledger row with money going out (local key is the row ID), or
     * "inv{id}" for an invoice marked refunded with nothing in the ledger. It is
     * linked to the invoice's last payment and never refunds more than was paid.
     */
    private function refund($key)
    {
        if ($this->map('refund', $key)) {
            return $this->res('skip');
        }
        if (strpos($key, 'inv') === 0) {
            $invoice_id = (int)substr($key, 3);
            $inv = $this->one('SELECT * FROM invoices WHERE id = ?', [$invoice_id]);
            if (!$inv || $inv->status !== 'refund') {
                return $this->res('skip');
            }
            $amountRaw = null; // everything that was paid
            $when = $inv->refunddate;
            $ref = $this->prefix . '-refund-inv' . $invoice_id;
        } else {
            $p = $this->one('SELECT * FROM invoices_payments WHERE id = ?', [(int)$key]);
            if (!$p || (float)$p->amount_out <= 0) {
                return $this->res('skip');
            }
            $invoice_id = (int)$p->owner_id;
            $inv = $this->one('SELECT * FROM invoices WHERE id = ?', [$invoice_id]);
            if (!$inv) {
                return $this->res('skip');
            }
            $amountRaw = (float)$p->amount_out;
            $when = $p->paid_at ?: $p->created_at;
            $ref = $this->prefix . '-refund-' . $key . (trim((string)$p->transaction_id) !== '' ? ':' . preg_replace('/\s+/', '', $p->transaction_id) : '');
        }

        // Make sure its payments went first
        $this->queuePaymentsFor($invoice_id);
        $payment = $this->one(
            "SELECT * FROM firmvera_map WHERE entity = 'payment' AND parent_key = ? ORDER BY id DESC LIMIT 1",
            [(string)$invoice_id]
        );
        if (!$payment) {
            $pending = $this->one(
                "SELECT id FROM firmvera_queue WHERE entity = 'payment' AND status = 'pending' AND (local_key = ? OR local_key IN (SELECT id FROM invoices_payments WHERE owner_id = ?))",
                ['inv' . $invoice_id, $invoice_id]
            );
            return $pending ? $this->res('retry', 'Waiting for the payment on invoice #' . $invoice_id . ' to be sent first.')
                : $this->res('skip');
        }
        $paid = $this->one("SELECT SUM(amount_cents) AS s FROM firmvera_map WHERE entity = 'payment' AND parent_key = ?", [(string)$invoice_id]);
        $refunded = $this->one("SELECT SUM(amount_cents) AS s FROM firmvera_map WHERE entity = 'refund' AND parent_key = ?", [(string)$invoice_id]);
        $left = (int)($paid ? $paid->s : 0) - (int)($refunded ? $refunded->s : 0);
        $currency = $this->currencyCode($inv->currency);
        $amount = $amountRaw === null ? $left : min($left, $this->cents($amountRaw, $currency));
        if ($amount <= 0) {
            $this->log('info', 'Refund not sent: everything paid on this invoice has already been refunded in FirmVera.', 'refund', $key);
            return $this->res('skip');
        }

        $ext = $this->ext('refund', $key);
        $body = [
            'invoiceExternalId' => $this->ext('invoice', $invoice_id),
            'paymentExternalId' => $payment->external_id,
            'status' => 'settled',
            'transactionReference' => $this->cut($ref, 160),
            'settledAt' => min($this->ts($when) ?: time(), time()),
            'amountCents' => $amount,
            'currency' => $currency,
            'reason' => 'Refunded in WISECP',
        ];
        $r = $this->call('refunds', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'refund', $key);
        }
        $data = $this->data($r);
        $this->saveMap('refund', $key, $ext, $data['id'] ?? null, 'settled', null, $amount, (string)$invoice_id);
        $this->log('debug', 'Recorded refunds/' . $ext . ' (' . $amount . ')', 'refund', $key);
        return $this->res('done');
    }

    private function serviceRow($service_id)
    {
        $s = $this->one('SELECT * FROM users_products WHERE id = ?', [(int)$service_id]);
        if (!$s || !$this->clientRow($s->owner_id)) {
            return null;
        }
        $opts = json_decode((string)$s->options, true);
        $opts = is_array($opts) ? $opts : [];
        $label = '';
        foreach (['domain', 'hostname'] as $k) {
            if (!empty($opts[$k]) && is_string($opts[$k])) {
                $label = $opts[$k];
                break;
            }
        }
        $name = trim((string)$s->name) !== '' ? trim((string)$s->name) : 'Service ' . $s->id;
        if ($s->type === 'domain') {
            $s->display_name = 'Domain renewal - ' . $name;
        } else {
            $s->display_name = ($label !== '' && stripos($name, $label) === false) ? $name . ' - ' . $label : $name;
        }
        return $s;
    }

    /** Price per month, in minor units. */
    private function monthlyCents($s, $currency)
    {
        $time = max(1, (int)$s->period_time);
        $price = (float)$s->amount;
        switch ($s->period) {
            case 'hour':
                $months = $time / 730;
                break;
            case 'day':
                $months = $time * 12 / 365;
                break;
            case 'week':
                $months = $time * 12 / 52;
                break;
            case 'month':
                $months = $time;
                break;
            case 'year':
                $months = $time * 12;
                break;
            default:
                return 0; // one time or free
        }
        return (int)round($this->cents($price, $currency) / $months);
    }

    private function service($service_id)
    {
        $s = $this->serviceRow($service_id);
        if (!$s) {
            return $this->res('skip');
        }
        $map = $this->map('service', $service_id);
        $statuses = ['active' => 'active', 'suspended' => 'paused', 'cancelled' => 'cancelled'];
        $status = $statuses[$s->status] ?? null;
        if ($status === null || ($status === 'cancelled' && !$map)) {
            return $this->res('skip'); // waiting or in process, or closed before it was ever sent
        }
        $dep = $this->ensureCompany($s->owner_id);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->currencyCode($s->amount_cid);
        $qty = max(1, (int)$s->qty);
        $module = strtolower((string)$s->module);
        if ($s->type === 'server' || preg_match('/proxmox|solusvm|virtualizor|virtfusion|vps|dedicated/', $module)) {
            $category = 'server';
        } elseif ($s->type === 'hosting' && stripos($s->name, 'reseller') !== false) {
            $category = 'reseller_hosting';
        } elseif ($s->type === 'hosting') {
            $category = 'hosting';
        } else {
            $category = 'managed_service';
        }
        $body = [
            'companyExternalId' => $this->ext('client', $s->owner_id),
            'name' => $this->cut($s->display_name, 180),
            'category' => $category,
            'currency' => $currency,
            'quantity' => min(100000, $qty),
            'unitPriceCents' => (int)round($this->monthlyCents($s, $currency) / $qty),
            'status' => $status,
            'startedAt' => $this->ts($s->cdate),
            'endedAt' => $status === 'cancelled' ? ($this->ts($s->cancel_date) ?: ($this->ts($s->terminated_date) ?: time())) : null,
        ];
        return $this->send('services', 'service', $service_id, $this->ext('service', $service_id), $body);
    }

    private function renewal($service_id)
    {
        $s = $this->serviceRow($service_id);
        if (!$s || !in_array($s->period, ['hour', 'day', 'week', 'month', 'year'], true) || !$this->ts($s->duedate)) {
            return $this->res('skip');
        }
        $map = $this->map('renewal', $service_id);
        $closed = $s->status === 'cancelled';
        if (!in_array($s->status, ['active', 'suspended'], true) && !($closed && $map)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($s->owner_id);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->currencyCode($s->amount_cid);
        $body = [
            'companyExternalId' => $this->ext('client', $s->owner_id),
            'contractName' => $this->cut($s->display_name, 180),
            'renewalDate' => $this->ts($s->duedate),
            'currency' => $currency,
            'currentMrrCents' => $this->monthlyCents($s, $currency),
        ];
        if ($closed) {
            $body['stage'] = 'cancelled';
        }
        return $this->send('renewals', 'renewal', $service_id, $this->ext('renewal', $service_id), $body);
    }

    private function ticketEvent($ticket_id)
    {
        if ($this->map('event_ticket', $ticket_id)) {
            return $this->res('skip');
        }
        $t = $this->one('SELECT id, user_id, title, ctime FROM tickets WHERE id = ?', [(int)$ticket_id]);
        if (!$t || (int)$t->user_id <= 0 || !$this->clientRow($t->user_id)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($t->user_id);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $t->user_id),
            'eventType' => 'wisecp.ticket_opened',
            'subject' => $this->cut('Ticket #' . $t->id . ' opened: ' . $t->title, 200),
            'occurredAt' => min($this->ts($t->ctime) ?: time(), time()),
        ];
        return $this->send('timeline-events', 'event_ticket', $ticket_id, $this->ext('ticket', $ticket_id), $body);
    }

    private function orderEvent($order_id)
    {
        if ($this->map('event_order', $order_id)) {
            return $this->res('skip');
        }
        $o = $this->one('SELECT id, user_id, ordernum, amount, currency, cdate FROM orders WHERE id = ?', [(int)$order_id]);
        if (!$o || !$this->clientRow($o->user_id)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($o->user_id);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $o->user_id),
            'eventType' => 'wisecp.order_placed',
            'subject' => $this->cut('Order #' . ($o->ordernum ?: $o->id) . ' placed (' . number_format((float)$o->amount, 2) . ' '
                . $this->currencyCode($o->currency) . ')', 200),
            'occurredAt' => min($this->ts($o->cdate) ?: time(), time()),
        ];
        return $this->send('timeline-events', 'event_order', $order_id, $this->ext('order', $order_id), $body);
    }

    // ================================================================ helpers

    private function ensureCompany($user_id)
    {
        if ($this->map('company', $user_id)) {
            return true;
        }
        // Already waiting for the admin to link it: don't ask FirmVera again
        $waiting = $this->one(
            "SELECT id FROM firmvera_queue WHERE entity = 'company' AND local_key = ? AND status = 'needs_link'",
            [(string)$user_id]
        );
        if ($waiting) {
            return $this->res('retry', 'Waiting for client #' . $user_id . ' to be linked in FirmVera.');
        }
        $r = $this->company($user_id);
        if ($this->map('company', $user_id)) {
            return true;
        }
        if ($r['result'] === 'needs_link') {
            $this->add('company', $user_id);
            $this->q(
                "UPDATE firmvera_queue SET status = 'needs_link', last_error = ?, updated_at = ? WHERE entity = 'company' AND local_key = ?",
                [$r['error'], time(), (string)$user_id]
            );
            return $this->res('retry', 'Waiting for client #' . $user_id . ' to be linked in FirmVera.');
        }
        return $r['result'] === 'skip' ? $this->res('skip') : $r;
    }

    private function ensureInvoice($invoice_id)
    {
        $map = $this->map('invoice', $invoice_id);
        if ($map && $map->remote_state === 'issued') {
            return true;
        }
        if ($map) {
            return $this->res('skip');
        }
        $r = $this->invoice($invoice_id);
        $map = $this->map('invoice', $invoice_id);
        if ($map && $map->remote_state === 'issued') {
            return true;
        }
        return $r['result'] === 'skip' ? $this->res('skip') : $r;
    }

    private function remaining($invoice_id)
    {
        $map = $this->map('invoice', $invoice_id);
        $total = $map ? (int)$map->amount_cents : 0;
        $paid = $this->one("SELECT SUM(amount_cents) AS s FROM firmvera_map WHERE entity = 'payment' AND parent_key = ?", [(string)$invoice_id]);
        return $total - (int)($paid ? $paid->s : 0);
    }

    private function send($resource, $entity, $key, $external_id, array $body)
    {
        $hash = self::hash($body);
        $map = $this->map($entity, $key);
        if ($map && $map->payload_hash === $hash) {
            return $this->res('skip');
        }
        $r = $this->call($resource, $external_id, $body);
        if (!$r['ok']) {
            return $this->fromError($r, $entity, $key);
        }
        $data = $this->data($r);
        $this->saveMap($entity, $key, $external_id, $data['id'] ?? ($map ? $map->remote_id : null), 'synced', $hash, 0);
        $this->log('debug', ($r['status'] === 201 ? 'Created ' : 'Updated ') . $resource . '/' . $external_id, $entity, $key);
        return $this->res('done');
    }

    private function call($resource, $external_id, array $body)
    {
        $this->writes++;
        return $this->api->sync($resource, $external_id, $body);
    }

    private function fromError(array $r, $entity, $key)
    {
        $msg = 'HTTP ' . $r['status'] . ': ' . $r['error'] . ($r['code'] !== '' ? ' (' . $r['code'] . ')' : '');
        if ($r['status'] === 429) {
            $out = $this->res('paused', $msg);
            $out['retryAfter'] = $r['retryAfter'];
            return $out;
        }
        if ($r['status'] === 409 && stripos($r['error'], 'bound to another external ID') !== false) {
            $this->log('error', 'That FirmVera record is already linked to a different record on this API key. ' . $msg, $entity, $key);
            return $this->res('needs_link', 'That FirmVera record is already linked to a different record on this API key. '
                . 'Use a separate FirmVera API key for each install, or link a different FirmVera record. ' . $msg);
        }
        if ($r['status'] === 409 && $entity === 'invoice' && stripos($r['error'], 'invoice number') !== false) {
            $this->log('error', $msg, $entity, $key);
            return $this->res('failed', 'Another invoice in FirmVera already uses this number. If another billing system '
                . 'also sends invoices to this workspace, set an invoice number prefix in Settings, then click Retry. ' . $msg);
        }
        if ($r['status'] === 409 && in_array($entity, ['company', 'contact'], true)) {
            $this->log('info', 'Possible match already in FirmVera. Link it on the FirmVera page. ' . $msg, $entity, $key);
            return $this->res('needs_link', 'FirmVera already has a matching record. Enter its FirmVera ID to link it, or remove it. ' . $msg);
        }
        $this->log('error', $msg, $entity, $key);
        if ($r['status'] === 0 || $r['status'] >= 500 || $r['status'] === 401 || $r['status'] === 403) {
            return $this->res('retry', $msg);
        }
        return $this->res('failed', $msg);
    }

    private function res($result, $error = '')
    {
        return ['result' => $result, 'writes' => 0, 'error' => $error, 'retryAfter' => 0];
    }

    private function data(array $r)
    {
        return (is_array($r['body']) && isset($r['body']['data']) && is_array($r['body']['data'])) ? $r['body']['data'] : [];
    }

    private function map($entity, $key)
    {
        return $this->one('SELECT * FROM firmvera_map WHERE entity = ? AND local_key = ?', [$entity, (string)$key]);
    }

    private function saveMap($entity, $key, $external_id, $remote_id, $state, $hash, $amount, $parent = null)
    {
        $this->q(
            'INSERT INTO firmvera_map (entity, local_key, external_id, remote_id, remote_state, payload_hash, parent_key, amount_cents, synced_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE external_id = VALUES(external_id), remote_id = VALUES(remote_id), remote_state = VALUES(remote_state),
                payload_hash = VALUES(payload_hash), parent_key = VALUES(parent_key), amount_cents = VALUES(amount_cents), synced_at = VALUES(synced_at)',
            [$entity, (string)$key, $external_id, $remote_id, $state, $hash, $parent, (int)$amount, time()]
        );
    }

    private static function hash(array $body)
    {
        return substr(hash('sha256', (string)json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 40);
    }

    private function ext($type, $id)
    {
        return $this->prefix . '-' . $type . '-' . $id;
    }

    private function clientEmail($user_id)
    {
        $u = $this->clientRow($user_id);
        return $u ? $this->email($u->email, 254) : null;
    }

    private function currencyCode($id)
    {
        $id = (int)$id;
        if (!isset($this->currencyCache[$id])) {
            $row = $id > 0 ? $this->one('SELECT code FROM currencies WHERE id = ?', [$id]) : null;
            $code = $row ? strtoupper(trim((string)$row->code)) : '';
            $this->currencyCache[$id] = preg_match('/^[A-Z]{3}$/', $code) ? $code : 'USD';
        }
        return $this->currencyCache[$id];
    }

    private function cents($amount, $currency)
    {
        $decimals = 2;
        if (in_array($currency, self::ZERO_DECIMAL, true)) {
            $decimals = 0;
        } elseif (in_array($currency, self::THREE_DECIMAL, true)) {
            $decimals = 3;
        }
        return (int)round((float)$amount * (10 ** $decimals));
    }

    /** WISECP stores dates in its own timezone. Empty and zero dates return null. */
    private function ts($date)
    {
        $date = trim((string)$date);
        if ($date === '' || strpos($date, '0000-00-00') === 0 || strpos($date, '1881-') === 0 || strpos($date, '1970-01-01') === 0) {
            return null;
        }
        $t = strtotime($date);
        return ($t && $t > 0) ? $t : null;
    }

    private function phone($value)
    {
        $value = trim((string)$value);
        if (strpos($value, '|') !== false) {
            // WISECP keeps the country code apart: "1|3175551234"
            list($cc, $num) = explode('|', $value, 2);
            $value = trim($cc) !== '' ? '+' . trim($cc) . ' ' . trim($num) : trim($num);
        }
        return $value === '' ? null : $this->cut($value, 50);
    }

    private function email($value, $max)
    {
        $value = trim((string)$value);
        if ($value === '' || strlen($value) > $max || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return $value;
    }

    private function cut($value, $max)
    {
        $value = trim(html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8'));
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    private function nullIfEmpty($value)
    {
        return ($value === null || $value === '') ? null : $value;
    }
}
