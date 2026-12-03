<?php
/**
 * Certificate-verification tests for the IDX Broker API client.
 *
 * These tests fail while outbound IDX requests disable certificate checks,
 * and they pass once those requests reject an untrusted certificate without
 * sending the access key.
 *
 * Run from the plugin root:
 *
 *   php tests/tls/run-idx-certificate-verification.php
 *
 * Requires php-cli, php-curl, python3, openssl, and sudo (the local peer
 * binds TCP port 443, which is the port the plugin requests). The runner
 * downloads WordPress 4.9.2 on first use.
 */

$root = dirname(__DIR__, 2);
$runtime = '/tmp/idx-certificate-verification';
$capture_dir = $runtime . '/captured';
$wordpress = $runtime . '/wordpress';
$marker = 'idx-certificate-verification-test';
$placeholder = 'placeholder-access-key';
$server_proc = null;

function tls_fail($message) {
    fwrite(STDERR, $message . "\n");
    exit(2);
}

function tls_exec($command) {
    exec($command . ' 2>&1', $output, $code);
    return array($code, implode("\n", $output));
}

function tls_hosts_add($marker) {
    $hosts = file_get_contents('/etc/hosts');
    if ($hosts === false) {
        tls_fail('Could not read /etc/hosts');
    }
    if (strpos($hosts, $marker) !== false) {
        return;
    }
    $line = '127.0.0.1 api.idxbroker.com # ' . $marker;
    list($code, $output) = tls_exec('printf %s ' . escapeshellarg($line . "\n") . ' | sudo tee -a /etc/hosts >/dev/null');
    if ($code !== 0) {
        tls_fail("Could not update /etc/hosts\n" . $output);
    }
}

function tls_hosts_remove($marker) {
    tls_exec('sudo sed -i ' . escapeshellarg('/' . $marker . '/d') . ' /etc/hosts');
    tls_exec("sudo sed -i '/idx-tls-test/d' /etc/hosts");
}

function tls_ensure_wordpress($wordpress) {
    $version_file = $wordpress . '/wp-includes/version.php';
    if (is_file($version_file) && strpos(file_get_contents($version_file), "\$wp_version = '4.9.2';") !== false) {
        return;
    }
    $tar = '/tmp/wordpress-4.9.2.tar.gz';
    $expected = '1f6e9d16cb6b3cd77b754ad806ee67cd4b58a4c15b3a7ddf30b4237e359a437b';
    if (!is_file($tar) || hash_file('sha256', $tar) !== $expected) {
        $partial = $tar . '.partial';
        list($code, $output) = tls_exec('curl -fsSL -o ' . escapeshellarg($partial) . ' https://wordpress.org/wordpress-4.9.2.tar.gz');
        if ($code !== 0) {
            tls_fail("Could not download WordPress 4.9.2\n" . $output);
        }
        if (hash_file('sha256', $partial) !== $expected) {
            tls_fail('WordPress 4.9.2 tarball hash did not match.');
        }
        rename($partial, $tar);
    }
    if (!is_dir(dirname($wordpress))) {
        mkdir(dirname($wordpress), 0755, true);
    }
    list($code, $output) = tls_exec('tar -xzf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg(dirname($wordpress)));
    if ($code !== 0 || !is_file($version_file)) {
        tls_fail("Could not extract WordPress 4.9.2\n" . $output);
    }
}

function tls_clear_dir($dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
        chmod($dir, 0777);
        return;
    }
    foreach (scandir($dir) as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_file($path)) {
            unlink($path);
        }
    }
}

