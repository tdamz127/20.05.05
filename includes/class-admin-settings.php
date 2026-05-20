<?php
if (!defined('ABSPATH')) exit;

class Bybit_Orders_Admin_Settings {
    private static $option_key = 'bybit_orders_settings';
    private static $country_map_key = 'bybit_orders_country_map';

    public static function init() {
        // [QUAN TRỌNG] Tăng priority lên 99 để đảm bảo menu cha 'bybit-tools' đã được plugin khác tạo trước đó.
        add_action('admin_menu', [__CLASS__, 'add_admin_menu'], 99);
        add_action('admin_init', [__CLASS__, 'register_settings']);
    }

    public static function add_admin_menu() {
        // Sử dụng add_submenu_page để đưa vào dưới menu cha 'bybit-tools'
        // Link sẽ trở thành: wp-admin/admin.php?page=bybit-orders-settings
        add_submenu_page(
            'bybit-tools',               // Slug của menu cha
            'Cấu hình Bybit Orders',     // Page title
            'Bybit Orders',              // Menu title
            'manage_options',            // Capability
            'bybit-orders-settings',     // Menu slug
            [__CLASS__, 'render_settings_page'] // Callback function
        );
    }

    public static function register_settings() {
        register_setting('bybit_orders_group', self::$option_key);
        register_setting('bybit_orders_group', self::$country_map_key);
    }

    public static function get_settings() {
        $defaults = [
            'days_options' => [1, 7, 30, 90, 180],
            'auto_refresh_intervals' => [10, 30, 60]
        ];
        $opts = get_option(self::$option_key, $defaults);
        return wp_parse_args($opts, $defaults);
    }

    public static function get_country_map() {
        $defaults = [
            'VNM' => 'Vietnam',
            'USA' => 'United States',
            'CHN' => 'China',
            'KOR' => 'South Korea',
            'RUS' => 'Russia',
            'MYS' => 'Malaysia',
            'IDN' => 'Indonesia',
            'THA' => 'Thailand',
            'PHL' => 'Philippines',
            'SGP' => 'Singapore',
            'KHM' => 'Cambodia',
            'IND' => 'India',
            'NGA' => 'Nigeria'
        ];
        $map = get_option(self::$country_map_key, $defaults);
        return is_array($map) ? $map : $defaults;
    }

    public static function render_settings_page() {
        // Xử lý Form Submit
        self::handle_post_actions();

        $settings = self::get_settings();
        $country_map = self::get_country_map();
        $active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'general';
        ?>
        <div class="wrap">
            <h1>Cấu hình Bybit Orders</h1>
            
            <h2 class="nav-tab-wrapper">
                <a href="?page=bybit-orders-settings&tab=general" class="nav-tab <?php echo $active_tab == 'general' ? 'nav-tab-active' : ''; ?>">Cấu hình chung</a>
                <a href="?page=bybit-orders-settings&tab=countries" class="nav-tab <?php echo $active_tab == 'countries' ? 'nav-tab-active' : ''; ?>">Danh sách Quốc gia</a>
            </h2>

            <?php if ($active_tab == 'general'): ?>
                <!-- TAB GENERAL -->
                <form method="post" action="options.php">
                    <?php settings_fields('bybit_orders_group'); ?>
                    <table class="form-table">
                        <tr>
                            <th scope="row">Các mốc thời gian (ngày)</th>
                            <td>
                                <?php 
                                    $days_val = isset($settings['days_options']) ? $settings['days_options'] : '';
                                    if (is_array($days_val)) {
                                        $days_val = implode(',', $days_val);
                                    }
                                ?>
                                <input type="text" name="<?php echo self::$option_key; ?>[days_options]" value="<?php echo esc_attr($days_val); ?>" class="regular-text">
                                <p class="description">Nhập các số cách nhau bởi dấu phẩy (VD: 1,7,30,90)</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Tùy chọn Auto Refresh (giây)</th>
                            <td>
                                <?php 
                                    $refresh_val = isset($settings['auto_refresh_intervals']) ? $settings['auto_refresh_intervals'] : '';
                                    if (is_array($refresh_val)) {
                                        $refresh_val = implode(',', $refresh_val);
                                    }
                                ?>
                                <input type="text" name="<?php echo self::$option_key; ?>[auto_refresh_intervals]" value="<?php echo esc_attr($refresh_val); ?>" class="regular-text">
                                <p class="description">VD: 10,30,60</p>
                            </td>
                        </tr>
                    </table>
                    <?php submit_button(); ?>
                </form>

            <?php elseif ($active_tab == 'countries'): ?>
                <!-- TAB COUNTRIES -->
                <div style="margin-top: 20px; display: flex; gap: 20px;">
                    
                    <!-- Cột trái: Form thêm & Upload -->
                    <div style="flex: 1; max-width: 400px;">
                        <!-- Box Thêm Thủ Công -->
                        <div class="card" style="padding: 10px; max-width: 100%;">
                            <h3>Thêm thủ công</h3>
                            <form method="post">
                                <input type="hidden" name="action_type" value="add_country">
                                <p>
                                    <label>Mã ISO (3 ký tự)</label><br>
                                    <input type="text" name="iso_code" required style="width:100%; text-transform:uppercase;" placeholder="VD: VNM">
                                </p>
                                <p>
                                    <label>Tên Quốc gia</label><br>
                                    <input type="text" name="country_name" required style="width:100%;" placeholder="VD: Việt Nam">
                                </p>
                                <button type="submit" class="button button-primary">Lưu</button>
                            </form>
                        </div>

                        <!-- Box Upload CSV -->
                        <div class="card" style="padding: 10px; max-width: 100%; margin-top: 20px;">
                            <h3>Upload file CSV</h3>
                            <p class="description">File CSV gồm 2 cột: Cột A là Mã ISO, Cột B là Tên quốc gia.</p>
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action_type" value="upload_csv">
                                <input type="file" name="csv_file" accept=".csv" required>
                                <br><br>
                                <button type="submit" class="button">Tải lên</button>
                            </form>
                        </div>
                    </div>

                    <!-- Cột phải: Danh sách -->
                    <div style="flex: 2;">
                        <form method="post" id="bulk-delete-form" onsubmit="return confirm('Bạn có chắc chắn muốn xóa các mục đã chọn?');">
                            <input type="hidden" name="action_type" value="delete_bulk_countries">
                            
                            <div class="tablenav top" style="margin-top: 0;">
                                <div class="alignleft actions bulkactions">
                                    <button type="submit" class="button button-secondary">Xóa các mục đã chọn</button>
                                </div>
                                <div class="alignleft actions">
                                    <span class="displaying-num" style="line-height: 30px; margin-left: 10px;">Tổng: <?php echo count($country_map); ?> mục</span>
                                </div>
                            </div>

                            <table class="wp-list-table widefat fixed striped">
                                <thead>
                                    <tr>
                                        <td id="cb" class="manage-column column-cb check-column">
                                            <input id="cb-select-all-1" type="checkbox">
                                        </td>
                                        <th style="width: 100px;">Mã ISO</th>
                                        <th>Tên Quốc gia</th>
                                        <th style="width: 80px;">Hành động</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($country_map)): ?>
                                        <tr><td colspan="4">Chưa có dữ liệu.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($country_map as $iso => $name): ?>
                                            <tr>
                                                <th scope="row" class="check-column">
                                                    <input type="checkbox" name="bulk_iso[]" value="<?php echo esc_attr($iso); ?>">
                                                </th>
                                                <td><strong><?php echo esc_html($iso); ?></strong></td>
                                                <td><?php echo esc_html($name); ?></td>
                                                <td>
                                                    <!-- Nút xóa lẻ dùng form ẩn (hoặc có thể dùng ajax nếu muốn, nhưng form submit cho đồng bộ với logic hiện tại) -->
                                                    <button type="submit" name="single_delete_iso" value="<?php echo esc_attr($iso); ?>" class="button button-small button-link-delete" onclick="this.form.action_type.value='delete_single'; return confirm('Xóa <?php echo $iso; ?>?');">Xóa</button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td class="manage-column column-cb check-column">
                                            <input id="cb-select-all-2" type="checkbox">
                                        </td>
                                        <th>Mã ISO</th>
                                        <th>Tên Quốc gia</th>
                                        <th>Hành động</th>
                                    </tr>
                                </tfoot>
                            </table>
                        </form>
                    </div>
                </div>

