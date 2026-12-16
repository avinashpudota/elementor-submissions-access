<?php
// Isolated regression checks for Elementor_Role_Access_MU (v2.0.0).
define('ABSPATH', __DIR__ . '/');

$filters = array();
$actions = array();
$is_admin_flag = false;
$doing_ajax_flag = false;
$current_user = null;
$menu = array();
$submenu = array();
$_registered_pages = array();
$_parent_pages = array();
$pagenow = '';
$removed_menus = array();
$removed_submenus = array();
$added_menus = array();
$added_submenus = array();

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
function wp_doing_ajax() { return $GLOBALS['doing_ajax_flag']; }
function wp_get_current_user() { return $GLOBALS['current_user']; }
function wp_unslash($value) { return $value; }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function sanitize_text_field($str) { return trim((string) $str); }
function esc_html__($text, $domain = 'default') { return $text; }
function remove_menu_page($slug) { $GLOBALS['removed_menus'][] = $slug; }
function remove_submenu_page($menu_slug, $submenu_slug) { $GLOBALS['removed_submenus'][] = array($menu_slug, $submenu_slug); }
function add_submenu_page($parent, $page_title, $menu_title, $cap, $menu_slug, $cb) {
    $GLOBALS['added_submenus'][] = compact('parent', 'menu_slug', 'cap');
}
function add_menu_page($page_title, $menu_title, $cap, $menu_slug, $cb, $icon = '', $pos = null) {
    $GLOBALS['added_menus'][] = compact('menu_slug', 'cap');
}
class DeniedAccessException extends RuntimeException {}
function wp_die($message = '', $title = '', $args = array()) {
    throw new DeniedAccessException((string) $message);
}

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code = '', $message = '', $data = array()) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
}
class WP_REST_Server {}
class WP_REST_Request {
    private $route;
    private $method;
    public function __construct(string $route, string $method = 'GET') {
        $this->route = $route;
        $this->method = $method;
    }
    public function get_route(): string { return $this->route; }
    public function get_method(): string { return $this->method; }
}
class WP_User {
    public $roles = array();
    private $exists;
    public function __construct(array $roles, bool $exists = true) {
        $this->roles = $roles;
        $this->exists = $exists;
    }
    public function exists(): bool { return $this->exists; }
}

require dirname(__DIR__) . '/elementor-submissions-access.php';

$plugin = new Elementor_Role_Access_MU();
$count = 0;
function check($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
    ++$GLOBALS['count'];
}

// 1. HTML widget option hook for Editors
check($plugin->enable_editor_html_widget(false) === array('editor'), 'False option should return editor');
check($plugin->enable_editor_html_widget(array('author')) === array('author', 'editor'), 'Should append editor');
check($plugin->enable_editor_html_widget(array('editor', 'author')) === array('editor', 'author'), 'Should not duplicate editor');

$editor = new WP_User(array('editor'));
$author = new WP_User(array('author'));
$admin  = new WP_User(array('administrator'));

// 2. Editor gets manage_options, edit_theme_options, unfiltered_html natively
$editor_caps = $plugin->filter_capabilities(array(), array('edit_posts'), array(), $editor);
check(
    !empty($editor_caps['manage_options']) && !empty($editor_caps['edit_theme_options']) && !empty($editor_caps['unfiltered_html']),
    'Editor should receive Elementor-required capabilities'
);

// Administrator caps are untouched
$admin_caps = $plugin->filter_capabilities(array('manage_options' => true), array('manage_options'), array(), $admin);
check(!isset($admin_caps['edit_theme_options']), 'Administrator capabilities should remain untouched');

// Author gets manage_options ONLY on e-form-submissions admin page
$is_admin_flag = true;
$_GET['page'] = 'e-form-submissions';
$author_sub = $plugin->filter_capabilities(array(), array('manage_options'), array(), $author);
check(!empty($author_sub['manage_options']), 'Author should get manage_options on e-form-submissions');

