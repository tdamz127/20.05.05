<?php
/*
Plugin Name: Bybit Orders Frontend
Description: Hỗ trợ tra cứu đơn hàng P2P Bybit (Isolated & Renamed)
Version: 10.02.04
Author: Tdamz
*/

if (!defined('ABSPATH')) exit;

define('BYBIT_ORDERS_FE_VERSION', '10.02.04');
define('BYBIT_ORDERS_FE_URL', plugin_dir_url(__FILE__));
define('BYBIT_ORDERS_FE_PATH', plugin_dir_path(__FILE__));

// URL Google Apps Script (Backend xử lý Google Sheet)
if (!defined('BYBIT_P2P_GAS_URL')) {
    define('BYBIT_P2P_GAS_URL', 'https://script.google.com/macros/s/AKfycbxEGL7rgE4cN0KWaUoCmY9lqN13Iy_Bh1ScWqv9BjnFwayp8FJkl3kJqnNAX4LWY7WYSA/exec');
}

require_once BYBIT_ORDERS_FE_PATH . 'includes/class-api.php';
require_once BYBIT_ORDERS_FE_PATH . 'includes/class-ajax-orders.php';
require_once BYBIT_ORDERS_FE_PATH . 'includes/class-render-orders.php';
require_once BYBIT_ORDERS_FE_PATH . 'includes/class-admin-settings.php'; // <--- THÊM DÒNG NÀY

add_action('plugins_loaded', function() {
    $api = new Bybit_Orders_API();
    new Bybit_Orders_Ajax($api);
    Bybit_Orders_Render::init();
    
    if (is_admin()) {
        Bybit_Orders_Admin_Settings::init(); // <--- THÊM DÒNG NÀY
    }
});