function tls_start_server($runtime, $capture_dir) {
    $cert = $runtime . '/cert.pem';
    $key = $runtime . '/key.pem';
    $ready = $runtime . '/ready';
    if (is_file($ready)) {
        unlink($ready);
    }
    list($code, $output) = tls_exec(
        'openssl req -x509 -newkey rsa:2048 -keyout ' . escapeshellarg($key)
        . ' -out ' . escapeshellarg($cert)
        . ' -days 1 -nodes -subj /CN=api.idxbroker.com'
        . ' -addext subjectAltName=DNS:api.idxbroker.com'
    );
    if ($code !== 0) {
        tls_fail("openssl failed\n" . $output);
    }
    $python = __DIR__ . '/untrusted_https_server.py';
    $command = 'sudo python3 ' . escapeshellarg($python) . ' '
        . escapeshellarg($cert) . ' ' . escapeshellarg($key) . ' '
        . escapeshellarg($capture_dir) . ' ' . escapeshellarg($ready) . ' 443';
    $spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
    $proc = proc_open($command, $spec, $pipes, $runtime);
    if (!is_resource($proc)) {
        tls_fail('Could not start the untrusted HTTPS peer.');
    }
    $deadline = time() + 15;
    while (time() < $deadline && !is_file($ready)) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $stderr = stream_get_contents($pipes[2]);
            tls_fail("Untrusted HTTPS peer exited early.\n" . $stderr);
        }
        usleep(100000);
    }
    if (!is_file($ready)) {
        tls_fail('Untrusted HTTPS peer did not bind port 443.');
    }
    return array($proc, $pipes, $ready);
}

