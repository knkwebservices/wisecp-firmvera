<?php
/**
 * FirmVera for WISECP
 *
 * Keeps FirmVera (firmvera.com) up to date with WISECP: clients, invoices, payments,
 * refunds, services and renewals, through the FirmVera Workspace Billing API.
 *
 * Built by K & K Web Services (https://knkws.com) for FirmVera.
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 */

namespace WISECP\Modules\Addons;

use AddonModule;
use FirmveraWisecpSync;

defined('CORE_FOLDER') or exit('You can not get in here!');

require_once __DIR__ . DS . 'lib' . DS . 'Sync.php';

class FirmVera extends AddonModule
{
    public string $version = '1.0.0';

    const CSRF_FORM = 'firmvera';

    /** @var FirmveraWisecpSync|null */
    private $sync;

    // FirmVera keeps its settings on its own page
    public function fields(): array
    {
        return [];
    }

    public function save_fields($fields = [])
    {
        return $fields;
    }

    public function enable(): bool
    {
        try {
            $this->sync()->install();
        } catch (\Throwable $e) {
            error_log('FirmVera install: ' . $e->getMessage());
            return false;
        }
        return true;
    }

    public function disable(): bool
    {
        // Data is kept; sending picks up again when the addon is turned back on
        return true;
    }

    public function uninstall(): bool
    {
        try {
            $this->sync()->uninstall();
        } catch (\Throwable $e) {
            error_log('FirmVera uninstall: ' . $e->getMessage());
        }
        return true;
    }

    private function sync(): FirmveraWisecpSync
    {
        if ($this->sync === null) {
            $this->sync = new FirmveraWisecpSync();
        }
        return $this->sync;
    }

    // ------------------------------------------------------------------
    // Admin area: Tools > Addons > FirmVera
    // ------------------------------------------------------------------

    public function adminArea(): array
    {
        $sync = $this->sync();
        $sync->install(); // creates any missing tables after an update
        $posted = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';

        if ($posted) {
            if (!$this->tokenValid()) {
                $this->redirect(['msg' => 'expired']);
            }
            $this->handlePost($sync);
        }

        $counts = $sync->counts();
        $vars = [
            'settings' => $sync->getSettings(),
            'has_key' => $sync->hasApiKey(),
            'counts' => $counts,
            'synced' => $sync->syncedCount(),
            'last_run' => (int)$sync->state('last_run', 0),
            'paused_until' => (int)$sync->state('pause_until', 0),
            'attention' => $sync->attention(),
            'logs' => $sync->logs(100),
            'message' => $this->message(),
            'token' => (string)\Validation::get_csrf_token(self::CSRF_FORM, false),
            'action' => $this->area_link,
            'since' => date('Y-01-01'),
        ];

        ob_start();
        include __DIR__ . DS . 'views' . DS . 'admin.php';
        $content = (string)ob_get_clean();

        return [
            'page_title' => 'FirmVera',
            'content' => \Controllers::csp_nonce_tags($content),
        ];
    }

    private function handlePost(FirmveraWisecpSync $sync): void
    {
        $do = (string)($_POST['do'] ?? '');
        switch ($do) {
            case 'save':
                $post = array_map(fn($v) => is_scalar($v) ? (string)$v : '', $_POST);
                if ($sync->saveSettings($post)) {
                    $this->redirect(['msg' => 'saved']);
                }
                $this->flash = ['error', implode(' ', $sync->errors())];
                return;

            case 'test':
                $r = $sync->api()->test();
                if ($r['ok']) {
                    $this->redirect(['msg' => 'test_ok']);
                }
                $this->flash = ['error', 'Connection failed. ' . ($r['status'] ? 'HTTP ' . $r['status'] . ': ' : '') . $r['error']];
                return;

            case 'run':
                $sum = $sync->run(25, true, 55);
                $this->redirect(['msg' => 'ran', 'w' => $sum['writes'], 'd' => $sum['done'], 'f' => $sum['failed'], 'p' => $sum['paused'] ? 1 : 0]);
                // no break: redirect() ends the request

            case 'backfill':
                $type = (string)($_POST['type'] ?? '');
                if (in_array($type, ['clients', 'services', 'invoices'], true)) {
                    $n = $sync->backfill($type, $_POST['since'] ?? null);
                    $this->redirect(['msg' => 'queued', 'n' => $n]);
                }
                $this->redirect([]);
                // no break

            case 'retry_all':
                $sync->retryAll();
                $this->redirect(['msg' => 'retrying']);
                // no break

            case 'retry':
                $sync->retryItem((int)($_POST['id'] ?? 0));
                $this->redirect(['msg' => 'retrying']);
                // no break

            case 'remove':
                $sync->removeItem((int)($_POST['id'] ?? 0));
                $this->redirect(['msg' => 'removed']);
                // no break

            case 'link':
                if ($sync->linkItem((int)($_POST['id'] ?? 0), (string)($_POST['link_id'] ?? ''))) {
                    $this->redirect(['msg' => 'linked']);
                }
                $this->flash = ['error', implode(' ', $sync->errors())];
                return;

            case 'resume':
                $sync->setState('pause_until', 0);
                $this->redirect(['msg' => 'resumed']);
        }
    }

    /** @var array|null [type, text] set when a form failed and the page is shown again */
    private $flash = null;

    private function message(): ?array
    {
        if ($this->flash) {
            return $this->flash;
        }
        $g = fn($k) => (int)($_GET[$k] ?? 0);
        switch ((string)($_GET['msg'] ?? '')) {
            case 'saved':
                return ['success', 'Settings saved.'];
            case 'test_ok':
                return ['success', 'Connected to FirmVera.'];
            case 'ran':
                $t = 'Sent ' . $g('d') . ' item(s) using ' . $g('w') . ' API write(s).';
                if ($g('f')) {
                    $t .= ' ' . $g('f') . ' need attention.';
                }
                if ($g('p')) {
                    $t .= ' FirmVera asked us to slow down, so sending is paused for a moment.';
                }
                return ['success', $t];
            case 'queued':
                return ['success', $g('n') . ' record(s) queued. They are sent in batches by the cron, or use Send now.'];
            case 'retrying':
                return ['success', 'Failed items will be retried.'];
            case 'removed':
                return ['success', 'Item removed from the queue.'];
            case 'linked':
                return ['success', 'Linked. It will be sent with the next batch.'];
            case 'resumed':
                return ['success', 'Sending resumed.'];
            case 'expired':
                return ['error', 'Your session expired. Please try again.'];
        }
        return null;
    }

    private function tokenValid(): bool
    {
        $token = (string)($_POST['_fv_token'] ?? '');
        return $token !== '' && \Validation::verify_csrf_token($token, self::CSRF_FORM, true);
    }

    private function redirect(array $params): void
    {
        $url = $this->area_link;
        if ($params) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: ' . $url, true, 303);
        exit;
    }
}
