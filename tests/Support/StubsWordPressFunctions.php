<?php

if (!function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

if (!function_exists('_e')) {
    function _e($text, $domain = 'default')
    {
        echo __($text, $domain);
    }
}

if (!function_exists('add_action')) {
    function add_action($hook_name, $callback, $priority = 10, $accepted_args = 1)
    {
        $GLOBALS['framework_test_actions'][$hook_name][] = $callback;

        return true;
    }
}

if (!function_exists('framework_test_do_action')) {
    function framework_test_do_action($hook_name)
    {
        $callbacks = $GLOBALS['framework_test_actions'][$hook_name] ?? [];

        $GLOBALS['framework_test_actions'][$hook_name] = [];

        foreach ($callbacks as $callback) {
            $callback();
        }

        return count($callbacks);
    }
}

if (!function_exists('add_filter')) {
    function add_filter($hook_name, $callback, $priority = 10, $accepted_args = 1)
    {
        $GLOBALS['framework_test_filters'][$hook_name][$priority][] = [$callback, (int) $accepted_args];

        return true;
    }
}

if (!function_exists('remove_all_filters')) {
    function remove_all_filters($hook_name, $priority = false)
    {
        if ($priority === false) {
            unset($GLOBALS['framework_test_filters'][$hook_name]);
        } else {
            unset($GLOBALS['framework_test_filters'][$hook_name][$priority]);
        }

        return true;
    }
}

if (!function_exists('__return_false')) {
    function __return_false()
    {
        return false;
    }
}

if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $options = 0, $depth = 512)
    {
        return json_encode($data, $options, $depth);
    }
}

if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4()
    {
        return '00000000-0000-4000-8000-000000000000';
    }
}

if (!function_exists('esc_html')) {
    function esc_html($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_url')) {
    function esc_url($url)
    {
        return (string) $url;
    }
}

if (!function_exists('esc_attr')) {
    function esc_attr($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_sql')) {
    function esc_sql($data)
    {
        if (is_array($data)) {
            return array_map('esc_sql', $data);
        }

        return addslashes((string) $data);
    }
}

if (!function_exists('home_url')) {
    function home_url($path = '')
    {
        return 'https://example.test' . '/' . ltrim((string) $path, '/');
    }
}

if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1)
    {
        return parse_url($url, $component);
    }
}

if (!function_exists('apply_filters')) {
    function apply_filters($hook_name, $value, ...$args)
    {
        $callbacks = $GLOBALS['framework_test_filters'][$hook_name] ?? [];

        ksort($callbacks);

        foreach ($callbacks as $priority_callbacks) {
            foreach ($priority_callbacks as [$callback, $accepted_args]) {
                $value = $callback(...array_slice(array_merge([$value], $args), 0, $accepted_args));
            }
        }

        return $value;
    }
}

if (!function_exists('locate_template')) {
    function locate_template($template_names, $load = false, $require_once = true, $args = [])
    {
        return '';
    }
}

if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        if (is_array($value)) {
            return array_map('wp_unslash', $value);
        }

        return is_string($value) ? stripslashes($value) : $value;
    }
}

if (!function_exists('absint')) {
    function absint($value)
    {
        return abs((int) $value);
    }
}

if (!function_exists('sanitize_key')) {
    function sanitize_key($key)
    {
        $key = strtolower((string) $key);

        return preg_replace('/[^a-z0-9_\-]/', '', $key);
    }
}

if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str)
    {
        return trim(strip_tags((string) $str));
    }
}

if (!function_exists('add_rewrite_rule')) {
    function add_rewrite_rule($regex, $query, $after = 'bottom')
    {
        return true;
    }
}

if (!function_exists('flush_rewrite_rules')) {
    function flush_rewrite_rules($hard = true)
    {
        return true;
    }
}

if (!function_exists('status_header')) {
    function status_header($code)
    {
        $GLOBALS['framework_test_status_header'] = (int) $code;

        return true;
    }
}

if (!function_exists('nocache_headers')) {
    function nocache_headers()
    {
        return true;
    }
}

if (!function_exists('wp_die')) {
    function wp_die($message = '', $title = '', $args = [])
    {
        throw new RuntimeException((string) $message);
    }
}

