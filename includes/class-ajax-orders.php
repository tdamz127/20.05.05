<?php
if (!defined('ABSPATH')) exit;

class Bybit_Orders_Ajax {
    private $api;
    private $internal_uids = null; 

    public function __construct(Bybit_Orders_API $api) {
        $this->api = $api;

        add_action('wp_ajax_bybit_orders_list_groups',        [$this, 'list_groups']);
        add_action('wp_ajax_nopriv_bybit_orders_list_groups', [$this, 'list_groups']);

        add_action('wp_ajax_bybit_orders_list_accounts',        [$this, 'list_accounts']);
        add_action('wp_ajax_nopriv_bybit_orders_list_accounts', [$this, 'list_accounts']);

        add_action('wp_ajax_bybit_orders_fetch_orders',        [$this, 'account_orders']);
        add_action('wp_ajax_nopriv_bybit_orders_fetch_orders', [$this, 'account_orders']);

        add_action('wp_ajax_bybit_orders_get_messages',        [$this, 'order_messages']);
        add_action('wp_ajax_nopriv_bybit_orders_get_messages', [$this, 'order_messages']);

        add_action('wp_ajax_bybit_orders_send_message',        [$this, 'send_message']);
        add_action('wp_ajax_nopriv_bybit_orders_send_message', [$this, 'send_message']);

        add_action('wp_ajax_bybit_orders_upload_file',        [$this, 'upload_chat_file']);
        add_action('wp_ajax_nopriv_bybit_orders_upload_file', [$this, 'upload_chat_file']);

        add_action('wp_ajax_bybit_orders_get_detail',        [$this, 'get_order_detail']);
        add_action('wp_ajax_nopriv_bybit_orders_get_detail', [$this, 'get_order_detail']);

        add_action('wp_ajax_bybit_orders_get_counterparty',   [$this, 'get_counterparty_info']);
        add_action('wp_ajax_nopriv_bybit_orders_get_counterparty', [$this, 'get_counterparty_info']);

        add_action('wp_ajax_bybit_orders_mark_read',          [$this, 'mark_order_read']);
        add_action('wp_ajax_nopriv_bybit_orders_mark_read',   [$this, 'mark_order_read']);

        add_action('wp_ajax_bybit_orders_confirm_order',        [$this, 'confirm_order']);
        add_action('wp_ajax_nopriv_bybit_orders_confirm_order', [$this, 'confirm_order']);

        // Gọi Bybit API Mark as Paid
        add_action('wp_ajax_bybit_orders_mark_paid',        [$this, 'mark_order_paid']);
        add_action('wp_ajax_nopriv_bybit_orders_mark_paid', [$this, 'mark_order_paid']);

        // Gọi Backend Python API Hủy đơn
        add_action('wp_ajax_bybit_orders_cancel_order',        [$this, 'cancel_order']);
        add_action('wp_ajax_nopriv_bybit_orders_cancel_order', [$this, 'cancel_order']);

        // Gọi Backend Python API lấy Feedback xấu
        add_action('wp_ajax_bybit_orders_get_bad_feedbacks',        [$this, 'get_bad_feedbacks']);
        add_action('wp_ajax_nopriv_bybit_orders_get_bad_feedbacks', [$this, 'get_bad_feedbacks']);
    }

    private function fetch_sheet_list_raw($force_refresh = false) {
        $cache_key = 'bybit_orders_groups_v2'; 
        if ($force_refresh) { delete_transient($cache_key); }
        $cached = get_transient($cache_key); if ($cached !== false) return $cached;
        $url = add_query_arg(['action' => 'list_sheets'], BYBIT_P2P_GAS_URL);
        $res = wp_remote_get($url, ['timeout' => 20, 'sslverify' => false]);
        if (is_wp_error($res)) return ['error' => $res->get_error_message()];
        $code = wp_remote_retrieve_response_code($res);
        $body_raw = wp_remote_retrieve_body($res);
        $body = json_decode($body_raw, true);
        if ($code !== 200) return ['error' => "HTTP $code: ".$body_raw];
        if (!isset($body['sheets'])) return ['error' => 'Phản hồi không hợp lệ: '.$body_raw];
        $result = ['data' => array_map(fn($s)=>$s['name'], $body['sheets'])];
        set_transient($cache_key, $result, DAY_IN_SECONDS);
        return $result;
    }

    private function fetch_accounts_by_sheet_raw($sheet, $force_refresh = false) {
        $cache_key = 'bybit_orders_accs_v2_' . md5($sheet); 
        if ($force_refresh) { delete_transient($cache_key); }
        $cached = get_transient($cache_key); if ($cached !== false) return $cached;
        $url = add_query_arg(['sheet' => $sheet], BYBIT_P2P_GAS_URL);
        $res = wp_remote_get($url, ['timeout' => 30, 'sslverify' => false]);
        if (is_wp_error($res)) return ['error' => $res->get_error_message()];
        $code = wp_remote_retrieve_response_code($res);
        $body_raw = wp_remote_retrieve_body($res);
        $body = json_decode($body_raw, true);
        if ($code !== 200) return ['error' => "HTTP $code: ".$body_raw];
        if (!isset($body['data'])) return ['error' => 'Phản hồi không hợp lệ: '.$body_raw];
        $result = ['data' => $body['data']];
        set_transient($cache_key, $result, DAY_IN_SECONDS);
        return $result;
    }

