<?php
/**
 * One outbound IDX call per process. The parent asserts on the transport log
 * and on what the untrusted peer actually received.
 */

require_once __DIR__ . '/bootstrap.php';

$plugin_root = dirname(__DIR__, 2);

function idx_test_load_api() {
    global $plugin_root;
    require_once $plugin_root . '/idx/initiate-plugin.php';
    require_once $plugin_root . '/idx/idx-api.php';
}

function idx_test_api() {
    idx_test_load_api();
    return new IDX\Idx_Api();
}

function idx_test_nonce_request() {
    $_REQUEST['nonce'] = 'placeholder-valid-nonce';
    $_POST['nonce'] = 'placeholder-valid-nonce';
}

function idx_test_lead_management() {
    global $plugin_root;
    idx_test_load_api();
    require_once $plugin_root . '/idx/views/lead-management.php';
    return new IDX\Views\Lead_Management();
}

function idx_test_search_management() {
    global $plugin_root;
    idx_test_load_api();
    require_once $plugin_root . '/idx/views/search-management.php';
    return new IDX\Views\Search_Management();
}

function idx_test_search_post($extra) {
    idx_test_nonce_request();
    $_POST = array_merge(array(
        'nonce' => 'placeholder-valid-nonce',
        'pt' => '1',
        'ccz' => 'city',
        'lp' => '100000',
        'hp' => '200000',
        'bd' => '3',
        'ba' => '2',
        'sqft' => '1500',
        'acres' => '0',
        'add' => '0',
        'locations' => array('Portland'),
        'pageTitle' => 'Example Search',
        'linkTitle' => 'Example Search',
        'searchName' => 'Example Lead Search',
        'leadID' => '41',
        'ssid' => '9',
    ), $extra);
}

function idx_test_stub_lead_followups($also_stub_get) {
    add_filter('pre_http_request', function ($pre, $args, $url) use ($also_stub_get) {
        $method = isset($args['method']) ? $args['method'] : 'GET';
        $path = parse_url($url, PHP_URL_PATH);
        if ($method === 'PUT' && $path === '/leads/lead') {
            return array(
                'headers' => array(),
                'body' => '"Lead already exists."',
                'response' => array('code' => 200, 'message' => 'OK'),
                'cookies' => array(),
                'filename' => null,
            );
        }
        if ($also_stub_get && $method === 'GET' && $path === '/leads/lead') {
            return array(
                'headers' => array(),
                'body' => '[{"id":41,"email":"lead@example.test"}]',
                'response' => array('code' => 200, 'message' => 'OK'),
                'cookies' => array(),
                'filename' => null,
            );
        }
        return $pre;
    }, 10, 3);
}

function case_direct_sslverify_false_delivers_key() {
    wp_remote_get('https://api.idxbroker.com/clients/widgetsrc', array(
        'timeout' => 15,
        'sslverify' => false,
        'headers' => array('accesskey' => 'placeholder-access-key'),
    ));
}

function case_direct_sslverify_true_rejects_untrusted_cert() {
    wp_remote_get('https://api.idxbroker.com/clients/widgetsrc', array(
        'timeout' => 15,
        'sslverify' => true,
        'headers' => array('accesskey' => 'placeholder-access-key'),
    ));
}

function case_get_leads_rejects_untrusted_certificate() {
    idx_test_api()->get_leads();
}

function case_widgetsrc_rejects_untrusted_certificate() {
    idx_test_api()->idx_api_get_widgetsrc();
}

function case_featured_listings_rejects_untrusted_certificate() {
    idx_test_api()->get_featured_listings('featured');
}

function case_set_wrapper_post_rejects_untrusted_certificate() {
    idx_test_api()->set_wrapper('global', 'https://example.test/wrapper');
}

function case_clear_wrapper_cache_rejects_untrusted_certificate() {
    idx_test_api()->clear_wrapper_cache();
}

function case_lead_add_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['fields'] = array('firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'lead@example.test');
    idx_test_lead_management()->idx_lead_add();
}