if (!function_exists('wp_safe_redirect')) {
    function wp_safe_redirect($location, $status = 302)
    {
        return true;
    }
}

if (!function_exists('get_query_var')) {
    function get_query_var($var, $default = '')
    {
        return $GLOBALS['framework_test_query_vars'][$var] ?? $default;
    }
}

if (!function_exists('is_admin')) {
    function is_admin()
    {
        return false;
    }
}

if (!function_exists('is_page')) {
    function is_page($page = '')
    {
        return (bool) ($GLOBALS['framework_test_is_page'] ?? false);
    }
}

if (!function_exists('get_queried_object_id')) {
    function get_queried_object_id()
    {
        return (int) ($GLOBALS['framework_test_queried_object_id'] ?? 0);
    }
}

if (!function_exists('get_permalink')) {
    function get_permalink($post = 0)
    {
        return 'https://example.test/?p=' . (int) $post;
    }
}

if (!function_exists('get_page_by_path')) {
    function get_page_by_path($page_path, $output = OBJECT, $post_type = 'page')
    {
        $pages = $GLOBALS['framework_test_pages'] ?? [];

        if (!isset($pages[$page_path])) {
            return null;
        }

        return (object) ['ID' => (int) $pages[$page_path]];
    }
}

if (!function_exists('wp_is_block_theme')) {
    function wp_is_block_theme()
    {
        return false;
    }
}

if (!function_exists('get_header')) {
    function get_header($name = null, $args = [])
    {
        echo '<!--header-->';
    }
}

if (!function_exists('get_footer')) {
    function get_footer($name = null, $args = [])
    {
        echo '<!--footer-->';
    }
}

if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}

if (!function_exists('sanitize_title')) {
    function sanitize_title($title, $fallback_title = '', $context = 'save')
    {
        $title = strtolower((string) $title);
        $title = preg_replace('/[^a-z0-9 _-]/', '', $title);
        $title = preg_replace('/\s+/', '-', $title);

        $title = trim($title, '-');

        return $title === '' ? $fallback_title : $title;
    }
}

if (!function_exists('is_serialized')) {
    function is_serialized($data, $strict = true)
    {
        if (!is_string($data)) {
            return false;
        }

        $data = trim($data);

        if ($data === 'N;') {
            return true;
        }

        if (strlen($data) < 4) {
            return false;
        }

        if ($data[1] !== ':') {
            return false;
        }

        return (bool) preg_match('/^(a|O|s|i|d|b|N):/', $data);
    }
}

if (!function_exists('maybe_serialize')) {
    function maybe_serialize($data)
    {
        if (is_array($data) || is_object($data)) {
            return serialize($data);
        }

        return $data;
    }
}

if (!function_exists('maybe_unserialize')) {
    function maybe_unserialize($data)
    {
        if (is_serialized($data)) {
            return @unserialize($data, ['allowed_classes' => false]);
        }

        return $data;
    }
}

if (!function_exists('get_user_by')) {
    function get_user_by($field, $value)
    {
        $users = $GLOBALS['framework_test_users'] ?? [];

        foreach ($users as $user) {
            if (isset($user[$field]) && (string) $user[$field] === (string) $value) {
                return (object) $user;
            }
        }

        return false;
    }
}

if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        protected $method;

        protected $route;

        protected $params;

        protected $headers;

        public function __construct(string $method = 'GET', string $route = '/test', array $params = [], array $headers = [])
        {
            $this->method = $method;
            $this->route = $route;
            $this->params = $params;
            $this->headers = $headers;
        }

        public function get_params()
        {
            return $this->params;
        }

        public function get_file_params()
        {
            return [];
        }

        public function get_method()
        {
            return $this->method;
        }

        public function get_route()
        {
            return $this->route;
        }

        public function get_headers()
        {
            return $this->headers;
        }

        public function get_url_params()
        {
            return $this->params['URL'] ?? [];
        }
    }
}

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        protected $code;

        protected $message;

        protected $data;

        public function __construct($code = '', $message = '', $data = '')
        {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code()
        {
            return $this->code;
        }

        public function get_error_message()
        {
            return $this->message;
        }

        public function get_error_data($code = '')
        {
            return $this->data;
        }
    }
}

