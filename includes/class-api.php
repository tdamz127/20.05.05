<?php
if (!defined('ABSPATH')) exit;

class Bybit_Orders_API {
    private $api_base;
    private $api_base_chat;
    private $recv_window = 20000;
    private $proxy_host  = '82.24.73.237:6443';
    private $proxy_auth  = 'proxyadminz:ambition20';
    
    // --- CẤU HÌNH ---
    private $page_size   = 20;   
    private $max_pages   = 10;   
    private $sleep_us    = 5000; 
    
    public function __construct() {
        $this->api_base      = 'https://api.bybit.com';
        $this->api_base_chat = defined('BYBIT_P2P_CHAT_API_BASE') ? BYBIT_P2P_CHAT_API_BASE : $this->api_base;
    }

    // --- LOGGING ---
    private function log($msg, $data = null) {
        // Bật log để debug nếu cần thiết (xem trong wp-content/debug.log)
        // $log_line = "[BybitAPI] $msg";
        // if ($data !== null) $log_line .= " | Data: " . print_r($data, true);
        // error_log($log_line);
    }

    /* ================= helpers ================= */
    private function get_server_time_ms() {
        $resp = wp_remote_get($this->api_base . '/v5/market/time', ['timeout'=>10, 'sslverify'=>false]);
        $j = json_decode(wp_remote_retrieve_body($resp), true);
        if (isset($j['time'])) return intval($j['time']);
        if (isset($j['result']['timeSecond'])) return intval($j['result']['timeSecond'])*1000;
        return intval(round(microtime(true)*1000));
    }

    private function sign($ts, $payload_string, $api_key, $api_secret) {
        $plain = $ts . $api_key . $this->recv_window . $payload_string;
        return hash_hmac('sha256', $plain, $api_secret);
    }

