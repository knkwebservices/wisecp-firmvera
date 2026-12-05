<?php
/**
 * FirmVera for WISECP
 * hooks.php: loaded on every request. Hooks only add work to the queue, so FirmVera
 * never slows WISECP down. The cron job also scans for changes, so nothing is missed
 * when a hook doesn't fire.
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 * @link https://knkws.com K & K Web Services
 */

defined('CORE_FOLDER') or exit('You can not get in here!');

if (!function_exists('firmvera_addon_enabled')) {
    function firmvera_addon_enabled(): bool
    {
        $config = Modules::Config('Addons', 'FirmVera');
        return is_array($config) && !empty($config['status']);
    }
}

if (!function_exists('firmvera_hook_id')) {
    /** Finds a record ID in a hook's arguments: an int, or an array/object with an id */
    function firmvera_hook_id(array $args, array $keys = ['id']): int
    {
        foreach ($args as $a) {
            if (is_int($a) || (is_string($a) && ctype_digit($a))) {
                return (int) $a;
            }
            foreach ($keys as $k) {
                if (is_array($a) && isset($a[$k]) && is_numeric($a[$k])) {
                    return (int) $a[$k];
                }
                if (is_object($a) && isset($a->{$k}) && is_numeric($a->{$k})) {
                    return (int) $a->{$k};
                }
            }
        }
        return 0;
    }
}

if (!function_exists('firmvera_hook')) {
    function firmvera_hook(string $what, array $args): void
    {
        if (!firmvera_addon_enabled()) {
            return;
        }
        try {
            require_once __DIR__ . DS . 'lib' . DS . 'Sync.php';
            $sync = new FirmveraWisecpSync();
            switch ($what) {
                case 'client':
                    $id = firmvera_hook_id($args, ['id', 'user_id']);
                    if ($id > 0) {
                        $sync->queueClient($id);
                    }
                    break;
                case 'invoice':
                    $id = firmvera_hook_id($args, ['id', 'invoice_id']);
                    if ($id > 0) {
                        $sync->queueInvoice($id);
                    }
                    break;
                case 'service':
                    $id = firmvera_hook_id($args, ['id', 'service_id', 'order_id']);
                    if ($id > 0) {
                        $sync->queueService($id);
                    }
                    break;
            }
        } catch (\Throwable $e) {
            error_log('FirmVera hook ' . $what . ': ' . $e->getMessage());
        }
    }
}

foreach (['action:user.created', 'action:user.updated', 'action:user.status_changed'] as $hook) {
    Hook::add($hook, 100, function (...$args) {
        firmvera_hook('client', $args);
        return null;
    });
}

foreach ([
    'action:invoice.created', 'action:invoice.created.any', 'action:invoice.created_manually',
    'action:invoice.status_changed', 'action:invoice.payment_added', 'action:invoice.payment_recorded',
    'action:invoice.payment_deleted', 'action:invoice.cash_recorded', 'action:invoice.refunded_via_module',
    'action:invoice.formalized', 'action:invoice.gateway_changed',
] as $hook) {
    Hook::add($hook, 100, function (...$args) {
        firmvera_hook('invoice', $args);
        return null;
    });
}

foreach ([
    'action:service.created', 'action:service.updated', 'action:service.status_changed', 'action:service.suspended',
    'action:service.cancelled', 'action:service.terminated', 'action:service.cancellation.accepted',
] as $hook) {
    Hook::add($hook, 100, function (...$args) {
        firmvera_hook('service', $args);
        return null;
    });
}

// "FirmVera Sync" cron job (WISECP lists it under its cron jobs; it only sends while FirmVera is on)
Hook::add('register:cronjobs', 1, function () {
    require_once __DIR__ . DS . 'cronjobs' . DS . 'Sync.php';
    CronJobQueue::register(
        \WISECP\Modules\Addons\FirmVera\CronJobs\Sync::TYPE,
        \WISECP\Modules\Addons\FirmVera\CronJobs\Sync::class
    );
});