if (!function_exists('is_ssl')) {
    function is_ssl()
    {
        return (bool) ($GLOBALS['framework_test_is_ssl'] ?? false);
    }
}

if (!class_exists('WP_Http_Cookie')) {
    class WP_Http_Cookie
    {
        public $name;

        public $value;

        public $expires;

        public $path;

        public $domain;

        public function __construct($data, $requested_url = '')
        {
            if (is_string($data)) {
                $data = ['name' => $data, 'value' => ''];
            }

            $this->name = $data['name'] ?? '';
            $this->value = $data['value'] ?? '';
            $this->expires = $data['expires'] ?? null;
            $this->path = $data['path'] ?? null;
            $this->domain = $data['domain'] ?? null;
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public $data;

        public $headers = [];

        public $status = 200;

        public function __construct($data = null, $status = 200, $headers = [])
        {
            $this->data = $data;
            $this->status = $status;
            $this->headers = $headers;
        }

        public function set_data($data)
        {
            $this->data = $data;
        }

        public function get_data()
        {
            return $this->data;
        }

        public function set_status($status)
        {
            $this->status = (int) $status;
        }

        public function get_status()
        {
            return $this->status;
        }

        public function set_headers($headers)
        {
            $this->headers = $headers;
        }

        public function get_headers()
        {
            return $this->headers;
        }

        public function header($key, $value, $replace = true)
        {
            if ($replace || !isset($this->headers[$key])) {
                $this->headers[$key] = $value;
            }
        }
    }
}

if (!function_exists('get_transient')) {
    function get_transient($key)
    {
        $store = $GLOBALS['framework_test_transients'] ?? [];

        if (!array_key_exists($key, $store)) {
            return false;
        }

        $entry = $store[$key];

        if (isset($entry['expires_at']) && $entry['expires_at'] !== 0 && $entry['expires_at'] <= time()) {
            unset($GLOBALS['framework_test_transients'][$key]);

            return false;
        }

        return $entry['value'];
    }
}

if (!function_exists('set_transient')) {
    function set_transient($key, $value, $expiration = 0)
    {
        if (!isset($GLOBALS['framework_test_transients'])) {
            $GLOBALS['framework_test_transients'] = [];
        }

        $GLOBALS['framework_test_transients'][$key] = [
            'value' => $value,
            'lifetime' => (int) $expiration,
            'expires_at' => $expiration ? time() + (int) $expiration : 0,
        ];

        return true;
    }
}

if (!function_exists('delete_transient')) {
    function delete_transient($key)
    {
        if (!isset($GLOBALS['framework_test_transients'][$key])) {
            return false;
        }

        unset($GLOBALS['framework_test_transients'][$key]);

        return true;
    }
}

if (!function_exists('wp_using_ext_object_cache')) {
    function wp_using_ext_object_cache()
    {
        return (bool) ($GLOBALS['framework_test_ext_object_cache'] ?? false);
    }
}

if (!function_exists('wp_cache_get')) {
    function wp_cache_get($key, $group = '')
    {
        $store = $GLOBALS['framework_test_object_cache'][$group] ?? [];

        return array_key_exists($key, $store) ? $store[$key] : false;
    }
}

if (!function_exists('wp_cache_set')) {
    function wp_cache_set($key, $value, $group = '', $expire = 0)
    {
        $GLOBALS['framework_test_object_cache'][$group][$key] = $value;

        return true;
    }
}

if (!function_exists('wp_cache_add')) {
    function wp_cache_add($key, $value, $group = '', $expire = 0)
    {
        if (array_key_exists($key, $GLOBALS['framework_test_object_cache'][$group] ?? [])) {
            return false;
        }

        $GLOBALS['framework_test_object_cache'][$group][$key] = $value;

        return true;
    }
}

if (!function_exists('wp_cache_delete')) {
    function wp_cache_delete($key, $group = '')
    {
        if (!isset($GLOBALS['framework_test_object_cache'][$group][$key])) {
            return false;
        }

        unset($GLOBALS['framework_test_object_cache'][$group][$key]);

        return true;
    }
}

if (!function_exists('wp_cache_incr')) {
    function wp_cache_incr($key, $offset = 1, $group = '')
    {
        if (!array_key_exists($key, $GLOBALS['framework_test_object_cache'][$group] ?? [])) {
            return false;
        }

        $value = (int) $GLOBALS['framework_test_object_cache'][$group][$key] + (int) $offset;

        $GLOBALS['framework_test_object_cache'][$group][$key] = $value;

        return $value;
    }
}

if (!function_exists('wp_cache_decr')) {
    function wp_cache_decr($key, $offset = 1, $group = '')
    {
        return wp_cache_incr($key, $offset * -1, $group);
    }
}

if (!function_exists('is_multisite')) {
    function is_multisite()
    {
        return (bool) ($GLOBALS['framework_test_multisite'] ?? false);
    }
}

if (!function_exists('get_current_network_id')) {
    function get_current_network_id()
    {
        return (int) ($GLOBALS['framework_test_network_id'] ?? 1);
    }
}

if (!function_exists('wp_get_referer')) {
    function wp_get_referer()
    {
        return $GLOBALS['framework_test_referer'] ?? false;
    }
}

if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 12, $special_chars = true, $extra_special_chars = false)
    {
        $characters = 'abcdef0123456789';
        $password = '';

        for ($index = 0; $index < $length; $index++) {
            $password .= $characters[random_int(0, strlen($characters) - 1)];
        }

        return $password;
    }
}