    // Proxy CURL cho JSON (Giữ nguyên)
    private function curl_post_proxy($url, $body, $headers, $timeout=20) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROXY => $this->proxy_host,
            CURLOPT_PROXYUSERPWD => $this->proxy_auth,
            CURLOPT_PROXYTYPE => CURLPROXY_HTTP,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HEADER => true,
        ]);
        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        $info = curl_getinfo($ch);
        curl_close($ch);
        if ($err) return ['error'=>$err,'info'=>$info];
        $hs = $info['header_size'] ?? 0;
        return ['body'=>substr($resp,$hs), 'header'=>substr($resp,0,$hs), 'info'=>$info];
    }

    private function api_post_json($endpoint, $payload, $api_key, $api_secret, $base_override=null) {
        $base = $base_override ?: $this->api_base;
        $server_ts = $this->get_server_time_ms();
        $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
        
        $sign = $this->sign($server_ts, $jsonBody, $api_key, $api_secret);
        
        $headers = [
            'Content-Type: application/json',
            'X-BAPI-API-KEY: ' . $api_key,
            'X-BAPI-TIMESTAMP: ' . $server_ts,
            'X-BAPI-RECV-WINDOW: ' . $this->recv_window,
            'X-BAPI-SIGN: ' . $sign,
            'X-BAPI-SIGN-TYPE: 2',
        ];
        
        $res = $this->curl_post_proxy($base . $endpoint, $jsonBody, $headers);
        if (!empty($res['error'])) return ['error'=>'cURL: '.$res['error']];
        
        $body_raw = $res['body'] ?? '';
        $j = json_decode($body_raw, true);
        $rc = $j['ret_code'] ?? $j['retCode'] ?? -1;
        
        if ($rc !== 0) {
            $msg = $j['ret_msg'] ?? $j['retMsg'] ?? 'Unknown';
            return ['error'=>"API error ($rc): ".$msg, 'raw'=>$body_raw, 'rc'=>$rc];
        }
        return ['data'=>$j];
    }

    /* ================= orders ================= */
    public function fetch_orders_single_acc($api_key, $api_secret, $start_ms, $end_ms) {
        $all = [];
        $meta = ['pages'=>[], 'total_ms'=>0];
        $t_start = microtime(true);

        for ($page=1; $page <= $this->max_pages; $page++) {
            $server_ts = $this->get_server_time_ms();
            $payload = ["page"=>(string)$page, "size"=>(string)$this->page_size];
            $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
            $sign = $this->sign($server_ts, $jsonBody, $api_key, $api_secret);
            $headers = [
                'Content-Type: application/json',
                'X-BAPI-API-KEY: ' . $api_key,
                'X-BAPI-TIMESTAMP: ' . $server_ts,
                'X-BAPI-RECV-WINDOW: ' . $this->recv_window,
                'X-BAPI-SIGN: ' . $sign,
                'X-BAPI-SIGN-TYPE: 2',
            ];
            $res = $this->curl_post_proxy($this->api_base . '/v5/p2p/order/simplifyList', $jsonBody, $headers);
            if (!empty($res['error'])) return ['error'=>'cURL: '.$res['error']];
            $j = json_decode($res['body'] ?? '', true);
            $rc = $j['ret_code'] ?? $j['retCode'] ?? -1;
            if ($rc !== 0) return ['error'=>'API error: '.($j['ret_msg'] ?? $j['retMsg'] ?? 'Unknown')];
            $items = $j['result']['items'] ?? [];
            $all = array_merge($all, $items);
            
            $old_found = false;
            foreach ($items as $it) {
                $t = isset($it['createDate']) ? floatval($it['createDate']) : 0;
                if ($t < $start_ms) { $old_found = true; break; }
            }
            if ($old_found || count($items) < $this->page_size) break;
            usleep($this->sleep_us);
        }

        $filtered = array_values(array_filter($all, function($o) use($start_ms,$end_ms){
            $t = isset($o['createDate']) ? floatval($o['createDate']) : 0;
            return ($t >= $start_ms) && ($t <= ($end_ms+1000));
        }));
        $meta['total_ms'] = round((microtime(true) - $t_start) * 1000, 1);
        return ['data'=>$filtered, 'meta'=>$meta];
    }

    public function fetch_pending_orders_single_acc($api_key, $api_secret) {
        $meta = ['total_ms'=>0];
        $t_start = microtime(true);
        $server_ts = $this->get_server_time_ms();
        $lookback_ms = 180 * 24 * 3600 * 1000;
        $beginTime = (string)($server_ts - $lookback_ms);
        
        $payload = [
            "status" => null,
            "beginTime" => $beginTime, 
            "endTime" => null,         
            "tokenId" => null,
            "side" => null,
            "page" => 1,
            "size" => $this->page_size
        ];
        
        $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $sign = $this->sign($server_ts, $jsonBody, $api_key, $api_secret);
        
        $headers = [
            'Content-Type: application/json',
            'X-BAPI-API-KEY: ' . $api_key,
            'X-BAPI-TIMESTAMP: ' . $server_ts,
            'X-BAPI-RECV-WINDOW: ' . $this->recv_window,
            'X-BAPI-SIGN: ' . $sign,
            'X-BAPI-SIGN-TYPE: 2',
        ];
        $res = $this->curl_post_proxy($this->api_base . '/v5/p2p/order/pending/simplifyList', $jsonBody, $headers);
        if (!empty($res['error'])) return ['error'=>'cURL: '.$res['error']];
        $j = json_decode($res['body'] ?? '', true);
        $rc = $j['ret_code'] ?? $j['retCode'] ?? -1;
        if ($rc !== 0) return ['error'=>'API error: '.($j['ret_msg'] ?? $j['retMsg'] ?? 'Unknown')];
        $items = $j['result']['items'] ?? [];
        $meta['total_ms'] = round((microtime(true) - $t_start) * 1000, 1);
        return ['data'=>$items, 'meta'=>$meta];
    }

    public function fetch_chat_messages($api_key, $api_secret, $order_id, $page=1, $size=200) {
        $r = $this->api_post_json('/v5/p2p/order/message/listpage', [
            'orderId' => (string)$order_id,
            'currentPage' => (string)$page,
            'size' => (string)$size,
        ], $api_key, $api_secret, $this->api_base_chat);
        if (!empty($r['error'])) return $r;
        $list = $r['data']['result']['result'] ?? [];
        $norm = array_map(function($m){
            return [
                'id' => $m['id'] ?? '',
                'orderId' => $m['orderId'] ?? '',
                'message' => $m['message'] ?? '',
                'msgType' => intval($m['msgType'] ?? 0),
                'contentType' => $m['contentType'] ?? '',
                'nickName' => $m['nickName'] ?? '',
                'createDate' => isset($m['createDate']) ? $m['createDate'] : 0,
                'roleType' => $m['roleType'] ?? '',
                'fileName' => $m['fileName'] ?? '',
                'isRead' => intval($m['isRead'] ?? 0),
                'onlyForCustomer' => $m['onlyForCustomer'] ?? 0, // <--- THÊM DÒNG NÀY LÀ XONG
            ];
        }, $list);
        return ['data'=>$norm];
    }

    /**
     * [FIXED FINAL] UPLOAD FILE THỦ CÔNG
     * Thay vì dùng CURLFile (tự động), ta tự build body multipart để kiểm soát boundary.
     * Vì Server Bybit endpoint này yêu cầu ký cả body file.
     */
    public function upload_chat_file($api_key, $api_secret, $file) {
        if (empty($file) || empty($file['tmp_name'])) return ['error'=>'No file uploaded'];
        $server_ts = $this->get_server_time_ms();
        
        // 1. Đọc nội dung file binary
        $file_content = file_get_contents($file['tmp_name']);
        $file_name = $file['name'];
        $file_mime = $file['type'] ?: 'application/octet-stream';

        // 2. Tạo Boundary cố định
        // Dùng 1 chuỗi ngẫu nhiên nhưng ta biết trước
        $boundary = '--------------------------' . md5(time());
        
        // 3. Xây dựng Body Multipart thủ công (Đúng chuẩn RFC)
        // Lưu ý các dòng xuống dòng \r\n
        $body  = "--$boundary\r\n";
        $body .= "Content-Disposition: form-data; name=\"upload_file\"; filename=\"$file_name\"\r\n";
        $body .= "Content-Type: $file_mime\r\n\r\n";
        $body .= $file_content . "\r\n";
        $body .= "--$boundary--\r\n";

        // 4. Tạo chữ ký
        // MẤU CHỐT: Đưa cả cái $body ta vừa tạo vào chuỗi ký
        // Log lỗi của bạn cho thấy Bybit đang nối thẳng chuỗi body vào sau các tham số.
        $payload_for_signature = $body; 
        
        $sign = $this->sign($server_ts, $payload_for_signature, $api_key, $api_secret);
        
        // 5. Headers
        $headers = [
            'X-BAPI-API-KEY: ' . $api_key,
            'X-BAPI-TIMESTAMP: ' . $server_ts,
            'X-BAPI-RECV-WINDOW: ' . $this->recv_window,
            'X-BAPI-SIGN: ' . $sign,
            'X-BAPI-SIGN-TYPE: 2',
            // Set thủ công Content-Type kèm Boundary để khớp với Body ta tạo
            "Content-Type: multipart/form-data; boundary=$boundary", 
            "Content-Length: " . strlen($body)
        ];
        
        // 6. Gửi Request
        $ch = curl_init($this->api_base_chat . '/v5/p2p/oss/upload_file');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body, // Gửi string body (không phải array)
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROXY => $this->proxy_host,
            CURLOPT_PROXYUSERPWD => $this->proxy_auth,
            CURLOPT_PROXYTYPE => CURLPROXY_HTTP,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT => 60, // Upload file cần thời gian lâu hơn
            CURLOPT_HEADER => true,
        ]);

        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        $info = curl_getinfo($ch);
        curl_close($ch);
        
        if ($err) {
            $this->log("Upload Curl Error: $err");
            return ['error'=>'Upload Error: '.$err];
        }
        
        $hs = $info['header_size'] ?? 0;
        $body_raw = substr($resp, $hs);
        
        $j = json_decode($body_raw, true);
        $rc = $j['ret_code'] ?? $j['retCode'] ?? -1;
        
        if ($rc !== 0) {
            $msg = $j['ret_msg'] ?? $j['retMsg'] ?? 'Unknown';
            return ['error'=>"API error ($rc): ".$msg, 'raw'=>$body_raw, 'rc'=>$rc];
        }
        
        $result = $j['result'] ?? [];
        return ['data'=>[
            'url' => $result['url'] ?? '',
            'type' => strtolower($result['type'] ?? ''), 
            'fileName' => $file['name'] ?? ''
        ]];
    }

    public function send_chat_message($api_key, $api_secret, $order_id, $contentType, $message, $msgUuid, $fileName='') {
        $payload = [
            'message' => (string)$message,
            'contentType' => (string)$contentType,
            'orderId' => (string)$order_id,
            'msgUuid' => (string)$msgUuid,
        ];
        if ($fileName && $contentType !== 'str') {
            $payload['fileName'] = (string)$fileName;
        }
        
        $r = $this->api_post_json('/v5/p2p/order/message/send', $payload, $api_key, $api_secret, $this->api_base_chat);
        if (!empty($r['error'])) return $r;
        return ['data'=>true];
    }

    public function fetch_order_detail($api_key, $api_secret, $order_id) {
        $payload = ["orderId" => (string)$order_id];
        $r = $this->api_post_json('/v5/p2p/order/info', $payload, $api_key, $api_secret);
        if (!empty($r['error'])) return $r;
        return ['data' => $r['data']['result'] ?? []];
    }

    public function fetch_counterparty_info($api_key, $api_secret, $order_id, $uid) {
        $payload = [
            "originalUid" => (string)$uid,
            "orderId" => (string)$order_id
        ];
        $r = $this->api_post_json('/v5/p2p/user/order/personal/info', $payload, $api_key, $api_secret);
        if (!empty($r['error'])) return $r;
        return ['data' => $r['data']['result'] ?? []];
    }
}