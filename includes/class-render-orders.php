<?php
if (!defined('ABSPATH')) exit;

class Bybit_Orders_Render {
    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
        add_shortcode('bybit_orders_frontend', [__CLASS__, 'render_shortcode']);
    }

    public static function enqueue_assets() {
        wp_enqueue_script('jquery');
        $ver = time(); 
        wp_enqueue_style('bybit-orders-fe', BYBIT_ORDERS_FE_URL . 'assets/css/orders.css', [], $ver);
        wp_enqueue_script('bybit-orders-fe', BYBIT_ORDERS_FE_URL . 'assets/js/orders.js', ['jquery'], $ver, true);
        
        $settings = Bybit_Orders_Admin_Settings::get_settings();
        
        $default_days = [1, 7, 30, 90, 180];
        $days_options = isset($settings['days_options']) ? $settings['days_options'] : $default_days;
        
        if (!is_array($days_options) || empty($days_options)) {
            $days_options = $default_days;
        }

        $calc_max = max($days_options); 

        $country_map = Bybit_Orders_Admin_Settings::get_country_map();
        $payment_map = get_option('bybit_ads_payment_map', []); 

        // --- FETCH CẤU HÌNH TÍNH SCAM TỪ VPS ---
        $scam_settings = get_transient('nex_extension_settings');
        if ($scam_settings === false) {
            $api_url = 'http://139.180.209.124/api/extension_settings';
            $res = wp_remote_get($api_url, ['timeout' => 5, 'sslverify' => false]);
            if (!is_wp_error($res)) {
                $body = json_decode(wp_remote_retrieve_body($res), true);
                if (isset($body['status']) && $body['status'] === 'success') {
                    $scam_settings = $body['data'];
                    set_transient('nex_extension_settings', $scam_settings, MINUTE_IN_SECONDS * 15); // Cache 15 phút
                }
            }
        }
        
        // Mặc định an toàn nếu gọi API xịt
        if (!$scam_settings) {
            $scam_settings = [
                'scam_min_usdt' => 300, 
                'scam_history_usdt' => 150, 
                'scam_spike_percent' => 300, 
                'scam_spike_percent_tier2' => 1000,
                'scam_exempt_volume' => 50000, 
                'scam_exempt_avg' => 500, 
                'scam_exempt_z' => 500000
            ];
        }
        // ----------------------------------------

        wp_localize_script('bybit-orders-fe', 'BYBIT_ORDERS_FE', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'max_days' => $calc_max,
            'countries' => $country_map,
            'payment_map' => $payment_map,
            'scam_settings' => $scam_settings
        ]);
    }

    private static function format_seconds_to_label($seconds) {
        if ($seconds < 60) return "{$seconds} giây/lần";
        $mins = floor($seconds / 60); $secs = $seconds % 60;
        return "{$mins} phút" . ($secs > 0 ? " {$secs} giây" : "") . "/lần";
    }

    public static function render_shortcode() {
        if (!is_user_logged_in()) return '<p>Cần đăng nhập.</p>';
        
        $settings = Bybit_Orders_Admin_Settings::get_settings();
        
        $default_days = [1, 7, 30, 90, 180];
        $days_options = isset($settings['days_options']) ? $settings['days_options'] : $default_days;
        if (!is_array($days_options) || empty($days_options)) {
            $days_options = $default_days;
        }

        $default_refresh = [10, 30, 60, 120];
        $refresh_opts = isset($settings['auto_refresh_intervals']) ? $settings['auto_refresh_intervals'] : $default_refresh;
        if (!is_array($refresh_opts) || empty($refresh_opts)) {
            $refresh_opts = $default_refresh;
        }

        $max_days = max($days_options);

        $def_val = 30;
        $def_lbl = self::format_seconds_to_label($def_val);
        if (!in_array($def_val, $refresh_opts) && !empty($refresh_opts)) {
            $def_val = $refresh_opts[0];
            $def_lbl = self::format_seconds_to_label($def_val);
        }

        ob_start(); ?>
        <style>
            /* --- GENERAL & TOOLBAR --- */
            .p2p-toolbar { display: flex; align-items: flex-end; justify-content: space-between; margin-top: 15px; margin-bottom: 10px; width: 100%; flex-wrap: wrap; gap: 10px; }
            .p2p-tab-group { display: inline-flex; background-color: #f1f3f5; padding: 4px; border-radius: 8px; gap: 4px; margin-bottom: 2px; }
            .p2p-actions-group { display: flex; align-items: flex-end; gap: 10px; }
            
            .p2p-tab-btn { border: none; background: transparent; padding: 7px 16px; font-size: 13px; font-weight: 600; color: #666; cursor: pointer; transition: all 0.2s ease; outline: none; border-radius: 6px; }
            .p2p-tab-btn:hover { color: #333; }
            .p2p-tab-btn.active { background-color: #ffffff; color: #f7a600; box-shadow: 0 2px 6px rgba(0,0,0,0.08); }
            .p2p-tab-icon { margin-right: 6px; font-size: 1.1em; }

            .market-autorefresh-wrapper { position: relative; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; min-width: 160px; display: flex; flex-direction: column; gap: 4px; }
            .market-filter-label { font-size: 11px; font-weight: 600; color: #666; text-transform: uppercase; letter-spacing: 0.5px; }
            .market-autorefresh-trigger { display: flex; align-items: center; justify-content: space-between; height: 36px; padding: 0 10px; border: 1px solid #e0e0e0; border-radius: 6px; background: #fff; cursor: pointer; transition: all 0.2s ease; user-select: none; }
            .market-autorefresh-trigger:hover { border-color: #ffb11a; }
            .market-autorefresh-trigger.active { background-color: #fffbf0; border-color: #ffb11a; color: #f7a600; }
            .market-autorefresh-trigger.active .autorefresh-text { font-weight: 600; }
            .market-autorefresh-trigger.active .autorefresh-icon { color: #f7a600; }
            
            .autorefresh-text { flex: 1; margin: 0 5px; white-space: nowrap; }
            .autorefresh-icon { font-size: 14px; color: #999; }
            .autorefresh-caret { font-size: 10px; color: #999; }

            .market-autorefresh-dropdown { position: absolute; top: 100%; left: 0; width: 100%; background: #fff; border: 1px solid #e0e0e0; border-radius: 6px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); display: none; z-index: 100; margin-top: 4px; overflow: hidden; }
            .market-autorefresh-dropdown.show { display: block; }
            .autorefresh-option { padding: 8px 12px; font-size: 13px; color: #333; cursor: pointer; border-bottom: 1px solid #f5f5f5; }
            .autorefresh-option:last-child { border-bottom: none; }
            .autorefresh-option:hover { background-color: #f9f9f9; }
            .autorefresh-option.selected { background-color: #fffbf0; color: #f7a600; font-weight: 600; }

            #orders-btn-run { height: 36px; padding: 0 15px; font-size: 13px; margin: 0; border-radius: 6px; }
            .btn-order-id { display: inline-block; padding: 4px 12px; background-color: #e3f2fd; color: #1976d2; border-radius: 15px; font-weight: 600; font-size: 12px; cursor: pointer; transition: all 0.2s ease; }
            .btn-order-id:hover { background-color: #bbdefb; border-color: #1976d2; }

            /* --- MODAL --- */
            .chat-backdrop { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 9999; display: none; }
            .chat-modal { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); background: #fff; border-radius: 8px; box-shadow: 0 10px 30px rgba(0,0,0,0.2); overflow: hidden; }

            .chat-header { display: flex; align-items: center; justify-content: space-between; padding: 15px; border-bottom: 1px solid #eee; background-color: #fff; }
            .header-info-left { flex: 1; }
            .header-time-right { display: flex; align-items: center; gap: 20px; }
            .header-time-label { font-size: 13px; color: #888; } 

            .chat-bubble { font-size: 13px !important; }
            .chat-meta { font-size: 11px !important; }

            /* --- USER HEADER (COUNTERPARTY INFO) --- */
            .im-container-caption {
                padding: 12px 16px;
                border-bottom: 1px solid #eee;
                background-color: #fff;
                display: flex;
                align-items: center;
                gap: 12px;
                cursor: pointer;
                transition: background-color 0.2s;
            }
            .im-container-caption:hover { background-color: #f9f9f9; }
            
            .by-avatar { width: 40px; height: 40px; border-radius: 50%; background-color: #eef0f3; display: flex; align-items: center; justify-content: center; font-weight: 600; color: #333; font-size: 16px; }
            .im-info-col { display: flex; flex-direction: column; gap: 4px; }
            .im-nickname { font-weight: 600; font-size: 14px; color: #333; }
            .im-verified-row { display: flex; align-items: center; gap: 6px; font-size: 12px; color: #666; }
            .fiat-icon--verified { color: #f7a600; font-weight: bold; } 
            
            /* --- SLIDE-OVER USER DETAIL --- */
            .chat-col { position: relative; overflow: hidden; } 
            
            .user-detail-slide {
                position: absolute; top: 0; left: 0; width: 100%; height: 100%;
                background: #fff; z-index: 10;
                transform: translateX(100%); transition: transform 0.3s ease;
                display: flex; flex-direction: column;
            }
            .user-detail-slide.active { transform: translateX(0); }
            
            .slide-header { padding: 12px 15px; border-bottom: 1px solid #eee; display: flex; align-items: center; gap: 10px; background: #fdfdfd; }
            .slide-back-btn { border: none; background: transparent; font-size: 18px; cursor: pointer; color: #666; padding: 0 5px; }
            .slide-title { font-weight: 600; font-size: 14px; }
            .slide-body { padding: 20px; overflow-y: auto; flex: 1; }

            /* User Info Grid inside Slide */
            .user-info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
            .user-info-item { display: flex; flex-direction: column; border-bottom: 1px solid #f5f5f5; padding-bottom: 5px; }
            .ui-label { font-size: 12px; color: #888; margin-bottom: 2px; }
            .ui-val { font-size: 14px; font-weight: 500; color: #333; }

            /* --- ORDER DETAIL SECTIONS --- */
            .detail-section { margin-bottom: 20px; background: #fff; padding: 15px; border-radius: 8px; border: 1px solid #e0e0e0; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
            .detail-section h4 { margin: 0 0 15px 0; font-size: 16px; color: #f7a600; border-bottom: 2px solid #f7a600; display: inline-block; padding-bottom: 5px; text-transform: uppercase; letter-spacing: 0.5px; }
            .detail-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px 30px; }
            .detail-item { display: flex; flex-direction: column; border-bottom: 1px solid #f0f0f0; padding-bottom: 8px; }
            .detail-label { font-size: 13px; color: #777; margin-bottom: 4px; font-weight: 500; }
            .detail-val { font-size: 15px; font-weight: 600; color: #222; word-break: break-word; }
            .text-red { color: #d32f2f; }
            .text-green { color: #2e7d32; }
            .pm-item { background: #f9f9f9; padding: 10px; border-radius: 6px; border: 1px dashed #ddd; margin-bottom: 10px; }
        </style>
        
        <div class="p2p-wrap" id="bybit-orders-app" data-ajax-url="<?php echo esc_attr(admin_url('admin-ajax.php')); ?>">
            <h2 class="p2p-title">Bybit Orders</h2>
            
            <!-- Row 1 -->
            <div class="p2p-row" style="display: flex; align-items: center; flex-wrap: wrap; gap: 10px;">
                <label for="orders-group-select" style="margin-bottom: 0; font-weight: bold; font-size: 14px;">Nhóm tài khoản:</label>
                <div style="position: relative; display: inline-block;">
                    <select id="orders-group-select" class="p2p-select" disabled style="width: auto; min-width: 160px; margin-bottom: 0; cursor: pointer; padding-right: 30px;"><option value="">Đang tải nhóm...</option></select>
                    <span style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); pointer-events: none; font-size: 10px; color: #666;">▼</span>
                </div>
                <button class="p2p-btn small ghost btn-equal" type="button" id="orders-btn-refresh-list">Làm mới danh sách</button>
                <span style="font-size: 13px; color: #888; font-style: italic;">Danh sách nhóm/tài khoản được lưu sẵn. Nếu thấy chưa đúng, bấm “Làm mới danh sách”.</span>
            </div>
            <!-- Row 2 -->
            <div class="p2p-row" id="orders-acc-row">
                <div class="p2p-acc-bar" style="display: flex; align-items: center; gap: 10px;">
                    <span style="font-weight: bold; font-size: 14px;">Danh sách tài khoản:</span>
                    <button class="p2p-btn small ghost btn-equal" type="button" id="orders-btn-select-all">Chọn tất cả</button>
                    <button class="p2p-btn small ghost btn-equal" type="button" id="orders-btn-deselect-all">Bỏ chọn tất cả</button>
                </div>
                <div class="p2p-acc-list" id="orders-acc-list"><div class="muted" style="padding:10px;">Đang tải tài khoản...</div></div>
            </div>
            <!-- Row 3 -->
            <div class="p2p-row" style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <label for="orders-time-range-select" style="font-weight: bold; font-size: 14px; margin-bottom:0;">Khoảng thời gian:</label>
                <div style="position: relative; display: inline-block;">
                    <select id="orders-time-range-select" class="p2p-select" style="width: auto; min-width: 180px; margin-bottom: 0; cursor: pointer; padding-right: 30px;">
                        <?php foreach ($days_options as $day): ?>
                            <option value="<?php echo $day; ?>"><?php echo ($day == 1) ? "24h gần nhất" : "{$day} ngày gần nhất"; ?></option>
                        <?php endforeach; ?>
                        <option value="custom">Tùy chỉnh ngày...</option>
                    </select>
                    <span style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); pointer-events: none; font-size: 10px; color: #666;">▼</span>
                </div>
                <div id="orders-custom-date-wrap" style="display: none; align-items: center; gap: 5px;">
                    <span style="margin-left: 10px;">Từ:</span>
                    <input type="text" id="orders-date-start" class="p2p-input short" placeholder="dd/mm/yyyy" inputmode="numeric" style="width: 110px; text-align:center; margin-bottom: 0;">
                    <span>➝</span>
                    <input type="text" id="orders-date-end" class="p2p-input short" placeholder="dd/mm/yyyy" inputmode="numeric" style="width: 110px; text-align:center; margin-bottom: 0;">
                    <span style="font-size: 0.85em; color: #888;">(Max <?php echo $max_days; ?> ngày)</span>
                </div>
            </div>
            <!-- Toolbar -->
            <div class="p2p-toolbar">
                <div class="p2p-tab-group">
                    <button class="p2p-tab-btn active" data-tab="pending" type="button"><span class="p2p-tab-icon">⚡</span> Đơn đang xử lý</button>
                    <button class="p2p-tab-btn" data-tab="all" type="button"><span class="p2p-tab-icon">🕒</span> Tất cả các đơn</button>
                </div>
                <div class="p2p-actions-group">
                    <div class="market-autorefresh-wrapper">
                        <label class="market-filter-label">Tự động cập nhật</label>
                        <div style="position: relative; width: 100%;">
                            <div class="market-autorefresh-trigger active" id="orders-auto-trigger" data-current-val="<?php echo $def_val; ?>">
                                <span class="autorefresh-icon">↻</span>
                                <span class="autorefresh-text" id="orders-auto-text"><?php echo $def_lbl; ?></span>
                                <span class="autorefresh-caret">▼</span>
                            </div>
                            <div class="market-autorefresh-dropdown" id="orders-auto-menu">
                                <div class="autorefresh-option" data-val="0">Không tự động</div>
                                <?php foreach ($refresh_opts as $seconds): ?>
                                    <div class="autorefresh-option <?php echo ($seconds == $def_val) ? 'selected' : ''; ?>" data-val="<?php echo $seconds; ?>">
                                        <?php echo self::format_seconds_to_label($seconds); ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <button class="p2p-btn btn-equal" id="orders-btn-run" type="button">Cập nhật ngay</button>
                </div>
            </div>
            <div style="text-align: right; margin-top: -5px; margin-bottom: 10px;">
                <span id="orders-auto-status" style="font-size: 0.85em; font-style: italic; color: #777;"></span>
            </div>
            <div class="p2p-row" id="orders-progress-wrap" style="display:none;">
                <div class="muted">Tiến trình: <span id="orders-progress-text"></span></div>
                <div class="p2p-progress"><div class="p2p-progress-bar" id="orders-progress-bar"></div></div>
            </div>
            <div class="p2p-table-container"><div id="orders-result-area"></div></div>
            <div class="p2p-err" id="orders-error-area"></div>
        </div>

        <!-- Detail & Chat Modal (Split View) -->
        <div class="chat-backdrop" id="orders-chat-backdrop">
            <div class="chat-modal" style="max-width: 1350px; width: 95%; height: 85vh; display: flex; flex-direction: column;">
                
                <!-- Header -->
                <div class="chat-header">
                    <div class="header-info-left">
                        <strong id="orders-chat-title" style="font-size: 16px;">Chi tiết đơn hàng</strong>
                        <div class="muted" id="orders-chat-subtitle" style="font-size: 13px; color: #888;"></div>
                    </div>
                    <div class="header-time-right">
                        <div id="orders-header-time" class="header-time-label" style="display:none;"></div>
                        <button class="p2p-btn small ghost" id="orders-chat-close" type="button">Đóng</button>
                    </div>
                </div>

                <!-- Body -->
                <div class="chat-body-split" style="display: flex; flex: 1; overflow: hidden; border-bottom: 1px solid #eee;">
                    
                    <!-- LEFT: Order Info (60%) -->
                    <div class="order-info-col" style="flex: 3; border-right: 1px solid #eee; overflow-y: auto; padding: 20px; background: #fdfdfd;">
                        <div id="orders-detail-loading" class="muted">Đang tải thông tin...</div>
                        <div id="orders-detail-content" style="display:none;"></div>
                    </div>

                    <!-- RIGHT: Chat (40%) -->
                    <div class="chat-col" style="flex: 2; display: flex; flex-direction: column; background: #fff; position: relative;">
                        
                        <!-- User Header (Counterparty) -->
                        <div id="orders-user-header" class="im-container-caption" style="display:none;">
                            <!-- Content injected via JS -->
                        </div>

                        <!-- Chat Messages Area -->
                        <div class="chat-body" id="orders-chat-messages" style="flex: 1; padding: 15px; overflow-y: auto;"></div>
                        
                        <!-- Chat Footer [UPDATED] -->
                        <div class="chat-footer" style="flex-shrink: 0; padding: 10px; border-top: 1px solid #eee;">
                            <!-- Placeholder để JS inject code mới vào -->
                            <div class="muted" style="text-align:center;">Loading chat controls...</div>
                        </div>

                        <!-- User Detail Slide-over -->
                        <div id="orders-user-slide" class="user-detail-slide">
                            <div class="slide-header">
                                <button id="orders-user-back" class="slide-back-btn">←</button>
                                <span class="slide-title">Thông tin đối tác</span>
                            </div>
                            <div class="slide-body" id="orders-user-slide-content">
                                <div class="muted">Đang tải...</div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </div>
        <?php return ob_get_clean();
    }
}