if (!function_exists('wp_salt')) {
    function wp_salt($scheme = 'auth')
    {
        return $GLOBALS['framework_test_salt'] ?? 'framework-test-salt';
    }
}

if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id()
    {
        return (int) ($GLOBALS['framework_test_blog_id'] ?? 1);
    }
}

if (!function_exists('get_option')) {
    function get_option($name, $default = false)
    {
        $store = $GLOBALS['framework_test_options'] ?? [];

        return array_key_exists($name, $store) ? $store[$name] : $default;
    }
}

if (!function_exists('update_option')) {
    function update_option($name, $value, $autoload = null)
    {
        if (!isset($GLOBALS['framework_test_options'])) {
            $GLOBALS['framework_test_options'] = [];
        }

        $GLOBALS['framework_test_options'][$name] = $value;
        $GLOBALS['framework_test_option_autoload'][$name] = $autoload;

        return true;
    }
}

if (!function_exists('delete_option')) {
    function delete_option($name)
    {
        if (!array_key_exists($name, $GLOBALS['framework_test_options'] ?? [])) {
            return false;
        }

        unset($GLOBALS['framework_test_options'][$name]);

        return true;
    }
}

if (!function_exists('get_site_option')) {
    function get_site_option($name, $default = false)
    {
        $store = $GLOBALS['framework_test_site_options'] ?? [];

        return array_key_exists($name, $store) ? $store[$name] : $default;
    }
}

if (!function_exists('update_site_option')) {
    function update_site_option($name, $value)
    {
        if (!isset($GLOBALS['framework_test_site_options'])) {
            $GLOBALS['framework_test_site_options'] = [];
        }

        $GLOBALS['framework_test_site_options'][$name] = $value;

        return true;
    }
}

if (!function_exists('delete_site_option')) {
    function delete_site_option($name)
    {
        if (!array_key_exists($name, $GLOBALS['framework_test_site_options'] ?? [])) {
            return false;
        }

        unset($GLOBALS['framework_test_site_options'][$name]);

        return true;
    }
}

if (!function_exists('get_site_transient')) {
    function get_site_transient($key)
    {
        $store = $GLOBALS['framework_test_site_transients'] ?? [];

        if (!array_key_exists($key, $store)) {
            return false;
        }

        $entry = $store[$key];

        if (isset($entry['expires_at']) && $entry['expires_at'] !== 0 && $entry['expires_at'] <= time()) {
            unset($GLOBALS['framework_test_site_transients'][$key]);

            return false;
        }

        return $entry['value'];
    }
}

if (!function_exists('set_site_transient')) {
    function set_site_transient($key, $value, $expiration = 0)
    {
        if (!isset($GLOBALS['framework_test_site_transients'])) {
            $GLOBALS['framework_test_site_transients'] = [];
        }

        $GLOBALS['framework_test_site_transients'][$key] = [
            'value' => $value,
            'lifetime' => (int) $expiration,
            'expires_at' => $expiration ? time() + (int) $expiration : 0,
        ];

        return true;
    }
}