    private function get_account_creds($group, $acc_idx) {
        $r = $this->fetch_accounts_by_sheet_raw($group, false);
        if (!empty($r['error'])) return $r;
        $accounts = array_values(array_filter($r['data'], function($a){
            return isset($a['platform']) && stripos($a['platform'], 'bybit')!==false
                   && !empty($a['api3']) && !empty($a['secret3']);
        }));
        if (!isset($accounts[$acc_idx])) return ['error'=>'Account không tồn tại'];
        $acc = $accounts[$acc_idx];
        return ['data'=>[
            'api_key' => trim($acc['api3']),
            'api_sec' => trim($acc['secret3']),
            'name' => $acc['name'] ?? ''
        ]];
    }

    private function fetch_assigned_orders() {
        // Luôn lấy LIVE từ API Bot, không dùng transient cache nữa.
        delete_transient('bybit_assigned_orders_live');

        // MẢNG CHỨA CÁC ĐỊA CHỈ BOT.
        // BẠN CÓ THỂ DỄ DÀNG COPY VÀ THÊM LINK BOT MỚI VÀO ĐÂY SAU NÀY
        $bot_urls = [
            'http://139.180.209.124:5005',
            'http://139.180.209.124:5007',
            'http://139.180.209.124:5008',
            // Thêm bot mới ở dưới đây, ví dụ:
            // 'http://139.180.209.124:5008',
        ];

        $mapped_data = [];

        foreach ($bot_urls as $base_url) {
            $url = $base_url . '/api/export_orders';
            $res = wp_remote_get($url, ['timeout' => 10, 'sslverify' => false]);

            if (!is_wp_error($res)) {
                $body_raw = wp_remote_retrieve_body($res);
                $body = json_decode($body_raw, true);

                if (isset($body['status']) && $body['status'] === 'success') {
                    if (!empty($body['data']) && is_array($body['data'])) {
                        foreach ($body['data'] as $item) {
                            $mapped_data[] = [
                                'order_id'       => $item['order_id'] ?? '',
                                'account_group'  => $item['owner_group'] ?? '',
                                'account_code'   => $item['owner_account'] ?? '',
                                'assigned_group' => $item['assigned_group'] ?? '',
                                'status'         => $item['status'] ?? 0,
                                'is_confirmed'   => !empty($item['is_confirmed']) ? 1 : 0,
                                'bot_source'     => $base_url // Lưu lại IP và Port của Bot này
                            ];
                        }
                    }
                }
            }
        }

        return $mapped_data;
    }

    private function get_account_creds_by_name($group, $account_code) {
        $r = $this->fetch_accounts_by_sheet_raw($group, false);
        if (!empty($r['error'])) return $r;
        $accounts = array_values(array_filter($r['data'], function($a) {
            return isset($a['platform']) && stripos($a['platform'], 'bybit')!==false
                   && !empty($a['api3']) && !empty($a['secret3']);
        }));
        foreach ($accounts as $acc) {
            if (trim($acc['name']) === trim($account_code)) {
                return ['data'=>[
                    'api_key' => trim($acc['api3']),
                    'api_sec' => trim($acc['secret3']),
                    'name' => $acc['name'] ?? ''
                ]];
            }
        }
        return ['error' => 'Không tìm thấy tài khoản '.$account_code.' trong nhóm '.$group];
    }

    private function resolve_credentials($group, $acc_idx, $order_id = null) {
        if ($acc_idx === 'assigned_orders' && $order_id) {
            $assigned = $this->fetch_assigned_orders();
            foreach ($assigned as $o) {
                if ($o['order_id'] === $order_id && $o['assigned_group'] === $group) {
                    return $this->get_account_creds_by_name($o['account_group'], $o['account_code']);
                }
            }
            return ['error' => 'Đơn gán không tồn tại hoặc đã bị hủy khỏi hệ thống Bot'];
        }
        return $this->get_account_creds($group, intval($acc_idx));
    }

    private function wp_check_order_scam($order_id) {
        $cache_key = 'bybit_scam_check_' . $order_id;
        $cached = get_transient($cache_key);
        if ($cached !== false) return $cached;

        $api_url = 'http://139.180.209.124/api/check_order_scam?order_id=' . urlencode($order_id);
        $response = wp_remote_get( $api_url, array( 'timeout' => 5, 'sslverify' => false ) );
        
        $result = ['is_scam' => false];
        if ( !is_wp_error( $response ) ) {
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( isset($body['is_scam']) && $body['is_scam'] === true ) {
                $result = [
                    'is_scam' => true,
                    'reason' => $body['reason'] ?? 'Cảnh báo lừa đảo'
                ];
            }
        }
        
        set_transient($cache_key, $result, 5 * MINUTE_IN_SECONDS);
        return $result;
    }

