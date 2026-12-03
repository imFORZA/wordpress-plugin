<?php
/**
 * Stored XSS in the IMPress property carousel shortcode.
 *
 * An Author can publish [impress_property_carousel] but cannot post raw HTML.
 * WordPress 4.9.2 (the release this plugin declares as "Tested up to") runs
 * wp_filter_post_kses on content_save_pre for roles without unfiltered_html.
 * The display attribute is copied into the inline carousel script. A value
 * with no HTML tags survives kses and runs as JavaScript when the listing
 * request returns properties.
 *
 * These tests fail while that behavior is present and pass once display is
 * forced to an integer before it is placed in HTML or JavaScript.
 *
 * On PHP 7 the shortcode returns a script whose items: values call the
 * payload, and a quote in display breaks the carousel class into an event
 * handler. On PHP 8 the same non-numeric display throws TypeError at the
 * division inside that script string, so the callback never returns HTML.
 * Either result fails these tests.
 *
 * Untested siblings of the same concatenation (not the Author shortcode path):
 * - idx/widgets/impress-carousel-widget.php body() prints display the same way,
 *   but update() casts it to int and wp-admin/widgets.php allows only
 *   edit_theme_options, which WordPress 4.9.2 grants to administrators.
 * - idx/widgets/create-impress-widgets.php property_carousel_shortcode() is
 *   never registered with add_shortcode.
 * Other shortcode attributes that are concatenated into HTML (lead signup
 * button_text and agent_id, city-list id, property_type comments) are separate
 * sinks and are not covered here.
 *
 * Run: php tests/property-carousel-display-xss.php
 */

declare(strict_types=1);

$failures = 0;
$ran = 0;

function fail_test(string $name, string $message): void
{
    global $failures;
    $failures++;
    fwrite(STDERR, "FAIL {$name}: {$message}\n");
}

function pass_test(string $name): void
{
    fwrite(STDOUT, "PASS {$name}\n");
}

function run_test(string $name, callable $fn): void
{
    global $ran;
    $ran++;
    try {
        $fn();
        pass_test($name);
    } catch (AssertionFailed $e) {
        fail_test($name, $e->getMessage());
    } catch (Throwable $e) {
        fail_test($name, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    }
}

final class AssertionFailed extends RuntimeException
{
}

function assert_true($value, string $message): void
{
    if (!$value) {
        throw new AssertionFailed($message);
    }
}

function assert_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed($message . ' expected ' . var_export($expected, true) . ' got ' . var_export($actual, true));
    }
}

function assert_contains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) === false) {
        throw new AssertionFailed($message . " (missing {$needle})");
    }
}

function assert_not_contains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) !== false) {
        throw new AssertionFailed($message . " (found {$needle})");
    }
}

/*
 * WordPress 4.9.2 pieces that transform post content between an Author's
 * save and the front-end shortcode. The copies under tests/fixtures are the
 * files from tag 4.9.2; this harness only supplies functions those files call
 * that are not themselves part of the transformation.
 */
$wp_includes = __DIR__ . '/fixtures/wordpress-4.9.2/wp-includes';

$test_options = array(
    'blog_charset' => 'UTF-8',
    'use_balanceTags' => 0,
    'idx_broker_apikey' => 'test-api-key',
);

function get_option($option, $default = false)
{
    global $test_options;
    if (array_key_exists($option, $test_options)) {
        return $test_options[$option];
    }
    return $default;
}

function update_option($option, $value, $autoload = null)
{
    global $test_options;
    $test_options[$option] = $value;
    return true;
}

function is_multisite()
{
    return false;
}

function __($text, $domain = 'default')
{
    return $text;
}

function _x($text, $context, $domain = 'default')
{
    return $text;
}

function _doing_it_wrong($function, $message, $version)
{
}

function wp_allowed_protocols()
{
    static $protocols = array();
    if (empty($protocols)) {
        $protocols = array('http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn');
    }
    if (!did_action('wp_loaded')) {
        $protocols = array_unique((array) apply_filters('kses_allowed_protocols', $protocols));
    }
    return $protocols;
}

function wp_enqueue_style($handle, $src = '', $deps = array(), $ver = false, $media = 'all')
{
}