if (!function_exists('delete_site_transient')) {
    function delete_site_transient($key)
    {
        if (!isset($GLOBALS['framework_test_site_transients'][$key])) {
            return false;
        }

        unset($GLOBALS['framework_test_site_transients'][$key]);

        return true;
    }
}

if (!function_exists('wp_upload_dir')) {
    function wp_upload_dir()
    {
        return ['basedir' => $GLOBALS['framework_test_upload_dir'] ?? sys_get_temp_dir()];
    }
}

if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        return (int) ($GLOBALS['framework_test_current_user_id'] ?? 0);
    }
}

if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 12, $special_chars = true, $extra_special_chars = false)
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $password = '';

        for ($index = 0; $index < $length; $index++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }
}

if (!function_exists('wp_mkdir_p')) {
    function wp_mkdir_p($target)
    {
        return is_dir($target) || @mkdir($target, 0777, true);
    }
}

if (!function_exists('wp_is_writable')) {
    function wp_is_writable($path)
    {
        if (in_array($path, $GLOBALS['framework_test_unwritable_paths'] ?? [], true)) {
            return false;
        }

        return is_writable($path);
    }
}

if (!function_exists('current_user_can')) {
    function current_user_can($capability)
    {
        return $GLOBALS['framework_test_user_can'][$capability] ?? true;
    }
}

if (!function_exists('sanitize_file_name')) {
    function sanitize_file_name($filename)
    {
        $special_chars = ['?', '[', ']', '/', '\\', '=', '<', '>', ':', ';', ',', "'", '"', '&', '$', '#', '*', '(', ')', '|', '~', '`', '!', '{', '}', '%', '+'];
        $filename = str_replace($special_chars, '', $filename);
        $filename = preg_replace('/\s+/', '-', trim($filename));

        return trim($filename, '.-_');
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}

if (!function_exists('get_plugins')) {
    function get_plugins()
    {
        return $GLOBALS['framework_test_plugins'] ?? [];
    }
}

if (!function_exists('is_plugin_active')) {
    function is_plugin_active($plugin)
    {
        return in_array($plugin, $GLOBALS['framework_test_active_plugins'] ?? [], true);
    }
}

if (!function_exists('activate_plugin')) {
    function activate_plugin($plugin, $redirect = '', $network_wide = false, $silent = false)
    {
        $error = $GLOBALS['framework_test_activate_plugin_error'] ?? null;

        if ($error instanceof WP_Error) {
            return $error;
        }

        $GLOBALS['framework_test_active_plugins'][] = $plugin;

        return null;
    }
}

if (!function_exists('deactivate_plugins')) {
    function deactivate_plugins($plugins, $silent = false, $network_wide = null)
    {
        $plugins = (array) $plugins;

        $GLOBALS['framework_test_active_plugins'] = array_values(array_diff(
            $GLOBALS['framework_test_active_plugins'] ?? [],
            $plugins
        ));
    }
}

if (!function_exists('delete_plugins')) {
    function delete_plugins($plugins)
    {
        $error = $GLOBALS['framework_test_delete_plugins_error'] ?? null;

        if ($error instanceof WP_Error) {
            return $error;
        }

        foreach ($plugins as $plugin) {
            unset($GLOBALS['framework_test_plugins'][$plugin]);
        }

        return true;
    }
}

if (!class_exists('Plugin_Upgrader')) {
    class Plugin_Upgrader
    {
        public function __construct($skin = null)
        {
        }

        public function install($package, $args = [])
        {
            $GLOBALS['framework_test_plugin_upgrader_install_args'] = $args;

            return $GLOBALS['framework_test_plugin_upgrader_install_result'] ?? true;
        }

        public function plugin_info()
        {
            return $GLOBALS['framework_test_plugin_upgrader_plugin_info'] ?? false;
        }
    }
}

if (!class_exists('Automatic_Upgrader_Skin')) {
    class Automatic_Upgrader_Skin
    {
        public function __construct($args = [])
        {
        }
    }
}

if (!function_exists('admin_url')) {
    function admin_url($path = '', $scheme = 'admin')
    {
        return 'https://example.test/wp-admin/' . ltrim((string) $path, '/');
    }
}

if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = [])
    {
        return $GLOBALS['framework_test_cron'][$hook]['timestamp'] ?? false;
    }
}

