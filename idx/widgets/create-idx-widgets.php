<?php
namespace IDX\Widgets;

class Create_Idx_Widgets
{
    public function __construct()
    {
        $this->idx_api = new \IDX\Idx_Api();
        $this->create_widgets();
    }

    public $idx_api;

    public function create_widgets()
    {

        $widget_cache = $this->idx_api->get_transient('idx_widgetsrc_cache');
        $idx_widgets = ($widget_cache) ? $widget_cache : $this->idx_api->idx_api_get_widgetsrc();

        if (!is_array($idx_widgets)) {
            return;
        }

        $widgets = array();
        foreach ($idx_widgets as $widget) {
            if (!is_object($widget)) {
                continue;
            }

            // Each property is read once so that the validated value is the one used.
            $uid = isset($widget->uid) ? $widget->uid : null;
            if (is_int($uid)) {
                $uid = (string) $uid;
            }
            $name = isset($widget->name) ? $widget->name : '';
            $widget_url = self::sanitize_widget_url(isset($widget->url) ? $widget->url : null);

            if (!is_string($uid) || !preg_match('/^[0-9]+(-[0-9]+)*$/', $uid) || $widget_url === false) {
                continue;
            }

            $suffix = str_replace('-', '_', $uid);
            $widgets[] = array(
                'id' => 'idx' . $suffix, // ex: idx596_12345
                'title' => 'IDX ' . esc_html(is_scalar($name) ? (string) $name : ''),
                'url' => $widget_url,
                'class' => 'widget_' . $suffix, // ex: widget_596_12345
            );
        }

        if (empty($widgets)) {
            return;
        }

        add_action('widgets_init', function () use ($widgets) {
            foreach ($widgets as $widget) {
                Create_Idx_Widgets::register_idx_widget(
                    new Idx_Widget_Class($widget['id'], $widget['title'], $widget['url'], $widget['class'])
                );
            }
        });
    }

    /**
     * Registers a widget instance. WordPress accepts instances in register_widget() from 4.6;
     * older factories only accept class names, so the instance is added to the factory directly.
     *
     * @param \WP_Widget $widget
     */
    public static function register_idx_widget($widget)
    {
        global $wp_version, $wp_widget_factory;

        if (isset($wp_version) && version_compare($wp_version, '4.6', '<')) {
            $wp_widget_factory->widgets[$widget->widget_id] = $widget;
            return;
        }

        register_widget($widget);
    }

    /**
     * Validates a widget script URL returned by the IDX API.
     *
     * @param mixed $url
     * @return string|false protocol-relative URL for http URLs, the https URL unchanged, or false if not allowed
     */
    public static function sanitize_widget_url($url)
    {
        if (!is_string($url) || $url === '' || preg_match('#[^\x21-\x7e]|["\'<>\\\\`]#', $url)) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }

        if (isset($parts['scheme'])) {
            $scheme = strtolower($parts['scheme']);
            if ($scheme !== 'https' && $scheme !== 'http') {
                return false;
            }
        } elseif (strpos($url, '//') !== 0) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return preg_replace('#^http:#i', '', $url);
    }

    /**
     * Function to get the widget code by title
     *
     * @param string $title
     * @return html code for showing the widget
     */
    public static function get_widget_by_uid($uid)
    {
        $idx_api = new \IDX\Idx_Api;
        $idx_widgets = $idx_api->idx_api_get_widgetsrc();
        $idx_widget_code = null;

        if (is_array($idx_widgets) && $idx_widgets) {
            foreach ($idx_widgets as $widget) {
                if (is_object($widget) && isset($widget->uid) && strcmp($widget->uid, $uid) == 0) {
                    $idx_widget_link = self::sanitize_widget_url(isset($widget->url) ? $widget->url : null);
                    if ($idx_widget_link === false) {
                        return null;
                    }
                    $idx_widget_link = esc_url($idx_widget_link);

                    //only load leaflet scripts and styles for map search widget. WP takes care of duplicates automatically
                    if (strpos($idx_widget_link, 'mapwidgetjs.php')) {
                        wp_enqueue_script('custom-scriptLeaf', '//d1qfrurkpai25r.cloudfront.net/graphical/javascript/leaflet.js', __FILE__);
                        wp_enqueue_script('custom-scriptLeafDraw', '//d1qfrurkpai25r.cloudfront.net/graphical/frontend/javascript/maps/plugins/leaflet.draw.js', __FILE__);
                        wp_enqueue_script('custom-scriptMQ', '//www.mapquestapi.com/sdk/leaflet/v1.0/mq-map.js?key=Gmjtd%7Cluub2h0rn0%2Crx%3Do5-lz1nh', __FILE__);
                        wp_enqueue_style('cssLeaf', '//d1qfrurkpai25r.cloudfront.net/graphical/css/leaflet.css');
                        wp_enqueue_style('cssLeafLabel', '//d1qfrurkpai25r.cloudfront.net/graphical/css/leaflet.label.css');
                        $idx_widget_code = "<script src=\"{$idx_widget_link}\" defer></script>";
                    } else {
                        $idx_widget_code = "<script src=\"{$idx_widget_link}\"></script>";
                    }

                    return $idx_widget_code;
                }
            }
        } else {
            return $idx_widget_code;
        }
    }
}