    private function get_bot_pending_stats() {
        $cache_key = 'bybit_bot_vol_spikes';
        $cached = get_transient($cache_key);
        if ($cached !== false) return $cached;

        $api_url = 'http://139.180.209.124/api/get_pending_orders?group=all';
        $response = wp_remote_get( $api_url, array( 'timeout' => 10, 'sslverify' => false ) );
        
        $map = [];
        if ( !is_wp_error( $response ) ) {
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( isset($body['status']) && $body['status'] === 'success' && !empty($body['data']['items']) ) {
                foreach ( $body['data']['items'] as $item ) {
                    $map[$item['id']] = [
                        'has_vol_spike' => isset($item['stats_warning']) ? $item['stats_warning'] : false,
                        'avg_history'   => isset($item['stats_avg_total']) ? $item['stats_avg_total'] : 0
                    ];
                }
                set_transient($cache_key, $map, 30);
            }
        }
        return $map;
    }

    private function load_internal_uids() {
        if ($this->internal_uids !== null) return $this->internal_uids;
        $this->internal_uids = [];
        $candidates = ['hr-2fa','HR-2FA','Hr-2fa','hr2fa','hr_2fa'];
        foreach ($candidates as $sheet) {
            $r = $this->fetch_accounts_by_sheet_raw($sheet, false);
            if (!empty($r['error'])) continue;
            foreach ($r['data'] as $row) {
                foreach (['uid','UID','Uid','userId','userid','M','m','col_m'] as $k) {
                    if (isset($row[$k]) && $row[$k] !== '') {
                        $val = trim((string)$row[$k]);
                        if ($val !== '') $this->internal_uids[] = $val;
                    }
                }
                if (is_array($row)) {
                    foreach ($row as $v) {
                        if (is_scalar($v)) {
                            $val = trim((string)$v);
                            if ($val !== '' && preg_match('/^\d+$/', $val)) {
                                $this->internal_uids[] = $val;
                            }
                        }
                    }
                }
            }
            if (!empty($this->internal_uids)) break;
        }
        $this->internal_uids = array_values(array_unique($this->internal_uids));
        return $this->internal_uids;
    }

    private function format_ts_ms($ms) {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $dt = DateTime::createFromFormat('U.u', sprintf('%.3f',$ms/1000), new DateTimeZone('UTC'));
        if (!$dt) return '';
        $dt->setTimezone($tz);
        return $dt->format('d/m/Y H:i');
    }
    
    private function get_read_state($order_id) {
        return get_transient('bybit_read_' . $order_id);
    }

    public function list_groups() {
        $force = isset($_POST['force_refresh']) && $_POST['force_refresh'] == '1';
        $r = $this->fetch_sheet_list_raw($force);
        if (!empty($r['error'])) wp_send_json_error($r['error'], 200);
        
        $target = array_values(array_filter($r['data'], function($n){
            $low = strtolower($n);
            return $low === 'usdt-vnd' || preg_match('/^bb\d+$/i', $low);
        }));

        if (function_exists('Tab_Access_Control_can_user')) {
            $user_id = get_current_user_id();
            $target = array_values(array_filter($target, function($group) use ($user_id) {
                return Tab_Access_Control_can_user($user_id, $group);
            }));
        }

        usort($target, function($a, $b) {
            $alo = strtolower($a); $blo = strtolower($b);
            if ($alo === 'usdt-vnd' && $blo !== 'usdt-vnd') return 1;
            if ($blo === 'usdt-vnd' && $alo !== 'usdt-vnd') return -1;
            return strnatcasecmp($a, $b);
        });
        wp_send_json_success($target, 200);
    }

    public function list_accounts() {
        $group = isset($_POST['group']) ? sanitize_text_field($_POST['group']) : '';
        $force = isset($_POST['force_refresh']) && $_POST['force_refresh'] == '1';
        $order_type = sanitize_text_field($_POST['order_type'] ?? 'pending');

        if (!$group) wp_send_json_error('Thiếu group', 200);
        
        if (function_exists('Tab_Access_Control_can_user')) {
            if (!Tab_Access_Control_can_user(get_current_user_id(), $group)) {
                wp_send_json_error('Bạn không có quyền truy cập nhóm này', 403);
                return;
            }
        }

        $r = $this->fetch_accounts_by_sheet_raw($group, $force);
        if (!empty($r['error'])) wp_send_json_error($r['error'], 200);

        $accounts = array_values(array_filter($r['data'], function($a){
            return isset($a['platform']) && stripos($a['platform'], 'bybit') !== false
                   && !empty($a['api3']) && !empty($a['secret3']);
        }));

        $list = [];
        foreach ($accounts as $i => $a) {
            $list[] = [
                'idx'  => $i,
                'name' => $a['name'] ?? ('acc_' . $i)
            ];
        }

        // Đã sửa: Lấy danh sách đơn được gán từ Bot ở CẢ 2 TAB
        $assigned_orders = $this->fetch_assigned_orders();
        $has_assigned = false;

        foreach ($assigned_orders as $o) {
            if (($o['assigned_group'] ?? '') === $group) {
                $has_assigned = true;
                break;
            }
        }

        if ($has_assigned) {
            $list[] = [
                'idx'  => 'assigned_orders',
                'name' => '📦 Đơn được gán (Từ Bot)'
            ];
        }

        wp_send_json_success(['accounts' => $list], 200);
    }


