<?php
/**
 * FirmVera for WISECP: the admin page
 *
 * @var array $vars
 */
defined('CORE_FOLDER') or exit('You can not get in here!');

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$s = $vars['settings'];
$c = $vars['counts'];
$names = [
    'company' => 'Client', 'contact' => 'Contact', 'invoice' => 'Invoice', 'payment' => 'Payment', 'refund' => 'Refund',
    'service' => 'Service', 'renewal' => 'Service renewal', 'event_ticket' => 'Ticket', 'event_order' => 'Order',
];
$hidden = function ($do) use ($vars, $e) {
    return '<input type="hidden" name="_fv_token" value="' . $e($vars['token']) . '"><input type="hidden" name="do" value="' . $e($do) . '">';
};
$checked = fn($k) => ($s[$k] ?? '0') === '1' ? ' checked' : '';
$configured = $s['workspace_host'] !== '' && $vars['has_key'];
?>
<style>
.fv-wrap{max-width:1200px}
.fv-card{border:1px solid rgba(127,127,127,.25);border-radius:8px;padding:16px 18px;margin-bottom:18px}
.fv-card h3{font-size:17px;margin:0 0 12px;font-weight:600}
.fv-stats{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:12px}
.fv-stat{flex:1 1 180px;border:1px solid rgba(127,127,127,.25);border-radius:8px;padding:10px 14px}
.fv-stat small{display:block;opacity:.7}
.fv-stat b{font-size:22px}
.fv-row{display:flex;gap:18px;flex-wrap:wrap}
.fv-col{flex:1 1 380px}
.fv-hint{font-size:12px;opacity:.75;margin:3px 0 10px}
.fv-card label{font-weight:600;display:block;margin-top:8px}
.fv-card input[type=text],.fv-card input[type=password],.fv-card input[type=date]{width:100%;max-width:520px;padding:6px 9px;border:1px solid rgba(127,127,127,.4);border-radius:5px;background:transparent;color:inherit}
.fv-check{font-weight:400!important;display:flex!important;gap:8px;align-items:center;margin-top:5px!important}
.fv-btn{display:inline-block;padding:6px 14px;border-radius:5px;border:1px solid #1C6FB0;background:transparent;color:inherit;cursor:pointer;margin:3px 4px 3px 0}
.fv-btn.primary{background:#1C6FB0;color:#fff}
.fv-btn.small{padding:3px 9px;font-size:12px}
.fv-table{width:100%;border-collapse:collapse;font-size:13px}
.fv-table th,.fv-table td{border-bottom:1px solid rgba(127,127,127,.2);padding:6px 8px;text-align:left;vertical-align:top}
.fv-msg{padding:10px 14px;border-radius:6px;margin-bottom:14px}
.fv-msg.success{background:rgba(11,122,62,.12);border:1px solid rgba(11,122,62,.4)}
.fv-msg.error{background:rgba(214,36,110,.10);border:1px solid rgba(214,36,110,.45)}
.fv-pill{display:inline-block;font-size:11px;padding:1px 8px;border-radius:9px;background:#0B7A3E;color:#fff;margin-left:6px}
.fv-inline{display:inline}
</style>
<div class="fv-wrap">

<?php if ($vars['message']): ?>
    <div class="fv-msg <?php echo $e($vars['message'][0]); ?>"><?php echo $e($vars['message'][1]); ?></div>
<?php endif; ?>

<div class="fv-card">
    <h3>FirmVera</h3>
    <?php if (!$configured): ?>
        <div class="fv-msg error">Enter your workspace address and API key under Settings to start sending.</div>
    <?php endif; ?>
    <?php if ($vars['paused_until'] > time()): ?>
        <div class="fv-msg error">FirmVera asked us to slow down. Sending resumes at <?php echo $e(date('H:i', $vars['paused_until'])); ?>.
            <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('resume'); ?>
                <button class="fv-btn small" type="submit">Resume now</button></form>
        </div>
    <?php endif; ?>
    <div class="fv-stats">
        <div class="fv-stat"><small>Waiting to send</small><b><?php echo (int)$c['pending']; ?></b></div>
        <div class="fv-stat"><small>Need your attention</small><b><?php echo (int)$c['failed'] + (int)$c['needs_link']; ?></b></div>
        <div class="fv-stat"><small>Records in sync</small><b><?php echo (int)$vars['synced']; ?></b></div>
        <div class="fv-stat"><small>Last run</small><b><?php echo $vars['last_run'] ? $e(date('M j, H:i', $vars['last_run'])) : 'Never'; ?></b></div>
    </div>
    <p class="fv-hint">The WISECP cron sends up to 25 records every 2 minutes. Use Send now to send the next batch straight away.</p>
    <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('test'); ?>
        <button class="fv-btn" type="submit">Test connection</button></form>
    <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('run'); ?>
        <button class="fv-btn primary" type="submit"<?php echo $configured ? '' : ' disabled'; ?>>Send now</button></form>
</div>

<div class="fv-card">
    <h3>Send existing data</h3>
    <p class="fv-hint">New changes are sent automatically. Use these once to send what is already in WISECP. Records already in FirmVera with no changes are skipped without using the API.</p>
    <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('backfill'); ?>
        <input type="hidden" name="type" value="clients"><button class="fv-btn" type="submit">Queue all clients</button></form>
    <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('backfill'); ?>
        <input type="hidden" name="type" value="services"><button class="fv-btn" type="submit">Queue all active services and renewals</button></form>
    <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('backfill'); ?>
        <input type="hidden" name="type" value="invoices">
        <label class="fv-inline" style="display:inline;font-weight:400">Invoices dated from
            <input type="date" name="since" value="<?php echo $e($vars['since']); ?>" style="width:auto"></label>
        <button class="fv-btn" type="submit">Queue invoices and their payments</button></form>
    <p class="fv-hint">FirmVera accepts 30 writes a minute, so a large first sync takes a while. It keeps going on every cron run.</p>
</div>

<div class="fv-card">
    <h3>Needs your attention</h3>
    <?php if (!$vars['attention']): ?>
        <p class="fv-hint">Nothing needs attention.</p>
    <?php else: ?>
        <form method="post" action="<?php echo $e($vars['action']); ?>"><?php echo $hidden('retry_all'); ?>
            <button class="fv-btn small" type="submit">Retry all failed</button></form>
        <table class="fv-table">
            <tr><th>Record</th><th>Problem</th><th style="width:330px">Actions</th></tr>
            <?php foreach ($vars['attention'] as $row): ?>
                <tr>
                    <td><?php echo $e(($names[$row->entity] ?? $row->entity) . ' #' . $row->local_key); ?></td>
                    <td><?php echo $e($row->last_error); ?></td>
                    <td>
                        <?php if ($row->status === 'needs_link'): ?>
                            <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('link'); ?>
                                <input type="hidden" name="id" value="<?php echo (int)$row->id; ?>">
                                <input type="text" name="link_id" placeholder="FirmVera ID" style="width:160px">
                                <button class="fv-btn small" type="submit">Link</button></form>
                        <?php else: ?>
                            <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('retry'); ?>
                                <input type="hidden" name="id" value="<?php echo (int)$row->id; ?>">
                                <button class="fv-btn small" type="submit">Retry</button></form>
                        <?php endif; ?>
                        <form method="post" action="<?php echo $e($vars['action']); ?>" class="fv-inline"><?php echo $hidden('remove'); ?>
                            <input type="hidden" name="id" value="<?php echo (int)$row->id; ?>">
                            <button class="fv-btn small" type="submit">Remove</button></form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>

<div class="fv-card">
    <h3>Settings</h3>
    <form method="post" action="<?php echo $e($vars['action']); ?>" autocomplete="off"><?php echo $hidden('save'); ?>
        <div class="fv-row">
            <div class="fv-col">
                <label for="fv_host">Workspace address</label>
                <input type="text" id="fv_host" name="workspace_host" value="<?php echo $e($s['workspace_host']); ?>" placeholder="yourcompany.firmvera.com">
                <div class="fv-hint">The address you use to open FirmVera, for example yourcompany.firmvera.com</div>

                <label for="fv_key">API key<?php if ($vars['has_key']): ?><span class="fv-pill">A key is saved</span><?php endif; ?></label>
                <input type="password" id="fv_key" name="api_key" value="" autocomplete="new-password">
                <div class="fv-hint">From FirmVera: Billing, Workspace billing API, Create API key. Leave blank to keep the saved key. Use a separate key for each install.</div>

                <label for="fv_prefix">External ID prefix</label>
                <input type="text" id="fv_prefix" name="id_prefix" value="<?php echo $e($s['id_prefix']); ?>">
                <div class="fv-hint">Starts every ID sent to FirmVera. Change it only before the first sync.</div>

                <label for="fv_inv">Invoice number prefix</label>
                <input type="text" id="fv_inv" name="invoice_prefix" value="<?php echo $e($s['invoice_prefix']); ?>" placeholder="WC-">
                <div class="fv-hint">Optional. Added in front of invoice numbers in FirmVera. Use it when another billing system also sends invoices to the same workspace, so numbers don't clash.</div>
            </div>
            <div class="fv-col">
                <label>What to send</label>
                <label class="fv-check"><input type="checkbox" name="sync_clients" value="1"<?php echo $checked('sync_clients'); ?>> Clients</label>
                <label class="fv-check"><input type="checkbox" name="sync_invoices" value="1"<?php echo $checked('sync_invoices'); ?>> Invoices (sent once they are unpaid, paid or refunded)</label>
                <label class="fv-check"><input type="checkbox" name="sync_payments" value="1"<?php echo $checked('sync_payments'); ?>> Payments, applied credit and refunds</label>
                <label class="fv-check"><input type="checkbox" name="sync_services" value="1"<?php echo $checked('sync_services'); ?>> Active services and domains (monthly price)</label>
                <label class="fv-check"><input type="checkbox" name="sync_renewals" value="1"<?php echo $checked('sync_renewals'); ?>> Service and domain renewal dates</label>
                <label class="fv-check"><input type="checkbox" name="sync_timeline" value="1"<?php echo $checked('sync_timeline'); ?>> Timeline events for new tickets and orders</label>
                <label class="fv-check"><input type="checkbox" name="debug_log" value="1"<?php echo $checked('debug_log'); ?>> Detailed log (every record sent, not just errors)</label>
            </div>
        </div>
        <button class="fv-btn primary" type="submit" style="margin-top:12px">Save</button>
    </form>
</div>

<div class="fv-card">
    <h3>Recent activity</h3>
    <?php if (!$vars['logs']): ?>
        <p class="fv-hint">Nothing yet.</p>
    <?php else: ?>
        <table class="fv-table">
            <tr><th style="width:150px">When</th><th style="width:60px">Level</th><th style="width:160px">Record</th><th>Message</th></tr>
            <?php foreach ($vars['logs'] as $log): ?>
                <tr>
                    <td><?php echo $e(date('M j, H:i:s', (int)$log->created_at)); ?></td>
                    <td><?php echo $e($log->level); ?></td>
                    <td><?php echo $log->entity ? $e(($names[$log->entity] ?? $log->entity) . ' #' . $log->local_key) : ''; ?></td>
                    <td><?php echo $e($log->message); ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>

<p class="fv-hint">FirmVera for WISECP 1.0.0 · Built by <a href="https://knkws.com" target="_blank" rel="noopener">K &amp; K Web Services</a></p>
</div>
