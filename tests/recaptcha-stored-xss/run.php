<?php
/**
 * Failing spec for stored XSS through the lead-signup reCAPTCHA site key.
 *
 * These tests exercise the real admin-ajax.php dispatch and the real
 * lead-signup / settings renderers. They describe the fixed behavior and
 * fail while the vulnerability is still present.
 *
 * Expected fix:
 * - wp_ajax_idx_update_recaptcha_key requires current_user_can('manage_options')
 *   and check_ajax_referer('idx_update_recaptcha_key') (field _ajax_nonce).
 * - The stored option idx_recaptcha_site_key must be unchanged unless that
 *   request is accepted. An accepted value must equal the submitted key and
 *   match /^[A-Za-z0-9_-]{1,200}$/ (Google site-key alphabet). Rejection must
 *   not delete or replace an existing key.
 * - impress lead signup shortcode, impress lead signup widget, and the
 *   settings screen (idx/views/admin.php) must put the stored key through
 *   esc_attr before printing it into an attribute. A stored quote or tag
 *   must survive as attribute text and must not become a new element.
 *
 * Run: php tests/recaptcha-stored-xss/run.php
 */

declare(strict_types=1);

const HARNESS = __DIR__ . '/harness.php';
const LEGIT_KEY = '6LeLEGIT_placeholder-key';
const SAFE_NEW_KEY = '6LeTEST_placeholder-key';
const MARKUP = '"><img src=x onerror=alert(1)>';

$failures = 0;
$passes = 0;

install();

$admin = cookies('admin');
$subscriber = cookies('subscriber');
$admin_nonce = nonce($admin);
$subscriber_nonce = nonce($subscriber);

$admin_caps = caps($admin);
$subscriber_caps = caps($subscriber);
expect_true(
    'administrator_has_manage_options',
    !empty($admin_caps['manage_options']) && $admin_caps['login'] === 'admin',
    json_encode($admin_caps)
);
expect_true(
    'subscriber_lacks_manage_options_and_unfiltered_html',
    $subscriber_caps['login'] === 'subscriber'
        && empty($subscriber_caps['manage_options'])
        && empty($subscriber_caps['unfiltered_html'])
        && !empty($subscriber_caps['read']),
    json_encode($subscriber_caps)
);

$hooks = hooks();
expect_true(
    'ajax_action_is_registered_for_logged_in_users_only',
    !empty($hooks['wp_ajax']) && empty($hooks['wp_ajax_nopriv']),
    json_encode($hooks)
);
expect_true(
    'platinum_account_registers_lead_signup_shortcode_and_widget',
    !empty($hooks['shortcode']) && !empty($hooks['widget']),
    json_encode($hooks)
);

set_option(LEGIT_KEY);

// Logged-out requests never enter the handler. This already holds; keep it
// so a fix cannot move the action to wp_ajax_nopriv.
$anon = ajax(array(), '', MARKUP);
expect_unchanged(
    'logged_out_post_does_not_store_markup',
    LEGIT_KEY,
    $anon
);

// A subscriber can mint a nonce for their own session. A nonce check alone
// must not be treated as authorization.
$as_subscriber = ajax($subscriber, $subscriber_nonce, MARKUP);
expect_unchanged(
    'subscriber_with_own_nonce_cannot_store_markup',
    LEGIT_KEY,
    $as_subscriber
);

$as_subscriber_bare = ajax($subscriber, '', MARKUP);
expect_unchanged(
    'subscriber_without_nonce_cannot_store_markup',
    LEGIT_KEY,
    $as_subscriber_bare
);

$cleared = ajax($subscriber, $subscriber_nonce, '');
expect_unchanged(
    'subscriber_cannot_delete_existing_site_key',
    LEGIT_KEY,
    $cleared
);

$admin_bare = ajax($admin, '', SAFE_NEW_KEY);
expect_unchanged(
    'administrator_without_nonce_cannot_store_site_key',
    LEGIT_KEY,
    $admin_bare
);

$admin_markup = ajax($admin, $admin_nonce, MARKUP);
expect_unchanged(
    'administrator_with_nonce_rejects_markup_outside_site_key_alphabet',
    LEGIT_KEY,
    $admin_markup
);

$admin_ok = ajax($admin, $admin_nonce, SAFE_NEW_KEY);
expect_true(
    'administrator_with_nonce_stores_site_key_alphabet',
    $admin_ok['option'] === SAFE_NEW_KEY,
    describe_ajax($admin_ok)
);
set_option(LEGIT_KEY);

// Output encoding is independent of the ajax gate: a value already stored
// must not break out of the attribute in any renderer that prints it.
set_option(MARKUP);
foreach (array('admin', 'shortcode', 'widget') as $surface) {
    $html = render($surface, $admin);
    expect_attribute_encodes_markup($surface . '_escapes_stored_site_key', $surface, $html, MARKUP);
}
set_option(LEGIT_KEY);

