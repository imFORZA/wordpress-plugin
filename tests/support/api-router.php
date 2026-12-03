<?php
/**
 * Local stand-in for the IDX Broker HTTP API.
 *
 * libcurl (the transport WordPress 4.9.2's wp_remote_get hands the URL to)
 * removes dot segments before the request is sent. This router records the
 * path that actually arrives and returns a distinct body for /leads/*, which
 * is the leads resource the plugin's own lead calls use.
 */
$uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
$path = parse_url($uri, PHP_URL_PATH);
if (!is_string($path) || $path === '') {
    $path = '/';
}
$log = getenv('IDX_TEST_API_LOG');
$record = array(
    'path' => $path,
    'query' => isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : '',
    'accesskey_header_present' => isset($_SERVER['HTTP_ACCESSKEY']) && $_SERVER['HTTP_ACCESSKEY'] !== '',
);
if (is_string($log) && $log !== '') {
    file_put_contents($log, json_encode($record) . "\n", FILE_APPEND);
}

header('Content-Type: application/json');

if (strpos($path, '/leads/') === 0) {
    echo json_encode(array(
        array(
            'id' => 'lead-1',
            'marker' => 'LEAD_SENTINEL_OMNIBAR',
        ),
    ));
    return;
}

if ($path === '/clients/systemlinks') {
    echo json_encode(array(
        array(
            'name' => 'Results',
            'url' => 'http://example.test/idx/results',
            'systemresults' => true,
        ),
    ));
    return;
}

if ($path === '/clients/accounttype') {
    echo json_encode(array('IDX Broker Platinum'));
    return;
}

if ($path === '/clients/apiversion') {
    echo json_encode(array('version' => '1.5.0'));
    return;
}

if ($path === '/clients/citieslistname' || $path === '/clients/countieslistname' || $path === '/clients/postalcodeslistname') {
    echo json_encode(array(
        array(
            'id' => 'combinedActiveMLS',
            'name' => 'Combined Active MLS',
        ),
    ));
    return;
}

if ($path === '/clients/cities/combinedActiveMLS') {
    echo json_encode(array(
        array(
            'id' => 'city-1',
            'name' => 'CITY_SENTINEL_OMNIBAR',
        ),
    ));
    return;
}

if ($path === '/clients/counties/combinedActiveMLS' || $path === '/clients/postalcodes/combinedActiveMLS') {
    echo json_encode(array(
        array(
            'id' => 'place-1',
            'name' => 'PLACE_SENTINEL_OMNIBAR',
        ),
    ));
    return;
}

echo '[]';
