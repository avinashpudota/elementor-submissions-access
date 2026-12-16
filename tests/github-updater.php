<?php
// Isolated regression checks for Elementor_Role_Access_GitHub_Updater.
define('ABSPATH', __DIR__ . '/');

$filters = array();
$actions = array();
$transients = array();
$remote_response = array();
$remote_urls = array();
$is_admin_flag = false;

function add_action($hook, $cb, $priority = 10, $args = 1) {
    $GLOBALS['actions'][$hook][] = $cb;
}
function add_filter($hook, $cb, $priority = 10, $args = 1) {
    $GLOBALS['filters'][$hook][] = $cb;
}
function plugin_basename($file) {
    return basename(dirname($file)) . '/' . basename($file);
}
function is_admin() { return $GLOBALS['is_admin_flag']; }
function home_url($path = '') { return 'https://example.com' . $path; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return (string) $url; }
function add_query_arg($key, $value, $url) {
    $sep = strpos($url, '?') === false ? '?' : '&';
    return $url . $sep . rawurlencode($key) . '=' . rawurlencode($value);
}
function untrailingslashit($value) { return rtrim((string) $value, "/\\"); }
function trailingslashit($value) { return untrailingslashit($value) . '/'; }

class WP_Error {
    private $message;
    function __construct($code = '', $message = '') { $this->message = $message ?: $code; }
    function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }

function get_site_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_site_transient($key, $value, $ttl = 0) {
    $GLOBALS['transients'][$key] = $value;
    return true;
}
function delete_site_transient($key) {
    unset($GLOBALS['transients'][$key]);
    return true;
}
function wp_remote_get($url, $args = array()) {
    $GLOBALS['remote_urls'][] = $url;
    return $GLOBALS['remote_response'];
}
function wp_remote_retrieve_response_code($response) {
    return $response['response']['code'] ?? 0;
}
function wp_remote_retrieve_body($response) {
    return $response['body'] ?? '';
}

class Plugin_Upgrader {}

$wp_filesystem = new class {
    public function move($from, $to, $overwrite = false) {
        return rename($from, $to);
    }
};

require dirname(__DIR__) . '/elementor-submissions-access.php';

$updater = new Elementor_Role_Access_GitHub_Updater(
    dirname(__DIR__) . '/elementor-submissions-access.php',
    'avinashpudota/elementor-submissions-access',
    'main'
);

$count = 0;
function check($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
    ++$GLOBALS['count'];
}

$plugin_basename = 'elementor-submissions-access/elementor-submissions-access.php';
$cache_key = 'esa_gh_update_' . md5($plugin_basename);

// 1. Remote version newer than local (1.3.0 > 1.2.0)
$remote_response = array(
    'response' => array('code' => 200),
    'body' => "<?php\n/**\n * Plugin Name: Elementor Role-Based Access (Editors & Authors)\n * Description: Updated description.\n * Version: 1.3.0\n * Author: Avinash P\n */\n",
);

$transient = (object) array(
    'checked' => array($plugin_basename => '1.2.0'),
    'response' => array(),
    'no_update' => array($plugin_basename => (object) array()),
);
$result = $updater->check_for_update($transient);
check(isset($result->response[$plugin_basename]), 'Expected update entry in transient->response');
check(!isset($result->no_update[$plugin_basename]), 'Expected no_update entry to be cleared');
check($result->response[$plugin_basename]->new_version === '1.3.0', 'Expected new_version 1.3.0');
check(
    $result->response[$plugin_basename]->package === 'https://github.com/avinashpudota/elementor-submissions-access/archive/refs/heads/main.zip',
    'Expected GitHub main zip URL'
);
check(count($remote_urls) === 1, 'Expected 1 remote fetch');

// 2. Cached result avoids extra HTTP call when force-check is not set
$result_cached = $updater->check_for_update($transient);
check(count($remote_urls) === 1, 'Expected cached metadata to be reused');
check(isset($result_cached->response[$plugin_basename]), 'Cached update missing');

// 3. Force-check bypasses cache and handles up-to-date version (1.2.0 == 1.2.0)
$is_admin_flag = true;
$_GET['force-check'] = '1';
$remote_response = array(
    'response' => array('code' => 200),
    'body' => "<?php\n/**\n * Version: 1.2.0\n */\n",
);
$result_same = $updater->check_for_update($transient);
check(count($remote_urls) === 2, 'Expected force-check to trigger HTTP fetch');
check(strpos(end($remote_urls), 'cb=') !== false, 'Expected cache-buster query param on force-check');
check(!isset($result_same->response[$plugin_basename]), 'Up-to-date plugin should not be in response');
check(isset($result_same->no_update[$plugin_basename]), 'Up-to-date plugin should be in no_update');
unset($_GET['force-check']);
$is_admin_flag = false;

// 4. plugins_api info modal
$info = $updater->plugin_info(false, 'plugin_information', (object) array('slug' => 'elementor-submissions-access'));
check(is_object($info) && $info->version === '1.2.0', 'Expected plugin_info version 1.2.0');
check($info->download_link === 'https://github.com/avinashpudota/elementor-submissions-access/archive/refs/heads/main.zip', 'Unexpected download_link');
check($updater->plugin_info('untouched', 'plugin_information', (object) array('slug' => 'other-plugin')) === 'untouched', 'Other slugs should be untouched');

// 5. fix_source_directory renames "<slug>-main" -> "<slug>"
$tmp_root = sys_get_temp_dir() . '/esa_test_' . uniqid();
$extracted = $tmp_root . '/elementor-submissions-access-main';
mkdir($extracted, 0777, true);
file_put_contents($extracted . '/elementor-submissions-access.php', '<?php');
try {
    $upgrader = new Plugin_Upgrader();
    $fixed = $updater->fix_source_directory(
        $extracted . '/',
        $tmp_root . '/',
        $upgrader,
        array('plugin' => $plugin_basename)
    );
    check(rtrim($fixed, '/\\') === $tmp_root . '/elementor-submissions-access', 'Expected renamed directory');
    check(file_exists($tmp_root . '/elementor-submissions-access/elementor-submissions-access.php'), 'Expected plugin file inside renamed directory');

    // Unrelated plugin must not be touched
    $other = $updater->fix_source_directory('/tmp/other-main/', '/tmp/', $upgrader, array('plugin' => 'other/other.php'));
    check($other === '/tmp/other-main/', 'Other plugin source directory should not be altered');
} finally {
    @unlink($tmp_root . '/elementor-submissions-access/elementor-submissions-access.php');
    @rmdir($tmp_root . '/elementor-submissions-access');
    @rmdir($extracted);
    @rmdir($tmp_root);
}

// 6. clear_cache_after_update clears transient
check(isset($transients[$cache_key]), 'Expected cache transient to exist before clear');
$updater->clear_cache_after_update($upgrader, array(
    'action' => 'update',
    'type' => 'plugin',
    'plugins' => array($plugin_basename),
));
check(!isset($transients[$cache_key]), 'Expected cache transient to be deleted after update');

// 7. HTTP error caches error sentinel and leaves transient intact
$remote_response = new WP_Error('http_request_failed', 'Timeout');
$fresh_transient = (object) array('checked' => array($plugin_basename => '1.2.0'), 'response' => array());
$res_err = $updater->check_for_update($fresh_transient);
check(empty($res_err->response), 'HTTP error should not fabricate an update');
check(($transients[$cache_key] ?? null) === 'error', 'Expected error sentinel transient');

echo "PASS: $count GitHub Updater checks\n";
