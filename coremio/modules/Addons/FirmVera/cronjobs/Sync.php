<?php
/**
 * FirmVera for WISECP: the "FirmVera Sync" cron job.
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 * @link https://knkws.com
 */

namespace WISECP\Modules\Addons\FirmVera\CronJobs;

use WISECP\CronJobs\CronJobHandler;

defined('CORE_FOLDER') or exit('You can not get in here!');

class Sync implements CronJobHandler
{
    public const TYPE = 'firmvera.sync.execute';
    public const FREQUENCY = 'minute';

    public function handle(array $payload, array $job): bool|array
    {
        $config = \Modules::Config('Addons', 'FirmVera');
        if (!is_array($config) || empty($config['status'])) {
            return ['success' => true, 'status' => 'cancelled', 'result' => ['reason' => 'off']];
        }
        require_once dirname(__DIR__) . DS . 'lib' . DS . 'Sync.php';
        try {
            $result = (new \FirmveraWisecpSync())->cronRun();
        } catch (\Throwable $e) {
            error_log('FirmVera cron: ' . $e->getMessage());
            return ['success' => false, 'result' => ['error' => $e->getMessage()]];
        }
        if (!empty($result['skipped'])) {
            return ['success' => true, 'status' => 'cancelled', 'result' => ['reason' => $result['skipped']]];
        }
        return ['success' => true, 'result' => $result];
    }

    public static function describe(): array
    {
        return [
            'name' => 'FirmVera Sync',
            'description' => 'Sends new and changed clients, invoices, payments, refunds and services to FirmVera.',
        ];
    }

    public static function renderSummary(array $resultPayload): string
    {
        $esc = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        if (!empty($resultPayload['reason'])) {
            $reasons = [
                'not-configured' => 'Skipped: FirmVera is not set up yet.',
                'too-soon' => 'Skipped: the last run was less than 2 minutes ago.',
                'off' => 'Skipped: the FirmVera addon is turned off.',
            ];
            return '<div class="alert alert-info small mb-0">' . $esc($reasons[$resultPayload['reason']] ?? $resultPayload['reason']) . '</div>';
        }
        if (!empty($resultPayload['error'])) {
            return '<div class="alert alert-danger small mb-0">' . $esc($resultPayload['error']) . '</div>';
        }
        $rows = ['done' => 'Records sent or checked', 'writes' => 'API writes', 'failed' => 'Need attention'];
        $out = '<dl class="row small mb-0">';
        foreach ($rows as $key => $label) {
            $out .= '<dt class="col-sm-6 text-muted fw-normal">' . $esc($label) . '</dt><dd class="col-sm-6 mb-1">'
                . (int) ($resultPayload[$key] ?? 0) . '</dd>';
        }
        return $out . '</dl>';
    }
}