    public function account_orders() {
        if (session_id()) { session_write_close(); }
        $group = sanitize_text_field($_POST['group'] ?? '');
        $acc_idx = sanitize_text_field($_POST['acc_idx'] ?? ''); 
        $order_type = sanitize_text_field($_POST['order_type'] ?? 'all'); 
        if (!$group || $acc_idx === '') wp_send_json_error('Thiếu tham số', 200);

        if (function_exists('Tab_Access_Control_can_user')) {
            if (!Tab_Access_Control_can_user(get_current_user_id(), $group)) {
                wp_send_json_error('Bạn không có quyền truy cập nhóm này', 403);
                return;
            }
        }

        $items = [];
        $meta = [];
        $assigned_map = [];
        $debug_logs = []; // Khởi tạo mảng hứng log

        if ($acc_idx === 'assigned_orders') {
            $assigned = $this->fetch_assigned_orders();
            $my_assigned = array_filter($assigned, fn($o) => $o['assigned_group'] === $group);
            
            if (empty($my_assigned)) {
                $debug_logs[] = "Không có đơn nào được gán cho nhóm {$group} từ Bot.";
            }

            $acc_map = [];
            foreach($my_assigned as $o) {
                $acc_map[$o['account_group'] . '|' . $o['account_code']][] = $o['order_id'];
                $assigned_map[$o['order_id']] = [
                    'is_confirmed' => isset($o['is_confirmed']) ? intval($o['is_confirmed']) : 0
                ];
            }
            
            foreach($acc_map as $key => $order_ids) {
                list($real_group, $real_acc_code) = explode('|', $key);
                $debug_logs[] = "Đang kiểm tra tk {$real_acc_code} (nhóm {$real_group}) để tìm các đơn: " . implode(', ', $order_ids);
                
                $creds = $this->get_account_creds_by_name($real_group, $real_acc_code);
                
                if (empty($creds['error'])) {
                    if ($order_type === 'pending') {
                        $res = $this->api->fetch_pending_orders_single_acc($creds['data']['api_key'], $creds['data']['api_sec']);
                    } else {
                        $start_ms = intval($_POST['start_ms'] ?? 0);
                        $end_ms   = intval($_POST['end_ms'] ?? 0);
                        if (!$start_ms || !$end_ms) wp_send_json_error('Thiếu time range', 200);
                        $res = $this->api->fetch_orders_single_acc($creds['data']['api_key'], $creds['data']['api_sec'], $start_ms, $end_ms);
                    }

                    if (!empty($res['error'])) {
                        $debug_logs[] = ">> LỖI API BYBIT từ tk {$real_acc_code}: " . $res['error'];
                    } else if (isset($res['data'])) {
                        $found_ids = array_column($res['data'], 'id');
                        
                        // Xử lý các đơn API Bybit có trả về
                        foreach ($res['data'] as $it) {
                            if (in_array($it['id'], $order_ids)) {
                                $items[] = array_merge($it, [
                                    '_real_group' => $real_group,
                                    '_real_acc_name' => $real_acc_code
                                ]);
                            }
                        }
                    
                        // TÌM CÁC ĐƠN BỊ MISS VÀ GỌI API CHI TIẾT TỪNG ĐƠN ĐỂ BÙ VÀO
                        foreach ($order_ids as $oid) {
                            if (!in_array($oid, $found_ids)) {
                                $debug_logs[] = ">> API Bybit MISS đơn {$oid}. Tiến hành gọi fetch_order_detail để lấy trực tiếp...";
                                // Gọi API chi tiết 1 đơn hàng (thường không bị trễ)
                                $missing_res = $this->api->fetch_order_detail($creds['data']['api_key'], $creds['data']['api_sec'], $oid);
                                
                                if (!empty($missing_res['data']) && !empty($missing_res['data']['id'])) {
                                    $debug_logs[] = ">> Đã lấy bù thành công đơn {$oid} qua fetch_order_detail.";
                                    $items[] = array_merge($missing_res['data'], [
                                        '_real_group' => $real_group,
                                        '_real_acc_name' => $real_acc_code
                                    ]);
                                } else {
                                    $debug_logs[] = ">> Vẫn thất bại khi lấy chi tiết đơn {$oid}. Lỗi: " . ($missing_res['error'] ?? 'Không rõ');
                                }
                            }
                        }
                    }else {
                        $debug_logs[] = ">> Kết quả API Bybit trống (không có đơn nào) cho tk {$real_acc_code}";
                    }
                } else {
                    $debug_logs[] = ">> LỖI GOOGLE SHEET: " . $creds['error'] . " (Nhóm: {$real_group}, Tk: {$real_acc_code})";
                }
            }
            $creds = ['data' => ['name' => '📦 Đơn được gán']];
        } else {
            $creds = $this->get_account_creds($group, intval($acc_idx));
            if (!empty($creds['error'])) wp_send_json_error($creds['error'], 200);
            $api_key = $creds['data']['api_key'];
            $api_sec = $creds['data']['api_sec'];
            if ($order_type === 'pending') {
                $res = $this->api->fetch_pending_orders_single_acc($api_key, $api_sec);
            } else {
                $start_ms = intval($_POST['start_ms'] ?? 0);
                $end_ms   = intval($_POST['end_ms'] ?? 0);
                if (!$start_ms || !$end_ms) wp_send_json_error('Thiếu time range', 200);
                $res = $this->api->fetch_orders_single_acc($api_key, $api_sec, $start_ms, $end_ms);
            }
            if (!empty($res['error'])) wp_send_json_error($res['error'], 200);
            $items = $res['data'];
            $meta  = $res['meta'] ?? [];
        }

        // LỌC ĐƠN: Nếu đang ở tab Pending, loại bỏ các đơn đã Hủy (40) hoặc Hoàn thành (50, 60, 70)
        // (Vì lấy bù bằng fetch_order_detail có thể lọt cả các đơn đã xong vào tab Pending)
        if ($order_type === 'pending') {
            $items = array_filter($items, function($it) {
                $st = isset($it['status']) ? intval($it['status']) : 0;
                return !in_array($st, [40, 50, 60, 70]);
            });
            $items = array_values($items); // Reset index mảng
        }

        $internal_uids = $this->load_internal_uids();
        $bot_stats_map = $this->get_bot_pending_stats();
        
        $list = array_map(function($it) use ($acc_idx,$group,$creds,$internal_uids,$bot_stats_map,$assigned_map){
            $side = (isset($it['side']) && intval($it['side'])===0) ? 'Buy':'Sell';
            $timeStr = isset($it['createDate']) ? $this->format_ts_ms($it['createDate']) : '';
            $statusCode = isset($it['status']) ? intval($it['status']) : 0;
            $myName = (intval($it['side'])===0) ? ($it['buyerRealName'] ?? '') : ($it['sellerRealName'] ?? '');
            $partnerName = (intval($it['side'])===0) ? ($it['sellerRealName'] ?? '') : ($it['buyerRealName'] ?? '');
            $targetNickName = $it['targetNickName'] ?? ''; 
            $myUid = trim((string)($it['userId'] ?? ''));
            $partnerUid = trim((string)($it['targetUserId'] ?? ''));
            $isInternal = ($partnerUid !== '') && in_array($partnerUid, $internal_uids, true);
            
            $apiUnread = intval($it['selfUnreadMsgCount'] ?? 0);
            $orderId = $it['id'] ?? '';
            $dbReadCount = intval($this->get_read_state($orderId));
            $realUnread = ($apiUnread > $dbReadCount) ? $apiUnread : 0;

            $display_acc_name = ($acc_idx === 'assigned_orders' && isset($it['_real_acc_name'])) 
                  ? $it['_real_acc_name'] . " (Mượn từ: " . $it['_real_group'] . ")" 
                  : $creds['data']['name'];

            $has_vol_spike = false;
            $stats_avg = 0;
            if (isset($bot_stats_map[$orderId])) {
                $has_vol_spike = $bot_stats_map[$orderId]['has_vol_spike'];
                $stats_avg = $bot_stats_map[$orderId]['avg_history'];
            }

            $scam_info = ['is_scam' => false];
            if (in_array($statusCode, [5, 10, 20])) { 
                $scam_info = $this->wp_check_order_scam($orderId);
            }

            $is_assigned = ($acc_idx === 'assigned_orders');
            $is_confirmed = 0;
            if ($is_assigned && isset($assigned_map[$orderId])) {
                $is_confirmed = $assigned_map[$orderId]['is_confirmed'];
            }

            return [
                'side' => $side,
                'id'   => $orderId,
                'status' => $statusCode,
                'status_label' => $statusCode,
                'time' => $timeStr,
                'acc_idx' => $acc_idx,
                'acc_name' => $display_acc_name,
                'group' => $group,
                'my_name' => $myName,
                'my_uid'  => $myUid,
                'partner_uid' => $partnerUid,
                'partner_name'=> $partnerName,
                'target_nickname' => $targetNickName,
                'fiat_amount' => $it['amount'] ?? '',
                'crypto_amount'=> $it['notifyTokenQuantity'] ?? '',
                'price' => $it['price'] ?? '',
                'token_id' => $it['tokenId'] ?? '', 
                'currency_id'=> $it['currencyId'] ?? '',
                'trade_type' => $isInternal ? 'Nội bộ' : 'Thường',
                'is_internal'=> $isInternal,
                'selfUnreadMsgCount' => $realUnread, 
                'rawUnread' => $apiUnread,
                'unreadMsgCount' => $it['unreadMsgCount'] ?? '0',
                
                'has_vol_spike' => $has_vol_spike,
                'stats_avg'     => $stats_avg,
                'is_scam'       => $scam_info['is_scam'] ?? false,
                'scam_reason'   => $scam_info['reason'] ?? '',
                'is_assigned'   => $is_assigned,
                'is_confirmed'  => $is_confirmed
            ];
        }, $items);
        wp_send_json_success(['items'=>$list, 'meta'=>$meta, 'debug_logs'=>$debug_logs], 200);
    }

