<?php
namespace IDX\Widgets\Omnibar;

class Get_Locations
{
    const DEFAULT_LIST_ID = 'combinedActiveMLS';

    public function __construct()
    {
        $api = get_option('idx_broker_apikey');
        if (empty($api)) {
            return;
        } else {
            $this->idx_api = new \IDX\Idx_Api();
            if (isset($this->idx_api->idx_api_get_systemlinks()->errors)) {
                return;
            }
            $this->initiate_get_locations();
        }
    }

    public $idx_api;

    /**
     * Returns the list ids found in a citieslistname, countieslistname, or
     * postalcodeslistname API response, plus the default combined list.
     *
     * @param mixed $list_names
     * @return array
     */
    public static function list_ids($list_names)
    {
        $ids = array(self::DEFAULT_LIST_ID);
        if (!is_array($list_names)) {
            return $ids;
        }
        foreach ($list_names as $list) {
            $list = (array) $list;
            if (isset($list['id']) && is_scalar($list['id']) && self::is_safe_id((string) $list['id'])) {
                $ids[] = (string) $list['id'];
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Returns $list_id when it is one of the ids in $list_names, otherwise false.
     *
     * @param mixed $list_id
     * @param mixed $list_names
     * @return string|false
     */
    public static function known_list_id($list_id, $list_names)
    {
        if (!is_string($list_id) || $list_id === '') {
            return false;
        }
        return in_array($list_id, self::list_ids($list_names), true) ? $list_id : false;
    }

    /**
     * Returns the idxIDs of the approved MLSs on the account.
     *
     * @param mixed $approved_mls
     * @return array
     */
    public static function approved_idx_ids($approved_mls)
    {
        $ids = array();
        if (!is_array($approved_mls)) {
            return $ids;
        }
        foreach ($approved_mls as $mls) {
            $mls = (array) $mls;
            if (isset($mls['id']) && is_scalar($mls['id']) && self::is_safe_id((string) $mls['id'])) {
                $ids[] = (string) $mls['id'];
            }
        }
        return $ids;
    }

    /**
     * Keeps only custom fields whose idxID is an approved MLS and whose field
     * name and property type are plain identifiers. The idxID and field name
     * become API path/query parts and keys the front end evaluates as
     * JavaScript property names.
     *
     * @param mixed $fields
     * @param array $approved_idx_ids
     * @return array
     */
    public static function sanitize_custom_fields($fields, $approved_idx_ids)
    {
        $clean = array();
        if (!is_array($fields)) {
            return $clean;
        }
        foreach ($fields as $field) {
            if (!is_array($field) || !isset($field['idxID'], $field['value'], $field['mlsPtID'])) {
                continue;
            }
            $idxID = $field['idxID'];
            $value = $field['value'];
            $mlsPtID = $field['mlsPtID'];
            if (!is_scalar($idxID) || !is_scalar($value) || !is_scalar($mlsPtID)) {
                continue;
            }
            $idxID = (string) $idxID;
            $value = (string) $value;
            $mlsPtID = (string) $mlsPtID;
            if (!in_array($idxID, $approved_idx_ids, true)
                || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value)
                || !self::is_safe_id($mlsPtID)
            ) {
                continue;
            }
            $name = isset($field['name']) && is_scalar($field['name']) ? (string) $field['name'] : $value;
            $clean[] = array(
                'idxID' => $idxID,
                'value' => $value,
                'mlsPtID' => $mlsPtID,
                'name' => $name,
            );
        }
        return $clean;
    }

    public static function is_safe_id($id)
    {
        return is_string($id) && (bool) preg_match('/^[A-Za-z0-9_]+$/', $id);
    }

    /*
     * Custom Advanced Fields added via admin
     */
    //used in get_additional_fields function
    public function get_idxIDs($array)
    {
        $idxIDs = array();
        foreach ($array as $field) {
            $idxID = $field['idxID'];
            if (!in_array($idxID, $idxIDs)) {
                array_push($idxIDs, $idxID);
            }
        }
        return $idxIDs;
    }

    //used in get_additional_fields function
    public function fields_in_idxID($idxIDMatch, $fields)
    {
        $output = array();
        foreach ($fields as $field) {
            if ($idxIDMatch !== $field['idxID']) {
                continue;
            }
            $idxID = $field['idxID'];
            $name = $field['value'];
            $query = 'mlsPtID=' . rawurlencode($field['mlsPtID']) . '&name=' . rawurlencode($name);
            $values = $this->idx_api->idx_api('searchfieldvalues/' . $idxID . '?' . $query, $this->idx_api->idx_api_get_apiversion(), 'mls', array(), 86400);
            $output[] = array($name => $this->string_values($values));
        }
        return $output;
    }

    //used to retrieve all fields and create JSON objects by each idxID for each field
    public function get_additional_fields()
    {
        $fields = $this->custom_fields();
        if (empty($fields)) {
            return;
        }
        $idxIDs = $this->get_idxIDs($fields);
        $output = '';
        foreach ($idxIDs as $idxID) {
            $output .= ', ' . json_encode(array($idxID => $this->fields_in_idxID($idxID, $fields)));
        }
        return $output;
    }

    //for display on the front end.
    public function create_custom_fields_key()
    {
        $custom_fields_key = array();
        $fields = $this->custom_fields();
        if (empty($fields)) {
            return 'var customFieldsKey = {}; ';
        }
        foreach ($fields as $field) {
            $custom_fields_key[$field['value']] = $field['name'];
        }
        return 'var customFieldsKey = ' . json_encode($custom_fields_key) . '; ';
    }

    private $custom_fields;

    private function custom_fields()
    {
        if ($this->custom_fields === null) {
            $this->custom_fields = self::sanitize_custom_fields(
                get_option('idx_omnibar_custom_fields'),
                self::approved_idx_ids($this->idx_api->approved_mls())
            );
        }
        return $this->custom_fields;
    }

    public function get_cczs($city_lists = null, $county_lists = null, $zipcode_lists = null)
    {
        if ($city_lists === null) {
            $city_lists = $this->idx_api->city_list_names();
        }
        if ($county_lists === null) {
            $county_lists = $this->idx_api->county_list_names();
        }
        if ($zipcode_lists === null) {
            $zipcode_lists = $this->idx_api->postalcode_list_names();
        }
        $lists = array(
            'cities' => array('idx_omnibar_current_city_list', $city_lists),
            'counties' => array('idx_omnibar_current_county_list', $county_lists),
            'postalcodes' => array('idx_omnibar_current_zipcode_list', $zipcode_lists),
        );
        $locations = array();
        foreach ($lists as $endpoint => $list) {
            list($option, $list_names) = $list;
            $saved = get_option($option);
            //If none is set yet, use combinedActiveMLS
            if (empty($saved)) {
                update_option($option, self::DEFAULT_LIST_ID, false);
            }
            $list_id = self::known_list_id($saved, $list_names);
            if ($list_id === false) {
                $list_id = self::DEFAULT_LIST_ID;
            }
            $locations[$endpoint] = $this->location_entries($this->idx_api->idx_api($endpoint . '/' . $list_id));
        }
        //grab responses for CCZs and add JSON object container for front end JavaScript
        $cities = '"cities" : ' . json_encode($locations['cities']);
        $counties = ', "counties" : ' . json_encode($locations['counties']);
        $zipcodes = ', "zipcodes" : ' . json_encode($locations['postalcodes']);
        return $cities . $counties . $zipcodes;
    }

    /**
     * locationlist.js is publicly readable, so only the fields the omnibar
     * front end reads from a city, county, or postal code entry are kept.
     */
    private function location_entries($response)
    {
        $entries = array();
        if (!is_array($response)) {
            return $entries;
        }
        foreach ($response as $item) {
            $item = (array) $item;
            $entry = array();
            foreach (array('id', 'name', 'stateAbrv') as $key) {
                if (isset($item[$key]) && is_scalar($item[$key])) {
                    $entry[$key] = $item[$key];
                }
            }
            if (isset($entry['id'], $entry['name'])) {
                $entries[] = $entry;
            }
        }
        return $entries;
    }

    private function string_values($response)
    {
        $values = array();
        if (!is_array($response)) {
            return $values;
        }
        foreach ($response as $value) {
            if (is_string($value) || is_int($value) || is_float($value)) {
                $values[] = (string) $value;
            }
        }
        return $values;
    }

    private function initiate_get_locations()
    {
        $city_lists = $this->idx_api->city_list_names();
        $county_lists = $this->idx_api->county_list_names();
        $zipcode_lists = $this->idx_api->postalcode_list_names();

        $cczs = $this->get_cczs($city_lists, $county_lists, $zipcode_lists);

        //location lists together
        $locations = 'idxOmnibar( [{"core" : {' . $cczs . '} }' . $this->get_additional_fields() . ']);';

        $output = $this->create_custom_fields_key() . $locations;

        $system_links_call = $this->idx_api->idx_api_get_systemlinks();

        //test to confirm API call worked properly before updating JSON file etc.
        if (!empty($system_links_call) && empty($system_links_call->errors)) {
            $upload_dir = wp_upload_dir();
            $idx_dir_path = $upload_dir['basedir'] . '/idx_cache';
            if ( ! file_exists( $idx_dir_path ) ) {
                wp_mkdir_p( $idx_dir_path );
            }
            file_put_contents($idx_dir_path . '/locationlist.js', $output);

            //update database with new results url
            //get base Url for client's results page for use on omnibar.js front end
            update_option('idx_results_url', $this->idx_api->system_results_url(), false);
            //Update city lists
            update_option('idx_omnibar_city_lists', $city_lists, false);
            update_option('idx_omnibar_county_lists', $county_lists, false);
            update_option('idx_omnibar_zipcode_lists', $zipcode_lists, false);

            //If invalid API key, display error
        } else {
            echo "<div class='error'><p>Invalid API Key. Please enter a valid API key in the IDX Broker Plugin Settings.</p></div>";
        }
    }

}
