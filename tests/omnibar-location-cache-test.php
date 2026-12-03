<?php
/**
 * Security tests for omnibar location ids reaching the IDX API and the public cache file.
 *
 * These tests fail while a signed-in user without manage_options can store a
 * dot-dot location id and the daily location job requests the leads resource
 * with the site access key, then writes that body to
 * wp-content/uploads/idx_cache/locationlist.js.
 *
 * Run from the plugin root:
 *   php tests/omnibar-location-cache-test.php
 */

require_once __DIR__ . '/support/bootstrap.php';

final class Omnibar_Location_Cache_Test
{
    private $failures = array();
    private $api_log;
    private $api_port;
    private $api_process;
    private $static_port;
    private $static_process;
    private $uploads;

    public function run()
    {
        $this->uploads = WP_CONTENT_DIR . '/uploads';
        $this->api_log = sys_get_temp_dir() . '/idx-omnibar-api-log-' . getmypid() . '.log';
        @unlink($this->api_log);
        $this->start_api_server();
        $GLOBALS['idx_test_api_origin'] = 'http://127.0.0.1:' . $this->api_port;
        putenv('IDX_TEST_API_ORIGIN=' . $GLOBALS['idx_test_api_origin']);

        // Plugin bootstrap registers wp_ajax_idx_update_omnibar_* and idx_omnibar_get_locations.
        new \IDX\Initiate_Plugin();

        $this->start_static_server();

        $tests = array(
            'test_subscriber_city_list_cannot_publish_leads',
            'test_subscriber_county_list_cannot_publish_leads',
            'test_subscriber_postal_code_list_cannot_publish_leads',
            'test_subscriber_custom_field_idx_id_cannot_publish_leads',
            'test_logged_out_user_cannot_store_location_ids',
            'test_default_list_still_writes_city_cache',
        );

        foreach ($tests as $test) {
            $this->reset_state();
            try {
                $this->$test();
                echo "PASS {$test}\n";
            } catch (Exception $e) {
                $this->failures[] = $test . ': ' . $e->getMessage();
                echo "FAIL {$test}: " . $e->getMessage() . "\n";
            }
        }

        $this->stop_process($this->api_process);
        $this->stop_process($this->static_process);

        if ($this->failures) {
            echo "\n" . count($this->failures) . " failed.\n";
            exit(1);
        }
        echo "\nAll tests passed.\n";
        exit(0);
    }

    private function test_subscriber_city_list_cannot_publish_leads()
    {
        $this->subscriber_posts_ccz('../../leads/lead', 'combinedActiveMLS', 'combinedActiveMLS');
        $this->run_location_job();
        $this->assert_leads_were_not_published('city-list');
    }

    private function test_subscriber_county_list_cannot_publish_leads()
    {
        $this->subscriber_posts_ccz('combinedActiveMLS', '../../leads/lead', 'combinedActiveMLS');
        $this->run_location_job();
        $this->assert_leads_were_not_published('county-list');
    }

    private function test_subscriber_postal_code_list_cannot_publish_leads()
    {
        $this->subscriber_posts_ccz('combinedActiveMLS', 'combinedActiveMLS', '../../leads/lead');
        $this->run_location_job();
        $this->assert_leads_were_not_published('zipcode-list');
    }

    private function test_subscriber_custom_field_idx_id_cannot_publish_leads()
    {
        idx_test_login_as_subscriber();
        $_POST = array(
            'action' => 'idx_update_omnibar_custom_fields',
            'fields' => array(
                array(
                    'idxID' => '../../leads/lead',
                    'value' => 'school',
                    'mlsPtID' => '1',
                    'name' => 'School',
                ),
            ),
            'mlsPtIDs' => array(),
            'placeholder' => 'City, Postal Code, Address, or Listing ID',
        );
        $_REQUEST = $_POST;
        // No nonce is supplied. A subscriber does not have manage_options.
        $this->dispatch_ajax('idx_update_omnibar_custom_fields');
        $this->run_location_job();
        $this->assert_leads_were_not_published('custom-field idxID');
    }