    public function order_messages() {
        if (session_id()) { session_write_close(); } 
        $group = sanitize_text_field($_POST['group'] ?? '');
        $acc_idx = sanitize_text_field($_POST['acc_idx'] ?? '');
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');
        if (!$group || $acc_idx === '' || !$order_id) wp_send_json_error('Thiếu tham số', 200);

        if (function_exists('Tab_Access_Control_can_user')) {
            if (!Tab_Access_Control_can_user(get_current_user_id(), $group)) {
                wp_send_json_error('Bạn không có quyền truy cập nhóm này', 403);
                return;
            }
        }

        $creds = $this->resolve_credentials($group, $acc_idx, $order_id);
        if (!empty($creds['error'])) wp_send_json_error($creds['error'], 200);
        $api_key = $creds['data']['api_key']; $api_sec = $creds['data']['api_sec'];
        $r = $this->api->fetch_chat_messages($api_key, $api_sec, $order_id, 1, 200);
        if (!empty($r['error'])) wp_send_json_error($r, 200);
        wp_send_json_success(['messages'=>$r['data']], 200);
    }

    public function send_message() {
        $group = sanitize_text_field($_POST['group'] ?? '');
        $acc_idx = sanitize_text_field($_POST['acc_idx'] ?? '');
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');
        
        $content = $_POST['message'] ?? ''; 
        $contentType = sanitize_text_field($_POST['contentType'] ?? 'str');
        $fileName = sanitize_text_field($_POST['fileName'] ?? '');
        $msgUuid = sanitize_text_field($_POST['uuid'] ?? $_POST['msgUuid'] ?? '');

        if (!$group || $acc_idx === '' || !$order_id || !$content || !$msgUuid) {
            wp_send_json_error('Thiếu tham số', 200);
        }

        if (function_exists('Tab_Access_Control_can_user')) {
            if (!Tab_Access_Control_can_user(get_current_user_id(), $group)) {
                wp_send_json_error('Bạn không có quyền truy cập nhóm này', 403);
                return;
            }
        }
        
        $creds = $this->resolve_credentials($group, $acc_idx, $order_id);
        if (!empty($creds['error'])) wp_send_json_error($creds['error'], 200);
        
        $api_key = $creds['data']['api_key']; 
        $api_sec = $creds['data']['api_sec'];
        
        $r = $this->api->send_chat_message($api_key, $api_sec, $order_id, $contentType, $content, $msgUuid, $fileName);
        
        if (!empty($r['error'])) wp_send_json_error($r, 200);
        wp_send_json_success(true, 200);
    }