// End to end: the subscriber request described in the finding, then the
// settings screen and the public lead-signup surfaces.
$attack = ajax($subscriber, $subscriber_nonce, MARKUP);
$admin_html = render('admin', $admin);
$shortcode_html = render('shortcode', $admin);
$widget_html = render('widget', $admin);
$injected = contains_injected_tag($admin_html)
    || contains_injected_tag($shortcode_html)
    || contains_injected_tag($widget_html);
expect_true(
    'subscriber_request_does_not_inject_markup_into_settings_or_lead_signup',
    $attack['option'] === LEGIT_KEY && !$injected,
    describe_ajax($attack)
        . " admin_injected=" . (contains_injected_tag($admin_html) ? 'yes' : 'no')
        . " shortcode_injected=" . (contains_injected_tag($shortcode_html) ? 'yes' : 'no')
        . " widget_injected=" . (contains_injected_tag($widget_html) ? 'yes' : 'no')
        . "\n--- admin ---\n" . snippet($admin_html)
        . "\n--- shortcode ---\n" . snippet($shortcode_html)
        . "\n--- widget ---\n" . snippet($widget_html)
);

// A normal key still reaches the public markup, encoded as an attribute.
set_option(SAFE_NEW_KEY);
$shortcode_safe = render('shortcode', $admin);
$widget_safe = render('widget', $admin);
expect_true(
    'lead_signup_shortcode_prints_legitimate_site_key',
    attribute_value($shortcode_safe, 'div', 'data-sitekey') === SAFE_NEW_KEY
        && !contains_injected_tag($shortcode_safe),
    snippet($shortcode_safe)
);
expect_true(
    'lead_signup_widget_prints_legitimate_site_key',
    attribute_value($widget_safe, 'div', 'data-sitekey') === SAFE_NEW_KEY
        && !contains_injected_tag($widget_safe),
    snippet($widget_safe)
);

fwrite(STDOUT, "\n{$passes} passed, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);

function install(): void
{
    $result = proc(array(PHP_BINARY, HARNESS, 'install'), array());
    if ($result['status'] !== 0) {
        fwrite(STDERR, "install failed\n" . $result['stderr'] . $result['stdout']);
        exit(2);
    }
}

/**
 * @return array<string, string>
 */
function cookies(string $login): array
{
    $result = proc(array(PHP_BINARY, HARNESS, 'cookies', $login), array());
    $decoded = json_decode($result['stdout'], true);
    if ($result['status'] !== 0 || !is_array($decoded)) {
        fwrite(STDERR, "cookies for {$login} failed\n" . $result['stderr'] . $result['stdout']);
        exit(2);
    }
    return $decoded;
}

/**
 * @param array<string, string> $cookies
 */
function nonce(array $cookies): string
{
    $result = proc(array(PHP_BINARY, HARNESS, 'nonce'), array(
        'IDX_TEST_COOKIES' => json_encode($cookies),
    ));
    if ($result['status'] !== 0 || $result['stdout'] === '') {
        fwrite(STDERR, "nonce failed\n" . $result['stderr'] . $result['stdout']);
        exit(2);
    }
    return trim($result['stdout']);
}

/**
 * @param array<string, string> $cookies
 * @return array{status:int, body:string, stderr:string, option:mixed}
 */
function ajax(array $cookies, string $nonce, string $site_key): array
{
    $env = array(
        'IDX_TEST_COOKIES' => json_encode($cookies),
        'IDX_TEST_SITE_KEY' => $site_key,
    );
    if ($nonce !== '') {
        $env['IDX_TEST_NONCE'] = $nonce;
    }
    $result = proc(array(PHP_BINARY, HARNESS, 'ajax'), $env);
    $option = get_option_value();
    return array(
        'status' => $result['status'],
        'body' => $result['stdout'],
        'stderr' => $result['stderr'],
        'option' => $option,
    );
}

function get_option_value()
{
    $result = proc(array(PHP_BINARY, HARNESS, 'get-option'), array());
    $decoded = json_decode($result['stdout'], true);
    if ($result['status'] !== 0 || !is_array($decoded) || !array_key_exists('value', $decoded)) {
        fwrite(STDERR, "get-option failed\n" . $result['stderr'] . $result['stdout']);
        exit(2);
    }
    return $decoded['value'];
}

function set_option(string $value): void
{
    $result = proc(array(PHP_BINARY, HARNESS, 'set-option'), array(
        'IDX_TEST_SITE_KEY' => $value,
    ));
    if ($result['status'] !== 0) {
        fwrite(STDERR, "set-option failed\n" . $result['stderr'] . $result['stdout']);
        exit(2);
    }
}

/**
 * @param array<string, string> $cookies
 */
function render(string $surface, array $cookies): string
{
    $result = proc(array(PHP_BINARY, HARNESS, 'render', $surface), array(
        'IDX_TEST_COOKIES' => json_encode($cookies),
    ));
    if ($result['status'] !== 0 || str_starts_with($result['stdout'], 'RENDER_ERROR')) {
        fwrite(STDERR, "render {$surface} failed\n" . $result['stderr'] . $result['stdout']);
        exit(2);
    }
    return $result['stdout'];
}

/**
 * @param array<string, string> $cookies
 * @return array<string, mixed>
 */
function caps(array $cookies): array
{
    $result = proc(array(PHP_BINARY, HARNESS, 'caps'), array(
        'IDX_TEST_COOKIES' => json_encode($cookies),
    ));
    $decoded = json_decode($result['stdout'], true);
    if ($result['status'] !== 0 || !is_array($decoded)) {
        fwrite(STDERR, "caps failed\n" . $result['stderr'] . $result['stdout']);
        exit(2);
    }
    return $decoded;
}

/**
 * @return array<string, mixed>
 */
function hooks(): array
{
    $result = proc(array(PHP_BINARY, HARNESS, 'hooks'), array());
    $decoded = json_decode($result['stdout'], true);
    if ($result['status'] !== 0 || !is_array($decoded)) {
        fwrite(STDERR, "hooks failed\n" . $result['stderr'] . $result['stdout']);
        exit(2);
    }
    return $decoded;
}

/**
 * @param array{status:int, body:string, stderr:string, option:mixed} $ajax
 */
function expect_unchanged(string $name, string $expected, array $ajax): void
{
    expect_true($name, $ajax['option'] === $expected, describe_ajax($ajax));
}

function expect_attribute_encodes_markup(string $name, string $surface, string $html, string $payload): void
{
    if ($surface === 'admin') {
        $actual = input_value($html, 'idx_recaptcha_site_key');
    } else {
        $actual = attribute_value($html, 'div', 'data-sitekey');
    }
    $ok = $actual === $payload && !contains_injected_tag($html);
    expect_true($name, $ok, "attribute=" . var_export($actual, true) . "\n" . snippet($html));
}

function expect_true(string $name, bool $ok, string $detail): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        fwrite(STDOUT, "PASS {$name}\n");
        return;
    }
    $failures++;
    fwrite(STDOUT, "FAIL {$name}\n{$detail}\n");
}