$_GET['page'] = 'elementor';
$author_settings = $plugin->filter_capabilities(array(), array('manage_options'), array(), $author);
check(empty($author_settings['manage_options']), 'Author must not get manage_options on Elementor settings');
unset($_GET['page']);

// 3. Menu adjustments for Editor: WP 7.2 fallback, core menu removals, WSAL removal, keep nav-menus
$current_user = $editor;
$menu = array(
    array('WSAL', 'manage_options', 'wsal-auditlog'),
    array('Elementor', 'manage_options', 'elementor'),
);
$submenu = array(
    'themes.php' => array(
        array('Themes', 'edit_theme_options', 'themes.php'),
        array('Menus', 'edit_theme_options', 'nav-menus.php'),
        array('Widgets', 'edit_theme_options', 'widgets.php'),
    ),
);
$plugin->adjust_admin_menus();
check(!empty($added_submenus) && $added_submenus[0]['menu_slug'] === 'elementor-app', 'Expected elementor-app fallback registration');
check(in_array('options-general.php', $removed_menus, true) && in_array('plugins.php', $removed_menus, true), 'Core menus should be removed for Editor');
check(in_array('wsal-auditlog', $removed_menus, true), 'WSAL menu should be hidden from Editor');
check(count($submenu['themes.php']) === 1 && $submenu['themes.php'][1][2] === 'nav-menus.php', 'Only nav-menus.php should remain under Appearance');

// 4. Author gets Submissions menu entry when not already on e-form-submissions
$current_user = $author;
$plugin->adjust_admin_menus();
check(!empty($added_menus) && $added_menus[0]['menu_slug'] === 'e-form-submissions', 'Author should get Submissions menu');

// 5. Blocked Editor screens & allowed Elementor options.php save
$current_user = $editor;
$pagenow = 'options-general.php';
$denied = false;
try {
    $plugin->block_restricted_editor_screens();
} catch (DeniedAccessException $e) {
    $denied = true;
}
check($denied, 'options-general.php must be blocked for Editor');

$pagenow = 'options.php';
$_POST['option_page'] = 'elementor';
$plugin->block_restricted_editor_screens(); // Should not throw
$_POST['option_page'] = 'general';
$denied_opt = false;
try {
    $plugin->block_restricted_editor_screens();
} catch (DeniedAccessException $e) {
    $denied_opt = true;
}
check($denied_opt, 'Non-Elementor options.php save must be blocked for Editor');
unset($_POST['option_page']);

$pagenow = 'admin.php';
$_GET['page'] = 'wsal-auditlog';
$denied_wsal = false;
try {
    $plugin->block_restricted_editor_screens();
} catch (DeniedAccessException $e) {
    $denied_wsal = true;
}
check($denied_wsal, 'wsal-auditlog page must be blocked for Editor');
unset($_GET['page']);

// 6. REST restrictions for Editors
$server = new WP_REST_Server();
$res_settings = $plugin->block_restricted_editor_rest(null, $server, new WP_REST_Request('/wp/v2/settings', 'POST'));
check($res_settings instanceof WP_Error, 'Editor must be blocked from /wp/v2/settings');

$res_users_post = $plugin->block_restricted_editor_rest(null, $server, new WP_REST_Request('/wp/v2/users', 'POST'));
check($res_users_post instanceof WP_Error, 'Editor must be blocked from modifying /wp/v2/users');

$res_users_get = $plugin->block_restricted_editor_rest('ok', $server, new WP_REST_Request('/wp/v2/users', 'GET'));
check($res_users_get === 'ok', 'Editor should be allowed GET /wp/v2/users');

$res_elementor = $plugin->block_restricted_editor_rest('ok', $server, new WP_REST_Request('/elementor/v1/forms', 'GET'));
check($res_elementor === 'ok', 'Editor should be allowed Elementor REST routes');

echo "PASS: $count Role Access checks\n";