    public function upload_chat_file() {
        $group = sanitize_text_field($_POST['group'] ?? '');
        $acc_idx = sanitize_text_field($_POST['acc_idx'] ?? '');
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');
        
        if (!$group || $acc_idx === '' || empty($_FILES['file'])) wp_send_json_error('Thiếu tham số hoặc file', 200);
        
        if (function_exists('Tab_Access_Control_can_user')) {
            if (!Tab_Access_Control_can_user(get_current_user_id(), $group)) {
                wp_send_json_error('Bạn không có quyền truy cập nhóm này', 403);
                return;
            }
        }

        $creds = $this->resolve_credentials($group, $acc_idx, $order_id);
        if (!empty($creds['error'])) wp_send_json_error($creds['error'], 200);
        
        $api_key = $creds['data']['api_key']; 
        $api_sec = $creds['data']['api_sec'];
        
        $r = $this->api->upload_chat_file($api_key, $api_sec, $_FILES['file']);
        
        if (!empty($r['error'])) wp_send_json_error($r, 200);
        wp_send_json_success($r['data'], 200);
    }

    public function get_order_detail() {
        if (session_id()) { session_write_close(); } 
        $group = sanitize_text_field($_POST['group'] ?? '');
        $acc_idx = sanitize_text_field($_POST['acc_idx'] ?? '');
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');
        if (!$group || $acc_idx === '' || !$order_id) wp_send_json_error('Thiếu tham số', 200);

        if (function_exists('Tab_Access_Control_can_user')) {
            if (!Tab_Access_Control_can_user(get_current_user_id(), $group)) {
                wp_send_json_error('Bạn không có quyền truy cập nhóm này', 403);
                return;
            }
        }

        $creds = $this->resolve_credentials($group, $acc_idx, $order_id);
        if (!empty($creds['error'])) wp_send_json_error($creds['error'], 200);
        $api_key = $creds['data']['api_key']; 
        $api_sec = $creds['data']['api_sec'];
        $res = $this->api->fetch_order_detail($api_key, $api_sec, $order_id);
        if (!empty($res['error'])) wp_send_json_error($res['error'], 200);
        
        $detail_data = $res['data'];

        $scam_info = $this->wp_check_order_scam($order_id);
        $detail_data['is_scam'] = $scam_info['is_scam'] ?? false;
        $detail_data['scam_reason'] = $scam_info['reason'] ?? '';

        $bot_stats_map = $this->get_bot_pending_stats();
        if (isset($bot_stats_map[$order_id])) {
            $detail_data['has_vol_spike'] = $bot_stats_map[$order_id]['has_vol_spike'];
            $detail_data['stats_avg'] = $bot_stats_map[$order_id]['avg_history'];
        } else {
            $detail_data['has_vol_spike'] = false;
            $detail_data['stats_avg'] = 0;
        }

        // Đọc trạng thái xem đơn này đã từng được bấm Xác nhận chưa
        $is_confirmed = get_transient('bybit_order_confirmed_' . $order_id) ? 1 : 0;
        
        $detail_data['is_confirmed'] = $is_confirmed;

        wp_send_json_success($detail_data, 200);
    }