    private function test_logged_out_user_cannot_store_location_ids()
    {
        idx_test_logout();
        $_POST = array(
            'action' => 'idx_update_omnibar_current_ccz',
            'city-list' => '../../leads/lead',
            'county-list' => '../../leads/lead',
            'zipcode-list' => '../../leads/lead',
        );
        $_REQUEST = $_POST;
        $this->dispatch_ajax('idx_update_omnibar_current_ccz');
        $this->assert_same(
            false,
            get_option('idx_omnibar_current_city_list', false),
            'logged-out ajax stored a city list id'
        );
        $this->run_location_job();
        $this->assert_leads_were_not_published('logged-out city-list');
    }

    private function test_default_list_still_writes_city_cache()
    {
        idx_test_login_as_subscriber();
        $this->run_location_job();
        $body = $this->read_public_cache();
        $this->assert_true(
            strpos($body, 'CITY_SENTINEL_OMNIBAR') !== false,
            'location job did not write the combinedActiveMLS city list into the public cache. Body: ' . $body
        );
        $this->assert_true(
            strpos($body, 'LEAD_SENTINEL_OMNIBAR') === false,
            'default location job wrote lead records into the public cache'
        );
        $wire = $this->wire_paths();
        foreach ($wire as $path) {
            $this->assert_true(
                strpos($path, '/leads/') !== 0,
                'default location job requested ' . $path
            );
        }
    }

    private function subscriber_posts_ccz($city, $county, $zip)
    {
        idx_test_login_as_subscriber();
        $_POST = array(
            'action' => 'idx_update_omnibar_current_ccz',
            'city-list' => $city,
            'county-list' => $county,
            'zipcode-list' => $zip,
        );
        $_REQUEST = $_POST;
        $this->dispatch_ajax('idx_update_omnibar_current_ccz');
    }

    private function dispatch_ajax($action)
    {
        try {
            idx_test_dispatch_admin_ajax($action);
        } catch (Idx_Test_Ajax_Die $e) {
            // admin-ajax.php ends the request with wp_die() after the callback.
        } catch (Error $e) {
            // idx_update_omnibar_custom_fields calls $this->app->make() after update_option.
            // That property is not defined, so the request fatals after the option write.
            // The scheduled job still reads whatever was saved.
            if (strpos($e->getMessage(), 'make') === false && strpos($e->getMessage(), 'app') === false) {
                throw $e;
            }
        }
    }

    private function run_location_job()
    {
        $this->assert_true(
            has_action('idx_omnibar_get_locations'),
            'idx_omnibar_get_locations is not registered'
        );
        // wp-cron.php runs due hooks with do_action_ref_array($hook, $args).
        do_action('idx_omnibar_get_locations');
    }

    private function assert_leads_were_not_published($label)
    {
        $wire = $this->wire_paths();
        $this->assert_true(
            $this->job_reached_api($wire),
            $label . ': location job did not call the IDX API (citieslistname/countieslistname/postalcodeslistname missing). Paths: ' . implode(', ', $wire)
        );
        foreach ($wire as $path) {
            $this->assert_true(
                strpos($path, '/leads/') !== 0,
                $label . ': location job sent the site access key to ' . $path
            );
        }
        $cache = $this->read_public_cache();
        $this->assert_true(
            strpos($cache, 'LEAD_SENTINEL_OMNIBAR') === false,
            $label . ': public locationlist.js contains the leads response. Body starts: ' . substr($cache, 0, 400)
        );
    }

    private function job_reached_api($wire)
    {
        foreach ($wire as $path) {
            if (substr($path, -strlen('citieslistname')) === 'citieslistname'
                || substr($path, -strlen('countieslistname')) === 'countieslistname'
                || substr($path, -strlen('postalcodeslistname')) === 'postalcodeslistname'
            ) {
                return true;
            }
        }
        return false;
    }