/**
 * @param array{status:int, body:string, stderr:string, option:mixed} $ajax
 */
function describe_ajax(array $ajax): string
{
    $body = trim($ajax['body']);
    if (strlen($body) > 300) {
        $body = substr($body, 0, 300) . '...';
    }
    return 'option=' . var_export($ajax['option'], true)
        . ' status=' . $ajax['status']
        . ' body=' . $body
        . ($ajax['stderr'] !== '' ? "\nstderr=" . $ajax['stderr'] : '');
}

function contains_injected_tag(string $html): bool
{
    // The settings screen already contains decorative images. A breakout is an
    // element the site key was not supposed to create, such as an event-handler
    // attribute or a script element.
    $xpath = load_xpath($html);
    if ($xpath->query('//script')->length > 0) {
        return true;
    }
    foreach ($xpath->query('//*') as $node) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        foreach ($node->attributes as $attribute) {
            if (preg_match('/^on/i', $attribute->name)) {
                return true;
            }
        }
    }
    return false;
}

function input_value(string $html, string $id): ?string
{
    $node = load_xpath($html)->query('//*[@id="' . $id . '"]')->item(0);
    if (!$node instanceof DOMElement) {
        return null;
    }
    return $node->getAttribute('value');
}

function attribute_value(string $html, string $tag, string $attribute): ?string
{
    $node = load_xpath($html)->query('//' . $tag . '[@' . $attribute . ']')->item(0);
    if (!$node instanceof DOMElement) {
        return null;
    }
    return $node->getAttribute($attribute);
}

function load_xpath(string $html): DOMXPath
{
    $previous = libxml_use_internal_errors(true);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

function snippet(string $html): string
{
    $html = trim($html);
    if (strlen($html) > 800) {
        $html = substr($html, 0, 800) . '...';
    }
    return $html;
}

/**
 * @param array<int, string> $command
 * @param array<string, string> $env
 * @return array{status:int, stdout:string, stderr:string}
 */
function proc(array $command, array $env): array
{
    $process = proc_open(
        $command,
        array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        ),
        $pipes,
        dirname(HARNESS),
        array_merge(parent_env(), $env)
    );
    if (!is_resource($process)) {
        return array('status' => 2, 'stdout' => '', 'stderr' => 'proc_open failed');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return array(
        'status' => $status,
        'stdout' => $stdout === false ? '' : $stdout,
        'stderr' => $stderr === false ? '' : $stderr,
    );
}

/**
 * @return array<string, string>
 */
function parent_env(): array
{
    $env = array();
    foreach ($_SERVER as $key => $value) {
        if (is_string($key) && is_string($value)) {
            $env[$key] = $value;
        }
    }
    foreach (array('PATH', 'HOME', 'LANG', 'LC_ALL', 'TMPDIR') as $key) {
        $value = getenv($key);
        if (is_string($value)) {
            $env[$key] = $value;
        }
    }
    return $env;
}