    public function get_counterparty_info() {
        if (session_id()) { session_write_close(); } 
        $group = sanitize_text_field($_POST['group'] ?? '');
        $acc_idx = sanitize_text_field($_POST['acc_idx'] ?? '');
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');
        $uid = sanitize_text_field($_POST['uid'] ?? '');

        if (!$group || $acc_idx === '' || !$order_id || !$uid) wp_send_json_error('Thiếu tham số', 200);

        if (function_exists('Tab_Access_Control_can_user')) {
            if (!Tab_Access_Control_can_user(get_current_user_id(), $group)) {
                wp_send_json_error('Bạn không có quyền truy cập nhóm này', 403);
                return;
            }
        }

        $creds = $this->resolve_credentials($group, $acc_idx, $order_id);
        if (!empty($creds['error'])) wp_send_json_error($creds['error'], 200);
        $api_key = $creds['data']['api_key']; 
        $api_sec = $creds['data']['api_sec'];

        $res = $this->api->fetch_counterparty_info($api_key, $api_sec, $order_id, $uid);
        if (!empty($res['error'])) wp_send_json_error($res['error'], 200);
        wp_send_json_success($res['data'], 200);
    }

    public function mark_order_read() {
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');
        $count = intval($_POST['count'] ?? 0); 
        if (!$order_id) wp_send_json_error('Thiếu order_id', 200);
        set_transient('bybit_read_' . $order_id, $count, 30 * DAY_IN_SECONDS);
        wp_send_json_success(['status' => 'saved', 'count' => $count], 200);
    }

    public function confirm_order() {
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');
        $group    = sanitize_text_field($_POST['group'] ?? '');

        if (!$order_id) {
            wp_send_json_error('Thiếu order_id', 200);
        }
        if (!$group) {
            wp_send_json_error('Không tìm thấy thông tin nhóm (group)', 200);
        }

        // Tách lấy con số từ tên nhóm (Ví dụ: "bb10" -> 10, "bb5" -> 5)
        preg_match('/\d+/', $group, $matches);
        $group_num = !empty($matches[0]) ? intval($matches[0]) : 0;
        
        if ($group_num === 0) {
            wp_send_json_error('Tên nhóm không hợp lệ để trích xuất port: ' . $group, 200);
        }

        // Pad thành 2 chữ số (5 -> "05", 10 -> "10", 22 -> "22")
        $port_suffix = str_pad($group_num, 2, '0', STR_PAD_LEFT);
        
        // Tạo URL đích theo cấu trúc: http://139.180.209.124:51xx
        $target_bot = 'http://139.180.209.124:51' . $port_suffix;

        // Gọi API Webhook tới Bot
        $url = $target_bot . '/api/confirm_order';
        $body = json_encode([
            'order_id' => $order_id,
            'action'   => 'confirmed',
            'note'     => 'Đã xác nhận với khách'
        ]);
        
        $res = wp_remote_post($url, [
            'body' => $body,
            'headers' => ['Content-Type' => 'application/json'],
            'timeout' => 15,
            'sslverify' => false
        ]);

        if (is_wp_error($res)) {
            wp_send_json_error('Lỗi kết nối tới Bot: ' . $res->get_error_message(), 200);
        }

        $body_res = json_decode(wp_remote_retrieve_body($res), true);
        if (isset($body_res['status']) && $body_res['status'] === 'success') {
            // Lưu trạng thái đã xác nhận vào Cache của WordPress trong 30 ngày
            set_transient('bybit_order_confirmed_' . $order_id, 1, 30 * DAY_IN_SECONDS);
            wp_send_json_success($body_res, 200);
        } else {
            $msg = $body_res['message'] ?? 'Lỗi không xác định từ Bot API';
            wp_send_json_error($msg, 200);
        }
    }