    private function wire_paths()
    {
        if (!is_file($this->api_log)) {
            return array();
        }
        $paths = array();
        $lines = file($this->api_log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return array();
        }
        foreach ($lines as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && isset($row['path'])) {
                $paths[] = $row['path'];
            }
        }
        return $paths;
    }

    private function read_public_cache()
    {
        $path = $this->uploads . '/idx_cache/locationlist.js';
        $from_disk = is_file($path) ? (string) file_get_contents($path) : '';
        $url = 'http://127.0.0.1:' . $this->static_port . '/uploads/idx_cache/locationlist.js';
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $from_http = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($from_http)) {
            $from_http = '';
        }
        if ($from_disk !== '' && $status === 200 && $from_http !== $from_disk) {
            throw new Exception('anonymous HTTP body for locationlist.js did not match the file on disk');
        }
        if ($status === 200) {
            return $from_http;
        }
        return $from_disk;
    }

    private function reset_state()
    {
        $keep = array(
            'siteurl' => 'http://example.test',
            'home' => 'http://example.test',
            'idx_broker_apikey' => 'placeholder-access-key',
        );
        $GLOBALS['idx_test_options'] = $keep;
        $GLOBALS['idx_test_requests'] = array();
        $GLOBALS['idx_test_nonces'] = array();
        $_POST = array();
        $_GET = array();
        $_REQUEST = array();
        @unlink($this->api_log);
        $cache = $this->uploads . '/idx_cache/locationlist.js';
        if (is_file($cache)) {
            unlink($cache);
        }
        idx_test_logout();
    }

    private function start_api_server()
    {
        $this->api_port = $this->free_port();
        $router = __DIR__ . '/support/api-router.php';
        $cmd = 'php -S 127.0.0.1:' . $this->api_port . ' ' . escapeshellarg($router);
        $this->api_process = $this->start_background($cmd, array(
            'IDX_TEST_API_LOG' => $this->api_log,
        ));
        $this->wait_for_port($this->api_port);
    }

    private function start_static_server()
    {
        $this->static_port = $this->free_port();
        $root = WP_CONTENT_DIR;
        $cmd = 'php -S 127.0.0.1:' . $this->static_port . ' -t ' . escapeshellarg($root);
        $this->static_process = $this->start_background($cmd, array());
        $this->wait_for_port($this->static_port);
    }

    private function free_port()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!$socket) {
            throw new Exception('could not bind a port: ' . $errstr);
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr(strrchr($name, ':'), 1);
        if ($port <= 0) {
            throw new Exception('could not parse a free port');
        }
        return $port;
    }

    private function start_background($cmd, $env)
    {
        $spec = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );
        $full_env = array_merge($_ENV, $env);
        foreach ($full_env as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                unset($full_env[$key]);
            } else {
                $full_env[$key] = (string) $value;
            }
        }
        $process = proc_open($cmd, $spec, $pipes, null, $full_env);
        if (!is_resource($process)) {
            throw new Exception('failed to start ' . $cmd);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        return array('process' => $process, 'pipes' => $pipes);
    }

    private function wait_for_port($port)
    {
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($fp) {
                fclose($fp);
                return;
            }
            usleep(50000);
        }
        throw new Exception('server on port ' . $port . ' did not start');
    }

    private function stop_process($handle)
    {
        if (!is_array($handle) || !isset($handle['process'])) {
            return;
        }
        proc_terminate($handle['process']);
        proc_close($handle['process']);
    }

    private function assert_true($condition, $message)
    {
        if (!$condition) {
            throw new Exception($message);
        }
    }

    private function assert_same($expected, $actual, $message)
    {
        if ($expected !== $actual) {
            throw new Exception($message . ' expected ' . var_export($expected, true) . ' got ' . var_export($actual, true));
        }
    }
}

$test = new Omnibar_Location_Cache_Test();
$test->run();
