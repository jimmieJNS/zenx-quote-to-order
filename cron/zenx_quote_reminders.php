<?php
/**
 * zenX Quote-to-Order — daily expiry-reminder check (cron).
 *
 * Optional: without cron, the check runs by itself once a day the
 * first time the admin quotes page is opened. Use cron when you
 * want reminders + the follow-up digest at a set time (e.g. 8am)
 * whether or not anyone opens admin that day.
 *
 * Setup:
 *   1. Copy this file into your store root (next to index.php),
 *      or keep it in the plugin folder and pass the store root
 *      path as the first argument.
 *   2. Add a daily cron job, for example 8:00am:
 *        0 8 * * * /usr/bin/php /path/to/store/zenx_quote_reminders.php
 *      (Use your host's PHP CLI path; `which php` shows it.)
 *   3. Test first with --preview (sends and writes nothing):
 *        /usr/bin/php /path/to/store/zenx_quote_reminders.php --preview
 *
 * Options:
 *   --preview   Show what would send; send/write nothing.
 *   --force     Run even if today's check already ran (the digest
 *               still only sends once per day).
 *   <path>      Store root path (folder containing index.php).
 *
 * In Manual or Off reminder mode this only marks past-expiry
 * quotes Expired; nothing emails itself. CLI only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$args = array_slice($argv, 1);
$preview = in_array('--preview', $args, true);
$force = in_array('--force', $args, true);
$storeRoot = '';
foreach ($args as $arg) {
    if ($arg !== '' && $arg[0] !== '-') $storeRoot = $arg;
}
if ($storeRoot === '') {
    // Copied to the store root: index.php sits beside this file.
    // Left in zc_plugins/ZenxQuote/<version>/cron/: walk up.
    $candidates = [__DIR__, dirname(__DIR__, 4), dirname(__DIR__, 3)];
    foreach ($candidates as $candidate) {
        if (file_exists($candidate . '/includes/application_top.php')) {
            $storeRoot = $candidate;
            break;
        }
    }
}
if ($storeRoot === '' || !file_exists($storeRoot . '/includes/application_top.php')) {
    fwrite(STDERR, "Store root not found. Pass it as an argument:\n"
        . "  php zenx_quote_reminders.php /path/to/store [--preview] [--force]\n");
    exit(1);
}
chdir($storeRoot);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/zenx_quote_reminders.php';
require $storeRoot . '/includes/application_top.php';

if (!class_exists('ZenxQuoteManager')) {
    $managers = glob($storeRoot . '/zc_plugins/ZenxQuote/v*/catalog/includes/classes/ZenxQuoteManager.php') ?: [];
    usort($managers, static function ($a, $b) {
        // v1.2.30 is newer than v1.2.9: compare as versions, not text.
        preg_match('~/ZenxQuote/v([0-9.]+)/~', $a, $x);
        preg_match('~/ZenxQuote/v([0-9.]+)/~', $b, $y);
        return version_compare($x[1] ?? '0', $y[1] ?? '0');
    });
    $manager = end($managers);
    if ($manager) require_once $manager;
}
if (!class_exists('ZenxQuoteManager')) {
    fwrite(STDERR, "ZenxQuoteManager not found under zc_plugins/ZenxQuote/.\n");
    exit(1);
}

if ($preview) {
    $p = ZenxQuoteManager::previewReminders();
    echo 'Mode: ' . $p['mode'] . "\n";
    echo 'Schedule: ' . ($p['thresholds'] !== [] ? implode(',', $p['thresholds']) . ' day(s) before expiry' : 'none') . "\n";
    echo 'Reminders due now: ' . count($p['due']) . "\n";
    foreach ($p['due'] as $entry) {
        echo '  - ' . $entry['quote']['quote_number'] . ' ' . $entry['quote']['customer_email']
            . ' (' . $entry['threshold_days'] . '-day, valid until '
            . $entry['quote']['expiry_date'] . ")\n";
    }
    echo 'Expired notices due: ' . count($p['expired_notices']) . "\n";
    echo 'Past expiry to mark Expired: ' . count($p['past_expiry']) . "\n";
    echo 'Needs follow-up: ' . count($p['follow_up'])
        . ' (digest ' . ($p['digest_enabled'] ? 'to ' . $p['digest_email'] : 'off') . ")\n";
    echo "Preview only — nothing sent.\n";
    exit(0);
}

$result = ZenxQuoteManager::runReminders($force);
if (!$result['ran']) {
    echo 'Skipped: ' . $result['skipped'] . " (mode: " . $result['mode'] . ")\n";
    exit(0);
}
echo 'Reminder check ran (mode: ' . $result['mode'] . '): '
    . $result['reminders_sent'] . ' reminder(s), '
    . $result['expired_notices_sent'] . ' expired notice(s), '
    . $result['expired_marked'] . ' marked expired, digest '
    . ($result['digest_sent'] ? 'sent' : 'not sent') . ', '
    . $result['follow_up_count'] . " quote(s) need follow-up.\n";
exit(0);