function wp_enqueue_script($handle, $src = '', $deps = array(), $ver = false, $in_footer = false)
{
}

function plugins_url($path = '', $plugin = '')
{
    return 'https://example.test/wp-content/plugins/wordpress-plugin/' . ltrim((string) $path, '/');
}

require $wp_includes . '/plugin.php';
require $wp_includes . '/formatting.php';
require $wp_includes . '/kses.php';
require $wp_includes . '/shortcodes.php';

/**
 * content_save_pre for a user without unfiltered_html, in registration order
 * from WordPress 4.9.2 default-filters.php and kses_init_filters().
 */
function author_saved_post_content(string $content): string
{
    $slashed = wp_slash($content);
    $slashed = convert_invalid_entities($slashed);
    $slashed = wp_filter_post_kses($slashed);
    $slashed = balanceTags($slashed);
    return wp_unslash($slashed);
}

/**
 * the_content filters that run before and through do_shortcode.
 * capital_P_dangit is omitted; it only rewrites the word "Wordpress".
 */
function render_post_content(string $content): string
{
    $content = wptexturize($content);
    $content = wpautop($content);
    $content = shortcode_unautop($content);
    return do_shortcode($content);
}

require dirname(__DIR__) . '/idx/initiate-plugin.php';
require dirname(__DIR__) . '/idx/autoloader.php';

$api = new IDX\Idx_Api();
$api->set_transient('idx_clients_accounttype_cache', array('Lite'), 7200);

function sample_listing(): array
{
    return array(
        'listingPrice' => '250000',
        'address' => '1 Main Street',
        'fullDetailsURL' => 'https://example.test/listing/1',
        'image' => array(
            array('url' => 'https://example.test/photo.jpg'),
        ),
        'remarksConcat' => 'A listing',
        'detailsURL' => '1-main',
        'streetNumber' => '1',
        'streetName' => 'Main',
        'streetDirection' => '',
        'unitNumber' => '',
        'cityName' => 'Town',
        'state' => 'TS',
        'bedrooms' => 3,
        'totalBaths' => 2,
        'sqFt' => 1200,
        'acres' => 0,
    );
}

function seed_featured_listings($listings): void
{
    $api = new IDX\Idx_Api();
    $api->set_transient('idx_clients_featured?disclaimers=true_cache', $listings, 7200);
}

function seed_saved_link_listings(string $saved_link_id, $listings): void
{
    $api = new IDX\Idx_Api();
    $key = 'idx_clients_savedlinks/' . $saved_link_id . '/results?disclaimers=true_cache';
    $api->set_transient($key, $listings, 7200);
}

$shortcodes = new IDX\Shortcodes\Register_Impress_Shortcodes();

/**
 * Run every inline script and every on* attribute in the rendered page.
 * Returns how many times carouselXssProbe was invoked, and owlCarousel configs.
 */
function execute_page_scripts(string $html): array
{
    $node = <<<'JS'
const fs = require('fs');
const html = fs.readFileSync(0, 'utf8');
let called = 0;
const owl = [];
const carouselXssProbe = () => { called++; return 1; };
const document = {};
function makeJQuery(arg) {
  if (arg === document) {
    return { ready(fn) { fn(makeJQuery); } };
  }
  return { owlCarousel(opts) { owl.push(opts || null); } };
}
function run(code) {
  try {
    new Function('carouselXssProbe', 'jQuery', 'document', code)(carouselXssProbe, makeJQuery, document);
  } catch (e) {
    return String(e && e.message ? e.message : e);
  }
  return null;
}
const scriptErrors = [];
const re = /<script\b[^>]*>([\s\S]*?)<\/script>/gi;
let m;
while ((m = re.exec(html)) !== null) {
  const err = run(m[1]);
  if (err) scriptErrors.push(err);
}
const attrRe = /\son([a-z]+)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/gi;
while ((m = attrRe.exec(html)) !== null) {
  const code = m[2] || m[3] || m[4] || '';
  run(code);
}
process.stdout.write(JSON.stringify({ called, owl, scriptErrors }));
JS;
    $descriptors = array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('pipe', 'w'),
    );
    $process = proc_open(array('node', '-e', $node), $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new AssertionFailed('node failed to start');
    }
    fwrite($pipes[0], $html);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) {
        throw new AssertionFailed('node exited ' . $exit . ' ' . $stderr . ' ' . $stdout);
    }
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded)) {
        throw new AssertionFailed('node returned ' . $stdout);
    }
    return $decoded;
}