function tls_stop_server($proc, $pipes, $ready) {
    if (is_file($ready)) {
        unlink($ready);
    }
    if (is_resource($proc)) {
        $deadline = time() + 5;
        do {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(100000);
        } while (time() < $deadline);
        $status = proc_get_status($proc);
        if ($status['running']) {
            proc_terminate($proc);
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($proc);
    }
}

function tls_run_case($case, $wordpress, $capture_dir, $runtime) {
    tls_clear_dir($capture_dir);
    $debug = $runtime . '/debug-' . $case . '.log';
    $throw = $runtime . '/throw-' . $case . '.log';
    $stderr_path = $runtime . '/stderr-' . $case . '.log';
    @unlink($debug);
    @unlink($throw);
    $cmd = 'WORDPRESS_SRC=' . escapeshellarg($wordpress)
        . ' IDX_TLS_DEBUG=' . escapeshellarg($debug)
        . ' IDX_TLS_THROW=' . escapeshellarg($throw)
        . ' php ' . escapeshellarg(__DIR__ . '/cases.php') . ' ' . escapeshellarg($case);
    $spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('file', $stderr_path, 'w'));
    $proc = proc_open($cmd, $spec, $pipes, $runtime);
    if (!is_resource($proc)) {
        return array(false, 'could not start case process', '', '');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $deadline = time() + 40;
    do {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            break;
        }
        usleep(50000);
    } while (time() < $deadline);
    $status = proc_get_status($proc);
    if ($status['running']) {
        proc_terminate($proc);
        proc_close($proc);
        return array(false, 'timed out', $stdout, file_get_contents($stderr_path));
    }
    proc_close($proc);
    $rows = array();
    if (is_file($debug)) {
        foreach (file($debug, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }
    }
    $received = '';
    foreach (scandir($capture_dir) as $name) {
        if (substr($name, -5) === '.http') {
            $received .= file_get_contents($capture_dir . '/' . $name);
        }
    }
    $stderr = is_file($stderr_path) ? file_get_contents($stderr_path) : '';
    $thrown = is_file($throw) ? file_get_contents($throw) : '';
    return array($rows, $received, $stdout, $stderr, $thrown);
}

function tls_is_certificate_failure($error) {
    if (!is_string($error) || $error === '') {
        return false;
    }
    return (bool) preg_match('/self-signed certificate|SSL certificate problem|could not be verified|certificate verify failed|error 60/i', $error);
}

$reject_cases = array(
    'get_leads_rejects_untrusted_certificate',
    'widgetsrc_rejects_untrusted_certificate',
    'featured_listings_rejects_untrusted_certificate',
    'set_wrapper_post_rejects_untrusted_certificate',
    'clear_wrapper_cache_rejects_untrusted_certificate',
    'lead_add_rejects_untrusted_certificate',
    'lead_edit_rejects_untrusted_certificate',
    'lead_note_add_rejects_untrusted_certificate',
    'lead_note_edit_rejects_untrusted_certificate',
    'lead_property_add_rejects_untrusted_certificate',
    'lead_property_edit_rejects_untrusted_certificate',
    'lead_delete_rejects_untrusted_certificate',
    'lead_note_delete_rejects_untrusted_certificate',
    'lead_property_delete_rejects_untrusted_certificate',
    'lead_search_delete_rejects_untrusted_certificate',
    'search_add_rejects_untrusted_certificate',
    'lead_search_add_rejects_untrusted_certificate',
    'search_delete_rejects_untrusted_certificate',
    'cf7_put_lead_rejects_untrusted_certificate',
    'cf7_existing_lead_get_rejects_untrusted_certificate',
    'cf7_existing_lead_note_rejects_untrusted_certificate',
    'gf_put_lead_rejects_untrusted_certificate',
    'gf_existing_lead_get_rejects_untrusted_certificate',
    'gf_existing_lead_note_rejects_untrusted_certificate',
    'ninja_put_lead_rejects_untrusted_certificate',
    'ninja_existing_lead_get_rejects_untrusted_certificate',
    'ninja_existing_lead_note_rejects_untrusted_certificate',
);

if (!is_dir($runtime)) {
    mkdir($runtime, 0755, true);
}
tls_clear_dir($capture_dir);

register_shutdown_function(function () use ($marker, &$server_proc) {
    if (is_array($server_proc)) {
        tls_stop_server($server_proc[0], $server_proc[1], $server_proc[2]);
    }
    tls_hosts_remove($marker);
});

tls_ensure_wordpress($wordpress);
tls_hosts_remove($marker);
tls_hosts_add($marker);
$resolved = gethostbyname('api.idxbroker.com');
if ($resolved !== '127.0.0.1') {
    tls_fail('api.idxbroker.com resolved to ' . $resolved . ' instead of the local peer.');
}
$server_proc = tls_start_server($runtime, $capture_dir);

$failures = 0;

function tls_report($name, $ok, $detail) {
    global $failures;
    if ($ok) {
        echo "PASS {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL {$name}: {$detail}\n";
}

list($rows, $received, $stdout, $stderr, $thrown) = tls_run_case('direct_sslverify_false_delivers_key', $wordpress, $capture_dir, $runtime);
$oracle_deliver = ($rows && $rows[0]['error'] === null && strpos($received, $placeholder) !== false && strpos($received, 'accesskey:') !== false);
tls_report(
    'direct_sslverify_false_delivers_key',
    $oracle_deliver,
    'the harness did not accept an untrusted certificate. stderr=' . trim($stderr)
);
if (!$oracle_deliver) {
    tls_fail('Stopping because the untrusted peer cannot observe a request with certificate checks disabled.');
}

list($rows, $received, $stdout, $stderr, $thrown) = tls_run_case('direct_sslverify_true_rejects_untrusted_cert', $wordpress, $capture_dir, $runtime);
$oracle_reject = ($rows && tls_is_certificate_failure($rows[0]['error']) && strpos($received, $placeholder) === false);
tls_report(
    'direct_sslverify_true_rejects_untrusted_cert',
    $oracle_reject,
    'WordPress did not reject the untrusted certificate when sslverify is true. error='
        . (isset($rows[0]['error']) ? $rows[0]['error'] : 'no request')
        . ' stderr=' . trim($stderr)
);
if (!$oracle_reject) {
    tls_fail('Stopping because certificate verification is not observable.');
}

foreach ($reject_cases as $case) {
    list($rows, $received, $stdout, $stderr, $thrown) = tls_run_case($case, $wordpress, $capture_dir, $runtime);
    $detail = '';
    $ok = true;
    if (!$rows) {
        $ok = false;
        $detail = 'the product made no IDX request. stderr=' . trim($stderr) . ' thrown=' . trim($thrown);
    } else {
        foreach ($rows as $row) {
            if (!isset($row['url']) || strpos($row['url'], 'https://api.idxbroker.com/') !== 0) {
                $ok = false;
                $detail = 'request URL was ' . (isset($row['url']) ? $row['url'] : 'missing');
                break;
            }
            if (!tls_is_certificate_failure(isset($row['error']) ? $row['error'] : null)) {
                $ok = false;
                $detail = 'untrusted certificate was accepted'
                    . (isset($row['error']) && $row['error'] ? ' (' . $row['error'] . ')' : ' (HTTP ' . $row['code'] . ')')
                    . (strpos($received, $placeholder) !== false ? '; access key delivered' : '; access key not in the captured request');
                break;
            }
        }
        if ($ok && strpos($received, $placeholder) !== false) {
            $ok = false;
            $detail = 'the access key was delivered to the untrusted certificate';
        }
    }
    tls_report($case, $ok, $detail);
}

echo $failures === 0 ? "OK\n" : "FAILED {$failures}\n";
exit($failures === 0 ? 0 : 1);
