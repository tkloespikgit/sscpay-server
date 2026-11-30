<?php

use PaymentGatewayAggregator\Core\LogManager;
use PaymentGatewayAggregator\Core\PaymentEvidenceLookup;
use PaymentGatewayAggregator\Core\QueueManager;
use PaymentGatewayAggregator\Core\UpdateChecker;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('ABSPATH', dirname(__DIR__) . '/');
define('WP_PLUGIN_DIR', dirname(__DIR__, 2));
define('WPMU_PLUGIN_DIR', WP_PLUGIN_DIR . '/mu-plugins');
define('WP_DEBUG', false);
define('MINUTE_IN_SECONDS', 60);
require dirname(__DIR__) . '/vendor/autoload.php';

$hooks = [];
$actions = [];
$translationDomains = [];
$scheduledEvents = [QueueManager::CRON_HOOK => QueueManager::CRON_INTERVAL, LogManager::CRON_HOOK => 'daily'];
$siteOptions = ['external_updates-sscpay-gateway-aggregator' => 'stale metadata'];
$clearedTransients = [];
$installedDbVersion = false;
$multisite = false;
$canUpdatePlugins = true;
$autoUpdatesAllowed = true;
function add_filter($name, $callback, $priority = 10, $accepted = 1) { $GLOBALS['hooks'][$name][$priority][] = [$callback, $accepted]; }
function add_action($name, $callback, $priority = 10, $accepted = 1) { add_filter($name, $callback, $priority, $accepted); }
function remove_filter($name, $callback, $priority = 10)
{
    $GLOBALS['hooks'][$name][$priority] = array_filter($GLOBALS['hooks'][$name][$priority] ?? [], static function ($entry) use ($callback) {
        return $entry[0] !== $callback;
    });
}
function apply_filters($name, $value, ...$args)
{
    $priorities = $GLOBALS['hooks'][$name] ?? [];
    ksort($priorities);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as [$callback, $accepted]) {
            $value = $callback(...array_slice([$value, ...$args], 0, $accepted));
        }
    }

    return $value;
}
function do_action($name)
{
    $GLOBALS['actions'][$name] = did_action($name) + 1;
    $priorities = $GLOBALS['hooks'][$name] ?? [];
    ksort($priorities);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as [$callback]) {
            $callback();
        }
    }
}
function did_action($name) { return $GLOBALS['actions'][$name] ?? 0; }
function is_admin() { return false; }
function is_multisite() { return $GLOBALS['multisite']; }
function get_option($name, $default = false) { return $name === 'pga_db_version' ? $GLOBALS['installedDbVersion'] : $default; }
function current_user_can($capability) { return $capability === 'update_plugins' && $GLOBALS['canUpdatePlugins']; }
function wp_is_auto_update_enabled_for_type($type) { return $type === 'plugin' && $GLOBALS['autoUpdatesAllowed']; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function plugin_basename($path) { return basename(dirname($path)) . '/' . basename($path); }
function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugin_dir_url($file) { return 'https://gateway.example.test/wp-content/plugins/' . basename(dirname($file)) . '/'; }
function add_rewrite_rule($regex, $query, $position) {}
function get_locale() { return 'en_US'; }
function load_textdomain($domain, $path) { return true; }
function register_activation_hook($plugin, $callback) {}
function __($text, $domain)
{
    $GLOBALS['translationDomains'][] = $domain;

    return 'translated: ' . $text;
}
function wp_get_schedules()
{
    return apply_filters('cron_schedules', []) + ['twicedaily' => ['interval' => 43200, 'display' => 'Twice Daily']];
}
function wp_next_scheduled($name) { return isset($GLOBALS['scheduledEvents'][$name]) ? 1 : false; }
function wp_schedule_event($timestamp, $recurrence, $name)
{
    if (!isset(wp_get_schedules()[$recurrence])) {
        return false;
    }
    $GLOBALS['scheduledEvents'][$name] = $recurrence;

    return true;
}
function register_deactivation_hook($plugin, $callback) { $GLOBALS['deactivateHooks'][$plugin][] = $callback; }
function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduledEvents'][$hook]); }
function wp_unschedule_event($time, $hook) { wp_clear_scheduled_hook($hook); }
function flush_rewrite_rules() {}
function get_site_option($name, $default = false) { return $GLOBALS['siteOptions'][$name] ?? $default; }
function update_site_option($name, $value) { $GLOBALS['siteOptions'][$name] = $value; }
function delete_site_option($name) { unset($GLOBALS['siteOptions'][$name]); }
function delete_site_transient($name) { $GLOBALS['clearedTransients'][] = $name; }

function expect(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

$pluginFile = ABSPATH . 'sscpay-gateway-aggregator.php';
$otherPlugins = ['woocommerce/woocommerce.php'];
update_site_option('auto_update_plugins', $otherPlugins);
foreach (['multisite' => true, 'canUpdatePlugins' => false, 'autoUpdatesAllowed' => false] as $setting => $value) {
    $GLOBALS[$setting] = $value;
    UpdateChecker::enableAutoUpdatesOnFirstInstall($pluginFile);
    expect(get_site_option('auto_update_plugins') === $otherPlugins, 'Honor the site update policy: ' . $setting);
    $GLOBALS[$setting] = !$value;
}
UpdateChecker::enableAutoUpdatesOnFirstInstall($pluginFile);
UpdateChecker::enableAutoUpdatesOnFirstInstall($pluginFile);
expect(get_site_option('auto_update_plugins') === array_merge($otherPlugins, [plugin_basename($pluginFile)]), 'Enable background installation for only this plugin.');
$installedDbVersion = '1.7.0';
update_site_option('auto_update_plugins', $otherPlugins);
UpdateChecker::enableAutoUpdatesOnFirstInstall($pluginFile);
expect(get_site_option('auto_update_plugins') === $otherPlugins, 'Respect an existing site that disabled automatic installation.');

expect(UpdateChecker::sourceUrl() === 'https://www.ssecurepay.com/plugins/gateway/updates/v1', 'Default update server.');
// WooCommerce translates its own schedule names whenever any plugin requests the schedule list.
add_filter('cron_schedules', static function (array $schedules): array {
    $schedules['monthly'] = ['interval' => 30 * 86400, 'display' => __('Monthly', 'woocommerce')];

    return $schedules;
});
require $pluginFile;
$installedDbVersion = PGA_DB_VERSION;
do_action('plugins_loaded');
expect($translationDomains === [], 'Gateway bootstrap must not trigger either translation domain before init.');

$earlySchedules = wp_get_schedules();
expect($earlySchedules[QueueManager::CRON_INTERVAL]['interval'] === 300, 'The gateway interval remains available before init.');
expect($translationDomains === ['woocommerce'], 'A third-party schedule lookup may translate WooCommerce, but must not translate the gateway before init.');

$translationDomains = [];
do_action('init');
expect(UpdateChecker::instance() !== null, 'The default feed starts without credentials.');
$updateHook = UpdateChecker::instance()->getUniqueName('cron_check_updates');
expect(($scheduledEvents[$updateHook] ?? null) === 'twicedaily', 'The installed update checker schedules its missing task.');
expect(in_array('woocommerce', $translationDomains, true) && in_array('sscpay-gateway-aggregator', $translationDomains, true), 'First-time update scheduling translates both schedule labels during init.');
expect(!get_site_option('external_updates-sscpay-gateway-aggregator'), 'Old updater cache is cleared.');
expect($clearedTransients === ['update_plugins'], 'WordPress clears the old update offer.');

define('PGA_UPDATE_REPO_URL', 'https://GitHub.com/example-org/gateway-releases/');
expect(UpdateChecker::sourceUrl() === 'https://github.com/example-org/gateway-releases', 'Explicit legacy GitHub override.');

update_site_option(UpdateChecker::BASE_OPTION, 'https://Updates.Example.test:443/');
expect(UpdateChecker::sourceUrl() === 'https://updates.example.test/plugins/gateway/updates/v1', 'Dashboard override precedes the legacy repository.');
define('PGA_UPDATE_BASE_URL', 'https://override.example.test');
expect(UpdateChecker::sourceUrl() === 'https://override.example.test/plugins/gateway/updates/v1', 'Explicit server override takes precedence.');
$source = 'https://www.ssecurepay.com/plugins/gateway/updates/v1';
$package = $source . '/1.16.0/download';
$checker = UpdateChecker::instance();
expect(!apply_filters('http_request_host_is_external', false, 'www.ssecurepay.com'), 'The update host does not bypass WordPress safe URL validation.');

$headers = ['headers' => ['Accept' => 'application/json'], 'method' => 'GET'];
foreach ([$source . '?installed_version=1.15.1', $package] as $url) {
    $request = apply_filters('http_request_args', $headers, $url);
    expect($request['headers'] === $headers['headers'], 'No credentials are added to the public update requests.');
    expect($request['sslverify'] === true && $request['redirection'] === 0 && $request['reject_unsafe_urls'] === true, 'Requests require TLS without redirects.');
}

foreach (['http://updates.example.test/plugins/gateway/updates/v1', 'https://other.example.test/plugins/gateway/updates/v1', $source . '/unrelated', $package . '?extra=1'] as $url) {
    expect(apply_filters('http_request_args', $headers, $url) === $headers, 'Unrelated requests are unchanged.');
}

$releaseFilter = $checker->getUniqueName('request_info_result');
$release = (object) ['version' => '1.16.0', 'download_url' => $package];
expect(apply_filters($releaseFilter, $release, []) === $release, 'Accept a version-specific package on the update host.');
$release->download_url = 'https://other.example.test/gateway.zip';
expect(apply_filters($releaseFilter, $release, []) === null, 'Reject a package on a different host.');
$scheduledEvents[PaymentEvidenceLookup::CONTINUATION_HOOK] = 'single';
foreach ($deactivateHooks[$pluginFile] as $deactivate) { $deactivate(); }
expect(!isset($scheduledEvents[PaymentEvidenceLookup::CONTINUATION_HOOK]), 'Deactivate removes pending evidence continuations.');
echo "PASS configurable public gateway updates without credentials\n";
