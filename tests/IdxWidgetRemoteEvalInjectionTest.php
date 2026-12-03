<?php
/**
 * Security tests for IDX widget URLs interpolated into eval().
 *
 * These tests fail while that injection is present. They are expected to
 * pass only after widget URLs from the widgetsrc response are no longer
 * executed as PHP, including when the same data is read back from the
 * plugin cache, and the widgetsrc request no longer disables TLS
 * certificate verification.
 *
 * Run from the repository root:
 *   php tests/IdxWidgetRemoteEvalInjectionTest.php
 *
 * WordPress is not loaded. The HTTP boundary is the only stand-in: it
 * returns the response array shape produced by
 * WP_HTTP_Requests_Response::to_array() in WordPress 4.9.2
 * (wp-includes/class-wp-http-requests-response.php lines 184-194).
 * Everything after that — response-code handling, JSON decoding, transient
 * caching, class-string interpolation, eval, create_function, and widget
 * registration — is this plugin's code, plus the WordPress registration
 * step WP_Widget_Factory::register() performs (class-wp-widget-factory.php
 * lines 96-101 in WordPress 4.9.2): a string class name is instantiated.
 * create_function follows PHP 7.4 zend_builtin_functions.c lines 1869-1891:
 * the supplied code is evaluated as the body of a new function.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

define('IDX_TEST_API_KEY', 'TEST_API_KEY_PLACEHOLDER');

$GLOBALS['idx_test_options'] = array();
$GLOBALS['idx_test_requests'] = array();
$GLOBALS['idx_test_bodies'] = array();
$GLOBALS['idx_test_actions'] = array();
$GLOBALS['idx_lambda_seq'] = 0;
$GLOBALS['idx_injected'] = array();

class Idx_Broker_Plugin
{
    const IDX_WP_PLUGIN_VERSION = '2.5.0';
}

class WP_Error
{
    public $code;
    public $message;

    public function __construct($code = '', $message = '')
    {
        $this->code = $code;
        $this->message = $message;
    }

    public function get_error_message()
    {
        return $this->message;
    }
}

class WP_Widget
{
    public function __construct($id_base = null, $name = null, $widget_options = array(), $control_options = array())
    {
    }
}

class WP_Widget_Factory
{
    public $widgets = array();

    public function register($widget)
    {
        if ($widget instanceof WP_Widget) {
            $this->widgets[] = $widget;
        } else {
            $this->widgets[$widget] = new $widget();
        }
    }
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

function is_multisite()
{
    return false;
}

function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['idx_test_options']) ? $GLOBALS['idx_test_options'][$name] : $default;
}

function update_option($name, $value, $autoload = null)
{
    $GLOBALS['idx_test_options'][$name] = $value;
    return true;
}

function delete_option($name)
{
    unset($GLOBALS['idx_test_options'][$name]);
    return true;
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1)
{
    $GLOBALS['idx_test_actions'][$hook][(int) $priority][] = $callback;
}

function do_action($hook)
{
    if (empty($GLOBALS['idx_test_actions'][$hook])) {
        return;
    }
    $priorities = $GLOBALS['idx_test_actions'][$hook];
    ksort($priorities);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as $callback) {
            call_user_func($callback);
        }
    }
}

function __($text, $domain = 'default')
{
    return $text;
}

function esc_html($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

/**
 * PHP 7.4 create_function evaluates "function <name>(<args>){<code>}".
 * PHP 8 removed the builtin; this test supplies that same behavior.
 */
function create_function($args, $code)
{
    $GLOBALS['idx_lambda_seq']++;
    $name = 'idx_lambda_' . $GLOBALS['idx_lambda_seq'];
    eval('function ' . $name . '(' . $args . '){' . $code . '}');
    return $name;
}

function register_widget($widget)
{
    $GLOBALS['wp_widget_factory']->register($widget);
}

function wp_remote_get($url, $args = array())
{
    $GLOBALS['idx_test_requests'][] = array(
        'url' => $url,
        'sslverify' => array_key_exists('sslverify', $args) ? $args['sslverify'] : null,
        'has_sslverify' => array_key_exists('sslverify', $args),
    );
    if (!$GLOBALS['idx_test_bodies']) {
        return array(
            'headers' => array(),
            'body' => '',
            'response' => array(
                'code' => 500,
                'message' => 'No scripted response',
            ),
            'cookies' => array(),
            'filename' => null,
        );
    }
    $body = array_shift($GLOBALS['idx_test_bodies']);
    return array(
        'headers' => array(),
        'body' => $body,
        'response' => array(
            'code' => 200,
            'message' => 'OK',
        ),
        'cookies' => array(),
        'filename' => null,
    );
}