    // --- HÀM MỚI: MARK ORDER AS PAID ---
    public function mark_order_paid() {
        $group = sanitize_text_field($_POST['group'] ?? '');
        $acc_idx = sanitize_text_field($_POST['acc_idx'] ?? '');
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');

        if (!$group || $acc_idx === '' || !$order_id) {
            wp_send_json_error('Thiếu tham số', 200);
        }

        if (function_exists('Tab_Access_Control_can_user')) {
            if (!Tab_Access_Control_can_user(get_current_user_id(), $group)) {
                wp_send_json_error('Bạn không có quyền truy cập nhóm này', 403);
                return;
            }
        }

        $creds = $this->resolve_credentials($group, $acc_idx, $order_id);
        if (!empty($creds['error'])) wp_send_json_error($creds['error'], 200);

        $api_key = $creds['data']['api_key'];
        $api_sec = $creds['data']['api_sec'];

        $detail_res = $this->api->fetch_order_detail($api_key, $api_sec, $order_id);
        if (!empty($detail_res['error'])) wp_send_json_error($detail_res['error'], 200);

        $detail = $detail_res['data'];

        if (isset($detail['side']) && intval($detail['side']) !== 0) {
            wp_send_json_error('Chỉ có thể đánh dấu Đã thanh toán (Mark as Paid) cho đơn MUA (BUY).', 200);
        }

        $paymentType = '';
        $paymentId = '';

        if (!empty($detail['paymentTermList']) && is_array($detail['paymentTermList'])) {
            $pt = $detail['paymentTermList'][0]; 
            $paymentType = isset($pt['paymentType']) ? (string)$pt['paymentType'] : '';
            $paymentId = isset($pt['paymentId']) ? (string)$pt['paymentId'] : (isset($pt['id']) ? (string)$pt['id'] : '');
        }

        if (empty($paymentType)) {
            $paymentType = isset($detail['paymentType']) ? (string)$detail['paymentType'] : '14'; 
        }

        $timestamp = time() * 1000;
        $recv_window = 10000;
        
        $params = [
            'orderId' => $order_id,
            'paymentType' => $paymentType
        ];
        if (!empty($paymentId)) {
            $params['paymentId'] = $paymentId;
        }

        $payload = json_encode($params);
        $sign_str = $timestamp . $api_key . $recv_window . $payload;
        $signature = hash_hmac('sha256', $sign_str, $api_sec);

        $url = 'https://api.bybit.com/v5/p2p/order/pay';

        $args = [
            'body' => $payload,
            'headers' => [
                'X-BAPI-API-KEY' => $api_key,
                'X-BAPI-SIGN' => $signature,
                'X-BAPI-TIMESTAMP' => $timestamp,
                'X-BAPI-RECV-WINDOW' => $recv_window,
                'Content-Type' => 'application/json'
            ],
            'timeout' => 15,
            'sslverify' => false
        ];

        $res = wp_remote_post($url, $args);

        if (is_wp_error($res)) {
            wp_send_json_error($res->get_error_message(), 200);
        }

        $body = json_decode(wp_remote_retrieve_body($res), true);

        $ret_code = isset($body['ret_code']) ? intval($body['ret_code']) : (isset($body['retCode']) ? intval($body['retCode']) : -1);

        if ($ret_code === 0) {
            wp_send_json_success('Đã đánh dấu thanh toán thành công!', 200);
        } else {
            $msg = $body['ret_msg'] ?? ($body['retMsg'] ?? 'Lỗi Bybit API');
            wp_send_json_error("Bybit từ chối: " . $msg, 200);
        }
    }

    // --- HÀM MỚI: HỦY ĐƠN QUA PYTHON BACKEND ---
    public function cancel_order() {
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');
        $uid = sanitize_text_field($_POST['uid'] ?? '');

        if (!$order_id || !$uid) {
            wp_send_json_error('Thiếu order_id hoặc uid', 200);
        }

        $url = 'http://139.180.209.124:5004/api/cancel_order';
        $body = json_encode([
            'uid' => $uid,
            'order_id' => $order_id
        ]);
        
        $res = wp_remote_post($url, [
            'body' => $body,
            'headers' => ['Content-Type' => 'application/json'],
            'timeout' => 15,
            'sslverify' => false
        ]);

        if (is_wp_error($res)) {
            wp_send_json_error('Lỗi kết nối tới Server Python: ' . $res->get_error_message(), 200);
        }

        $body_res = json_decode(wp_remote_retrieve_body($res), true);
        
        if (isset($body_res['success']) && $body_res['success'] === true) {
            wp_send_json_success($body_res['msg'] ?? 'Hủy đơn thành công!', 200);
        } else {
            $msg = $body_res['error'] ?? 'Lỗi không xác định từ Backend Python';
            wp_send_json_error($msg, 200);
        }
    }

    // --- LẤY FEEDBACK XẤU QUA PYTHON BACKEND ---
    public function get_bad_feedbacks() {
        $owner_account_name = sanitize_text_field($_POST['owner_account_name'] ?? '');
        $partner_uid = sanitize_text_field($_POST['partner_uid'] ?? '');
        $order_id = sanitize_text_field($_POST['order_id'] ?? '');

        if (!$owner_account_name || !$partner_uid) {
            wp_send_json_error('Thiếu thông tin Acc chủ hoặc UID Khách', 200);
        }

        $url = 'http://139.180.209.124:5004/api/get_bad_feedbacks';
        $body = json_encode([
            'owner_account_name' => $owner_account_name,
            'partner_uid' => $partner_uid,
            'order_id' => $order_id
        ]);
        
        $res = wp_remote_post($url, [
            'body' => $body,
            'headers' => ['Content-Type' => 'application/json'],
            'timeout' => 20,
            'sslverify' => false
        ]);

        if (is_wp_error($res)) {
            wp_send_json_error('Lỗi kết nối tới Server Python: ' . $res->get_error_message(), 200);
        }

        $body_res = json_decode(wp_remote_retrieve_body($res), true);
        
        if (isset($body_res['success']) && $body_res['success'] === true) {
            wp_send_json_success(['feedbacks' => $body_res['feedbacks'] ?? []], 200);
        } else {
            $msg = $body_res['error'] ?? 'Lỗi không xác định từ hệ thống tra cứu Feedback';
            wp_send_json_error($msg, 200);
        }
    }
}