if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event($timestamp, $recurrence, $hook, $args = [], $wp_error = false)
    {
        $GLOBALS['framework_test_cron'][$hook] = [
            'timestamp' => $timestamp,
            'recurrence' => $recurrence,
        ];

        return true;
    }
}

if (!class_exists('WP_CLI')) {
    /**
     * Records what a command printed. error() throws, standing in for the real one's exit.
     */
    class WP_CLI
    {
        public static $messages = [];

        public static function add_command($name, $callable, $args = [])
        {
            return true;
        }

        public static function success($message)
        {
            static::$messages[] = ['success', $message];
        }

        public static function warning($message)
        {
            static::$messages[] = ['warning', $message];
        }

        public static function line($message = '')
        {
            static::$messages[] = ['line', $message];
        }

        public static function error($message, $exit = true)
        {
            static::$messages[] = ['error', $message];

            throw new RuntimeException((string) $message);
        }
    }
}

if (!defined('WPINC')) {
    define('WPINC', 'wp-includes');
}

if (!function_exists('do_action')) {
    function do_action($hook_name, ...$args)
    {
        $GLOBALS['framework_test_did_actions'][] = [$hook_name, $args];

        foreach ($GLOBALS['framework_test_actions'][$hook_name] ?? [] as $callback) {
            $callback(...$args);
        }
    }
}

if (!function_exists('wp_parse_args')) {
    function wp_parse_args($args, $defaults = [])
    {
        if (is_object($args)) {
            $parsed_args = get_object_vars($args);
        } elseif (is_array($args)) {
            $parsed_args = &$args;
        } else {
            parse_str((string) $args, $parsed_args);
        }

        return is_array($defaults) && $defaults ? array_merge($defaults, $parsed_args) : $parsed_args;
    }
}

if (!function_exists('get_bloginfo')) {
    function get_bloginfo($show = '', $filter = 'raw')
    {
        $info = [
            'version' => '6.9.4',
            'url' => 'https://example.test',
        ];

        return $info[$show] ?? '';
    }
}

if (!function_exists('wp_http_validate_url')) {
    function wp_http_validate_url($url)
    {
        return in_array($url, $GLOBALS['framework_test_unsafe_urls'] ?? [], true) ? false : $url;
    }
}

if (!function_exists('wp_kses_bad_protocol')) {
    function wp_kses_bad_protocol($content, $allowed_protocols)
    {
        return $content;
    }
}

if (!function_exists('get_temp_dir')) {
    function get_temp_dir()
    {
        return rtrim(sys_get_temp_dir(), '/') . '/';
    }
}

if (!function_exists('mbstring_binary_safe_encoding')) {
    function mbstring_binary_safe_encoding($reset = false)
    {
    }
}

if (!function_exists('reset_mbstring_encoding')) {
    function reset_mbstring_encoding()
    {
    }
}

if (!function_exists('wp_remote_request')) {
    function wp_remote_request($url, $args = [])
    {
        $GLOBALS['framework_test_remote_requests'][] = [$url, $args];

        $pre = apply_filters('pre_http_request', false, $args, $url);

        if ($pre !== false) {
            return $pre;
        }

        return $GLOBALS['framework_test_remote_response'] ?? [
            'headers' => [],
            'body' => '',
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    }
}

if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response)
    {
        if (is_wp_error($response) || !isset($response['body'])) {
            return '';
        }

        return $response['body'];
    }
}

if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response)
    {
        if (is_wp_error($response) || !isset($response['response']) || !is_array($response['response'])) {
            return '';
        }

        return $response['response']['code'];
    }
}

if (!function_exists('wp_remote_retrieve_response_message')) {
    function wp_remote_retrieve_response_message($response)
    {
        if (is_wp_error($response) || !isset($response['response']) || !is_array($response['response'])) {
            return '';
        }

        return $response['response']['message'];
    }
}

if (!function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($response, $header)
    {
        if (is_wp_error($response) || !isset($response['headers'])) {
            return '';
        }

        $headers = array_change_key_case((array) $response['headers'], CASE_LOWER);

        return $headers[strtolower($header)] ?? '';
    }
}