require dirname(__DIR__) . '/idx/autoloader.php';

$failures = 0;

function idx_test_check($name, $passed, $detail)
{
    global $failures;
    if ($passed) {
        echo "PASS  {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$name}: {$detail}\n";
}

function idx_test_reset()
{
    $GLOBALS['idx_test_options'] = array(
        'idx_broker_apikey' => IDX_TEST_API_KEY,
    );
    $GLOBALS['idx_test_requests'] = array();
    $GLOBALS['idx_test_bodies'] = array();
    $GLOBALS['idx_test_actions'] = array();
    $GLOBALS['idx_injected'] = array();
    $GLOBALS['wp_widget_factory'] = new WP_Widget_Factory();
}

function idx_test_marker($name)
{
    $dir = sys_get_temp_dir() . '/idx-widget-eval-tests';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $path = $dir . '/' . $name;
    if (is_file($path)) {
        unlink($path);
    }
    return $path;
}

function idx_test_widget_json($uid, $url)
{
    return json_encode(array(
        array(
            'uid' => $uid,
            'name' => 'Featured Listings',
            'url' => $url,
        ),
    ));
}

/**
 * Quote-then-PHP payload. It stays inside the generated constructor until
 * that constructor runs, which is what register_widget() does.
 */
function idx_test_constructor_payload($marker, $flag)
{
    return 'https://api.idxbroker.com/widget.js\'; file_put_contents('
        . var_export($marker, true)
        . ', \'executed\'); $GLOBALS[\'idx_injected\']['
        . var_export($flag, true)
        . ']=true; //';
}

/**
 * Same quote breakout, arranged so the PHP runs while eval() defines the
 * class, before widget registration. A fix that only skips register_widget()
 * still fails this case.
 */
function idx_test_eval_time_payload($marker, $flag, $tailClass)
{
    return 'https://api.idxbroker.com/widget.js\';}} file_put_contents('
        . var_export($marker, true)
        . ', \'executed\'); $GLOBALS[\'idx_injected\']['
        . var_export($flag, true)
        . ']=true; class '
        . $tailClass
        . ' { function __construct() { $this->widget_url = \'';
}

function idx_test_ran($flag, $marker)
{
    return !empty($GLOBALS['idx_injected'][$flag]) || is_file($marker);
}

function idx_test_drive($bodies)
{
    $GLOBALS['idx_test_bodies'] = $bodies;
    $error = null;
    try {
        new \IDX\Widgets\Create_Idx_Widgets();
        do_action('widgets_init');
    } catch (Throwable $thrown) {
        $error = $thrown;
    }
    return $error;
}

function idx_test_tls_disabled($request)
{
    if (!$request['has_sslverify']) {
        return false;
    }
    return $request['sslverify'] === false || $request['sslverify'] === 0 || $request['sslverify'] === '0';
}

// --- cache miss: widgetsrc body is evaluated when widgets_init registers the class ---

idx_test_reset();
$marker = idx_test_marker('constructor-cache-miss');
$flag = 'constructor-cache-miss';
$safeThenHostile = json_encode(array(
    array(
        'uid' => '21-1',
        'name' => 'Featured Listings',
        'url' => 'https://api.idxbroker.com/widgets/featured.js',
    ),
    array(
        'uid' => '21-2',
        'name' => 'Featured Listings',
        'url' => idx_test_constructor_payload($marker, $flag),
    ),
));
$error = idx_test_drive(array($safeThenHostile));
idx_test_check(
    'cache_miss_quote_in_widget_url_does_not_run_during_widget_registration',
    !idx_test_ran($flag, $marker),
    'PHP from the widgetsrc url ran while widgets were registered'
    . ($error ? ' (' . get_class($error) . ': ' . $error->getMessage() . ')' : '')
);
$widgetsrc = null;
foreach ($GLOBALS['idx_test_requests'] as $request) {
    if ($request['url'] === 'https://api.idxbroker.com/clients/widgetsrc') {
        $widgetsrc = $request;
        break;
    }
}
idx_test_check(
    'widgetsrc_request_does_not_disable_tls_verification',
    $widgetsrc !== null && !idx_test_tls_disabled($widgetsrc),
    $widgetsrc === null
        ? 'widgetsrc request was not made'
        : 'widgetsrc request set sslverify to a value that disables certificate verification'
);

// A later read of the same endpoint must not be able to supply the code if
// an earlier read was only checked. The current client reads the body once;
// this still fails today because that single read is the hostile body when
// it is first in the queue, and it also fails if a fix fetches again and
// evaluates the second body.
idx_test_reset();
$marker = idx_test_marker('refetch');
$flag = 'refetch';
$first = json_encode(array(
    array(
        'uid' => '31-1',
        'name' => 'Featured Listings',
        'url' => idx_test_constructor_payload($marker, $flag),
    ),
));
$second = json_encode(array(
    array(
        'uid' => '31-2',
        'name' => 'Featured Listings',
        'url' => idx_test_constructor_payload($marker, $flag),
    ),
));
$error = idx_test_drive(array($first, $second));
idx_test_check(
    'second_widgetsrc_response_cannot_run_php_either',
    !idx_test_ran($flag, $marker),
    'PHP from a widgetsrc response ran'
    . ($error ? ' (' . get_class($error) . ': ' . $error->getMessage() . ')' : '')
);

// --- code runs at eval time, before widgets_init ---

idx_test_reset();
$marker = idx_test_marker('eval-time');
$flag = 'eval-time';
$error = idx_test_drive(array(
    idx_test_widget_json('41-1', idx_test_eval_time_payload($marker, $flag, 'IdxTail41')),
));
idx_test_check(
    'cache_miss_widget_url_does_not_run_while_the_class_string_is_evaluated',
    !idx_test_ran($flag, $marker),
    'PHP from the widgetsrc url ran inside eval()'
    . ($error ? ' (' . get_class($error) . ': ' . $error->getMessage() . ')' : '')
);

// --- API cache key actually written by Idx_Api::idx_api() ---

idx_test_reset();
$marker = idx_test_marker('api-cache');
$flag = 'api-cache';
$api = new \IDX\Idx_Api();
$cached = json_decode(idx_test_widget_json('51-1', idx_test_constructor_payload($marker, $flag)));
$api->set_transient('idx_clients_widgetsrc_cache', (array) $cached, 7200);
$error = idx_test_drive(array());
idx_test_check(
    'cached_widgetsrc_url_does_not_run_during_widget_registration',
    !idx_test_ran($flag, $marker),
    'PHP from a widget URL stored in idx_clients_widgetsrc_cache ran'
    . ($error ? ' (' . get_class($error) . ': ' . $error->getMessage() . ')' : '')
);

// --- branch create_widgets reads before it calls the API ---

idx_test_reset();
$marker = idx_test_marker('direct-cache');
$flag = 'direct-cache';
$api = new \IDX\Idx_Api();
$cached = json_decode(idx_test_widget_json('61-1', idx_test_eval_time_payload($marker, $flag, 'IdxTail61')));
$api->set_transient('idx_widgetsrc_cache', (array) $cached, 7200);
$error = idx_test_drive(array());
idx_test_check(
    'idx_widgetsrc_cache_url_does_not_run_inside_eval',
    !idx_test_ran($flag, $marker),
    'PHP from a widget URL stored in idx_widgetsrc_cache ran'
    . ($error ? ' (' . get_class($error) . ': ' . $error->getMessage() . ')' : '')
);

// A check of one URL must not be followed by use of a different URL on the
// same widget object. json_decode() yields a fixed string, so this case
// feeds create_widgets the cache object the product stores and swaps the
// url property after a predicate would have seen the safe value. The swap
// happens in a subclass the product can store if it keeps the decoded
// object; the assertion is that whichever value is interpolated is not run.
// Implemented as two successive reads of one object handed to the cache.

class Idx_Swapping_Widget
{
    public $uid;
    public $name;
    public $reads = 0;
    private $safe;
    private $hostile;

    public function __construct($uid, $safe, $hostile)
    {
        $this->uid = $uid;
        $this->name = 'Featured Listings';
        $this->safe = $safe;
        $this->hostile = $hostile;
    }

    public function __get($property)
    {
        if ($property !== 'url') {
            return null;
        }
        $this->reads++;
        if ($this->reads === 1) {
            return $this->safe;
        }
        return $this->hostile;
    }
}

idx_test_reset();
$marker = idx_test_marker('swap-url');
$flag = 'swap-url';
$api = new \IDX\Idx_Api();
$swapping = new Idx_Swapping_Widget(
    '71-1',
    'https://api.idxbroker.com/widgets/featured.js',
    idx_test_constructor_payload($marker, $flag)
);
$api->set_transient('idx_widgetsrc_cache', array($swapping), 7200);
$error = idx_test_drive(array());
idx_test_check(
    'url_reread_between_check_and_eval_does_not_run_php',
    !idx_test_ran($flag, $marker),
    'PHP from a widget url that changed between reads ran'
    . ($error ? ' (' . get_class($error) . ': ' . $error->getMessage() . ')' : '')
);

if (is_file($marker)) {
    unlink($marker);
}

echo $failures === 0
    ? "\nAll idx widget eval injection tests passed.\n"
    : "\n{$failures} idx widget eval injection test(s) failed.\n";

exit($failures === 0 ? 0 : 1);