function render_carousel_shortcode(string $shortcode): string
{
    $saved = author_saved_post_content($shortcode);
    return render_post_content($saved);
}

run_test('author_kses_strips_raw_script_but_keeps_tagless_display', function () {
    $script = author_saved_post_content('<script>carouselXssProbe()</script>');
    assert_not_contains('<script', strtolower($script), 'kses must remove a script tag from Author content');
    assert_not_contains('</script', strtolower($script), 'kses must remove a closing script tag from Author content');

    $shortcode = '[impress_property_carousel display="carouselXssProbe()" property_type="featured"]';
    $saved = author_saved_post_content($shortcode);
    assert_same($shortcode, $saved, 'tagless display value must survive the Author content filters');
});

run_test('featured_carousel_does_not_run_display_as_javascript', function () {
    seed_featured_listings(array(sample_listing()));
    $html = render_carousel_shortcode('[impress_property_carousel display="carouselXssProbe()" property_type="featured"]');
    assert_contains('owlCarousel', $html, 'carousel script must still render when listings are returned');
    assert_contains('impress-carousel-property', $html, 'listing markup must still render');
    $executed = execute_page_scripts($html);
    assert_same(0, $executed['called'], 'display must not run as JavaScript in the carousel script');
});

run_test('saved_link_carousel_does_not_run_display_as_javascript', function () {
    seed_saved_link_listings('42', array(sample_listing()));
    $html = render_carousel_shortcode('[impress_property_carousel display="carouselXssProbe()" property_type="savedlinks" saved_link_id="42"]');
    assert_contains('owlCarousel', $html, 'saved-link carousel script must still render when listings are returned');
    $executed = execute_page_scripts($html);
    assert_same(0, $executed['called'], 'saved-link carousel must not run display as JavaScript');
});

run_test('display_quote_breakout_is_not_an_event_handler', function () {
    seed_featured_listings(array(sample_listing()));
    $shortcode = '[impress_property_carousel display=\'x" onmouseover="carouselXssProbe()//\' property_type="featured"]';
    $saved = author_saved_post_content($shortcode);
    assert_contains('onmouseover', $saved, 'tagless attribute breakout must survive Author kses so the render path is what stops it');
    $html = render_post_content($saved);
    assert_contains('impress-carousel', $html, 'carousel markup must still render');
    $executed = execute_page_scripts($html);
    assert_same(0, $executed['called'], 'display must not become an event handler on the carousel markup');
});

run_test('numeric_display_still_starts_carousel_with_that_many_items', function () {
    seed_featured_listings(array(sample_listing()));
    $html = render_carousel_shortcode('[impress_property_carousel display="3" property_type="featured"]');
    $executed = execute_page_scripts($html);
    assert_same(0, $executed['called'], 'a numeric display must not invoke a probe');
    assert_true(!empty($executed['owl']), 'owlCarousel must be invoked for display 3');
    assert_true(empty($executed['scriptErrors']), 'display 3 must produce a script that parses: ' . json_encode($executed['scriptErrors']));
    $config = $executed['owl'][0];
    assert_same(3, $config['items'], 'top-level items must be the integer display value');
    assert_same(3, $config['responsive']['800']['items'], '800px items must be the integer display value');
    assert_contains('impress-listing-carousel-3', $html, 'carousel root class must use the integer display value');
});

run_test('empty_listing_response_does_not_print_the_carousel_script', function () {
    seed_featured_listings(array());
    $html = render_carousel_shortcode('[impress_property_carousel display="carouselXssProbe()" property_type="featured"]');
    assert_not_contains('owlCarousel', $html, 'no listings means no carousel script');
    assert_not_contains('carouselXssProbe', $html, 'display must not be echoed on the empty path');
    assert_contains('No properties found', $html, 'empty result must still tell the visitor there are no properties');
});

fwrite(STDOUT, "\n{$ran} tests, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