                <!-- JS nhỏ để xử lý Select All -->
                <script>
                    (function($){
                        $('#cb-select-all-1, #cb-select-all-2').on('click', function(){
                            var checked = $(this).prop('checked');
                            $('input[name="bulk_iso[]"]').prop('checked', checked);
                            $('#cb-select-all-1, #cb-select-all-2').prop('checked', checked);
                        });
                    })(jQuery);
                </script>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function handle_post_actions() {
        if (!isset($_POST['action_type']) || !current_user_can('manage_options')) return;

        $map = self::get_country_map();
        $changed = false;
        $message = '';

        // 1. Thêm thủ công
        if ($_POST['action_type'] === 'add_country') {
            $iso = strtoupper(sanitize_text_field($_POST['iso_code']));
            $name = sanitize_text_field($_POST['country_name']);
            if ($iso && $name) {
                $map[$iso] = $name;
                $changed = true;
                $message = 'Đã thêm quốc gia thành công.';
            }
        }
        
        // 2. Xóa lẻ (Single Delete)
        if ($_POST['action_type'] === 'delete_single') {
            $iso = strtoupper(sanitize_text_field($_POST['single_delete_iso']));
            if (isset($map[$iso])) {
                unset($map[$iso]);
                $changed = true;
                $message = "Đã xóa mã $iso.";
            }
        }

        // 3. Xóa nhiều (Bulk Delete)
        if ($_POST['action_type'] === 'delete_bulk_countries') {
            if (isset($_POST['bulk_iso']) && is_array($_POST['bulk_iso'])) {
                $count = 0;
                foreach ($_POST['bulk_iso'] as $iso_raw) {
                    $iso = strtoupper(sanitize_text_field($iso_raw));
                    if (isset($map[$iso])) {
                        unset($map[$iso]);
                        $count++;
                    }
                }
                if ($count > 0) {
                    $changed = true;
                    $message = "Đã xóa $count quốc gia đã chọn.";
                }
            }
        }

        // 4. Upload CSV
        if ($_POST['action_type'] === 'upload_csv') {
            if (!empty($_FILES['csv_file']['tmp_name'])) {
                $handle = fopen($_FILES['csv_file']['tmp_name'], "r");
                if ($handle !== FALSE) {
                    $imported = 0;
                    while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
                        if (count($data) >= 2) {
                            $iso = strtoupper(trim($data[0]));
                            $name = trim($data[1]);
                            // Validate cơ bản
                            if (strlen($iso) >= 2 && strlen($iso) <= 5 && $name) {
                                $map[$iso] = $name;
                                $imported++;
                            }
                        }
                    }
                    fclose($handle);
                    if ($imported > 0) {
                        $changed = true;
                        $message = "Đã nhập $imported quốc gia từ file CSV.";
                    }
                }
            }
        }

        if ($changed) {
            update_option(self::$country_map_key, $map);
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
        }
    }
}