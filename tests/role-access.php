<?php
// Isolated regression checks for Elementor_Role_Based_Access.
define('ABSPATH', __DIR__ . '/');

$filters = array();
$actions = array();
$is_admin_flag = false;
$doing_ajax_flag = false;
$current_user = null;
$menu = array();
$submenu = array();
$pagenow = '';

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
function absint($maybeint) { return abs((int) $maybeint); }
function get_post_type($id) { return $id === 55 ? 'elementor_library' : 'post'; }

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

$plugin = new Elementor_Role_Based_Access();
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

// 2. Editor on Theme Builder (admin.php?page=elementor-app)
$is_admin_flag = true;
$_GET['page'] = 'elementor-app';
$caps = $plugin->grant_scoped_elementor_caps(array(), array('manage_options', 'edit_theme_options', 'unfiltered_html'), array(), $editor);
check(!empty($caps['manage_options']) && !empty($caps['edit_theme_options']) && !empty($caps['unfiltered_html']), 'Editor should get scoped caps on elementor-app');

// Author on elementor-app must NOT get caps
$author_caps = $plugin->grant_scoped_elementor_caps(array(), array('manage_options', 'edit_theme_options'), array(), $author);
check(empty($author_caps['manage_options']) && empty($author_caps['edit_theme_options']), 'Author must not get caps on elementor-app');

// 3. Editor in live Elementor editor (action=elementor)
unset($_GET['page']);
$_GET['action'] = 'elementor';
$editor_live = $plugin->grant_scoped_elementor_caps(array(), array('unfiltered_html', 'edit_theme_options'), array(), $editor);
check(!empty($editor_live['unfiltered_html']) && !empty($editor_live['edit_theme_options']), 'Editor should get caps in live Elementor session');

// 4. Unrelated admin page (e.g. options-general.php) must NOT grant caps to Editor
unset($_GET['action']);
$pagenow = 'options-general.php';
$unrelated = $plugin->grant_scoped_elementor_caps(array(), array('manage_options', 'edit_theme_options', 'unfiltered_html'), array(), $editor);
check(empty($unrelated), 'Editor must not get scoped caps outside Elementor');

// 5. Author on Submissions page gets manage_options only
$_GET['page'] = 'e-form-submissions';
$author_sub = $plugin->grant_scoped_elementor_caps(array(), array('manage_options', 'edit_theme_options'), array(), $author);
check(!empty($author_sub['manage_options']) && empty($author_sub['edit_theme_options']), 'Author should get manage_options only on Submissions');
unset($_GET['page']);

// 6. Menu capability adjustments for Editor (including edit_theme_options under Templates)
$current_user = $editor;
$menu = array(
    array('Elementor', 'manage_options', 'elementor'),
    array('Templates', 'edit_theme_options', 'edit.php?post_type=elementor_library'),
    array('Settings', 'manage_options', 'options-general.php'),
);
$submenu = array(
    'elementor' => array(
        array('Settings', 'manage_options', 'elementor'),
        array('Role Manager', 'manage_options', 'elementor-role-manager'),
    ),
    'edit.php?post_type=elementor_library' => array(
        array('Theme Builder', 'edit_theme_options', 'elementor-app'),
    ),
);
$plugin->configure_elementor_menus();
check($menu[0][1] === 'edit_others_posts', 'Elementor menu should be exposed to Editor');
check($menu[1][1] === 'edit_others_posts', 'Templates menu with edit_theme_options should be exposed to Editor');
check($menu[2][1] === 'manage_options', 'Core WP Settings menu must stay locked');
check($submenu['edit.php?post_type=elementor_library'][0][1] === 'edit_others_posts', 'Theme Builder submenu should be exposed to Editor');

// 7. Menu adjustments for Author (Submissions only)
$current_user = $author;
$menu = array(array('Elementor', 'manage_options', 'elementor'));
$submenu = array(
    'elementor' => array(
        array('Settings', 'manage_options', 'elementor'),
        array('Submissions', 'manage_options', 'e-form-submissions'),
    ),
);
$plugin->configure_elementor_menus();
check($menu[0][1] === 'edit_posts', 'Elementor top-level menu should be exposed to Author');
check($submenu['elementor'][0][1] === 'manage_options', 'Elementor Settings must stay hidden for Author');
check($submenu['elementor'][1][1] === 'edit_posts', 'Submissions submenu should be exposed to Author');

echo "PASS: $count Role Access checks\n";