function case_lead_edit_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['fields'] = array('firstName' => 'Ada');
    $_POST['leadID'] = '41';
    idx_test_lead_management()->idx_lead_edit();
}

function case_lead_note_add_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['note'] = array('note' => 'Called back');
    $_POST['id'] = '41';
    idx_test_lead_management()->idx_lead_note_add();
}

function case_lead_note_edit_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['note'] = array('note' => 'Updated');
    $_POST['id'] = '41';
    $_POST['noteid'] = '7';
    idx_test_lead_management()->idx_lead_note_edit();
}

function case_lead_property_add_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['id'] = '41';
    $_POST['property_name'] = 'Example';
    $_POST['updates'] = 'yes';
    $_POST['idxid'] = 'a001';
    $_POST['listingid'] = '100';
    idx_test_lead_management()->idx_lead_property_add();
}

function case_lead_property_edit_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['id'] = '41';
    $_POST['spid'] = '3';
    $_POST['name'] = 'Example';
    $_POST['updates'] = 'yes';
    $_POST['idxid'] = 'a001';
    $_POST['listingid'] = '100';
    idx_test_lead_management()->idx_lead_property_edit();
}

function case_lead_delete_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['id'] = '41';
    idx_test_lead_management()->idx_lead_delete();
}

function case_lead_note_delete_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['id'] = '41';
    $_POST['noteid'] = '7';
    idx_test_lead_management()->idx_lead_note_delete();
}

function case_lead_property_delete_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['id'] = '41';
    $_POST['spid'] = '3';
    idx_test_lead_management()->idx_lead_property_delete();
}

function case_lead_search_delete_rejects_untrusted_certificate() {
    idx_test_nonce_request();
    $_POST['id'] = '41';
    $_POST['ssid'] = '9';
    idx_test_lead_management()->idx_lead_search_delete();
}

function case_search_add_rejects_untrusted_certificate() {
    $search = idx_test_search_management();
    idx_test_search_post(array());
    $search->idx_search_add();
}

function case_lead_search_add_rejects_untrusted_certificate() {
    $search = idx_test_search_management();
    idx_test_search_post(array());
    $search->idx_lead_search_add();
}

function case_search_delete_rejects_untrusted_certificate() {
    $search = idx_test_search_management();
    idx_test_search_post(array());
    $search->idx_search_delete();
}

function idx_test_cf7_form() {
    if (!class_exists('WPCF7_Submission')) {
        class WPCF7_Submission {
            public static function get_instance() {
                return new self();
            }
            public function get_posted_data() {
                return array(
                    'first' => 'Ada',
                    'last' => 'Lovelace',
                    'email' => 'lead@example.test',
                );
            }
        }
    }
    global $plugin_root;
    require_once $plugin_root . '/idx/leads/class-contact-form-7.php';
    $GLOBALS['idx_test_options']['idx_lead_form_7'] = array(
        'enable_lead' => 1,
        'firstName' => 'first',
        'lastName' => 'last',
        'email' => 'email',
    );
    $form = new stdClass();
    $form->id = 7;
    return $form;
}

/**
 * wpcf7_before_send_mail is registered as array('IDX_Leads_CF7', 'idx_put_lead').
 * idx_put_lead() is an instance method (class-contact-form-7.php:232) and does
 * not use $this. PHP 7, which WordPress 4.9.2 runs, performs that callback.
 * PHP 8 refuses the static call before the request, so invoke the same method
 * on an instance that has not run the constructor (the constructor exits
 * unless Contact Form 7 is loaded).
 */
function idx_test_cf7_put($form) {
    $lead = (new ReflectionClass('IDX_Leads_CF7'))->newInstanceWithoutConstructor();
    $lead->idx_put_lead($form);
}

function case_cf7_put_lead_rejects_untrusted_certificate() {
    idx_test_cf7_put(idx_test_cf7_form());
}

function case_cf7_existing_lead_get_rejects_untrusted_certificate() {
    idx_test_stub_lead_followups(false);
    idx_test_cf7_put(idx_test_cf7_form());
}

function case_cf7_existing_lead_note_rejects_untrusted_certificate() {
    idx_test_stub_lead_followups(true);
    idx_test_cf7_put(idx_test_cf7_form());
}

function idx_test_gf_entry() {
    if (!class_exists('RGFormsModel')) {
        class RGFormsModel {
            public static function get_form_meta($form_id) {
                return array(
                    'fields' => array(
                        array(
                            'id' => '1',
                            'inputs' => array(
                                array('id' => '1.3'),
                                array('id' => '1.6'),
                            ),
                        ),
                        array('id' => '2'),
                    ),
                );
            }
        }
        class GFCommon {
            public static function get_label($field, $input_id = null) {
                if ($input_id === '1.3') {
                    return 'Name (First)';
                }
                if ($input_id === '1.6') {
                    return 'Name (Last)';
                }
                return 'Email';
            }
        }
        function rgar($array, $key) {
            return isset($array[$key]) ? $array[$key] : null;
        }
    }
    global $plugin_root;
    require_once $plugin_root . '/idx/leads/class-gravity-forms.php';
    $GLOBALS['idx_test_options']['idx_lead_form_7'] = array(
        'enable_lead' => 1,
    );
    return array(
        array(
            '1.3' => 'Ada',
            '1.6' => 'Lovelace',
            '2' => 'lead@example.test',
        ),
        array('id' => 7),
    );
}

function case_gf_put_lead_rejects_untrusted_certificate() {
    list($entry, $form) = idx_test_gf_entry();
    IDX_Leads_GF::idx_put_lead($entry, $form);
}

function case_gf_existing_lead_get_rejects_untrusted_certificate() {
    idx_test_stub_lead_followups(false);
    list($entry, $form) = idx_test_gf_entry();
    IDX_Leads_GF::idx_put_lead($entry, $form);
}

function case_gf_existing_lead_note_rejects_untrusted_certificate() {
    idx_test_stub_lead_followups(true);
    list($entry, $form) = idx_test_gf_entry();
    IDX_Leads_GF::idx_put_lead($entry, $form);
}

function idx_test_ninja() {
    if (!class_exists('NF_Abstracts_Action')) {
        class NF_Abstracts_Action {
            protected $_settings = array();
            public function __construct() {
            }
        }
    }
    global $plugin_root;
    require_once $plugin_root . '/idx/leads/class-ninja-forms.php';
    return new NF_Lead_Action();
}

function idx_test_ninja_data() {
    return array(
        'fields' => array(
            array('type' => 'firstname', 'value' => 'Ada', 'label' => 'First'),
            array('type' => 'lastname', 'value' => 'Lovelace', 'label' => 'Last'),
            array('type' => 'email', 'value' => 'lead@example.test', 'label' => 'Email'),
        ),
    );
}

function case_ninja_put_lead_rejects_untrusted_certificate() {
    idx_test_ninja()->process(array('category' => 'Buyer'), 7, idx_test_ninja_data());
}

function case_ninja_existing_lead_get_rejects_untrusted_certificate() {
    idx_test_stub_lead_followups(false);
    idx_test_ninja()->process(array('category' => 'Buyer'), 7, idx_test_ninja_data());
}

function case_ninja_existing_lead_note_rejects_untrusted_certificate() {
    idx_test_stub_lead_followups(true);
    idx_test_ninja()->process(array('category' => 'Buyer'), 7, idx_test_ninja_data());
}

$case = $argv[1];
$fn = 'case_' . $case;
if (!function_exists($fn)) {
    fwrite(STDERR, "Unknown case {$case}\n");
    exit(2);
}
try {
    $fn();
} catch (Throwable $e) {
    $throw_file = getenv('IDX_TLS_THROW');
    if ($throw_file) {
        file_put_contents($throw_file, get_class($e) . ': ' . $e->getMessage());
    }
}
