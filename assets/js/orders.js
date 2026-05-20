(function($){
    if (typeof $ === 'undefined') { console.error('[Bybit Orders] jQuery not loaded'); return; }

    const ajaxUrl = (window.BYBIT_ORDERS_FE && BYBIT_ORDERS_FE.ajax_url) ? BYBIT_ORDERS_FE.ajax_url : '';
    const maxDays = (window.BYBIT_ORDERS_FE && BYBIT_ORDERS_FE.max_days) ? parseInt(BYBIT_ORDERS_FE.max_days) : 30;
    
    const countryMap = (window.BYBIT_ORDERS_FE && BYBIT_ORDERS_FE.countries) ? BYBIT_ORDERS_FE.countries : {};
    const paymentMap = (window.BYBIT_ORDERS_FE && BYBIT_ORDERS_FE.payment_map) ? BYBIT_ORDERS_FE.payment_map : {};

    if (!ajaxUrl) { console.error('[Bybit Orders] ajaxUrl missing'); return; }

    console.log('[Bybit Orders] Script loaded. Max days:', maxDays);

    // --- CONFIG & STATE ---
    const poolSize = 6; 
    const accCache = {}; 
    const DEFAULT_AUTO_REFRESH_SEC = 30;
    const CHAT_POLLING_INTERVAL = 4000; 
    
    let autoTimer = null;
    let chatPollingTimer = null; 
    let lastCtx = null;
    let lastUpdatedText = '-';
    let currentTab = 'pending'; 
    let savedTimeVal = '1'; 
    
    let currentSearchId = 0; 
    let activeRequests = [];
    
    let detailCountdownInterval = null;

    let displayedMessageIds = new Set();

    const STORAGE_KEY = 'bybit_p2p_read_state_v1';
    let readStateCache = {}; 
    
    function loadReadState() {
        try {
            const raw = localStorage.getItem(STORAGE_KEY);
            if (raw) { readStateCache = JSON.parse(raw); }
        } catch (e) { readStateCache = {}; }
    }
    loadReadState();

    const chatState = { 
        orderId: '', 
        accIdx: '', 
        group: '', 
        myUid: '', // Lưu Owner UID ở đây
        targetRealName: '',
        targetUid: '',
        targetNickName: '', 
        selectedFile: null,
        currentOrderQty: 0
    };

    const STATUS_TXT = {5:'Chờ BC',10:'Chờ người mua',20:'Chờ nhả Coin',30:'Khiếu nại',40:'Hủy',50:'Hoàn thành',60:'TT Online',70:'TT Online lỗi',100:'Tranh chấp',90:'Chờ người bán hoàn tiền'};

    /* ================= TÍNH TOÁN VOLUME SPIKE ================= */
    function checkScamSpike(currentUsdtQty, partnerStats) {
        const config = (window.BYBIT_ORDERS_FE && BYBIT_ORDERS_FE.scam_settings) ? BYBIT_ORDERS_FE.scam_settings : {};
        const minUsdt = parseFloat(config.scam_min_usdt) || 300;
        const histUsdt = parseFloat(config.scam_history_usdt) || 150;
        const spikeTier1 = parseFloat(config.scam_spike_percent) || 300;
        const spikeTier2 = parseFloat(config.scam_spike_percent_tier2) || 1000;
        
        const exemptVol = parseFloat(config.scam_exempt_volume) || 50000;
        const exemptAvg = parseFloat(config.scam_exempt_avg) || 500;
        const exemptZ = parseFloat(config.scam_exempt_z) || 500000;

        const totalVol = parseFloat(partnerStats.totalTradeAmount) || 0;
        const totalCount = parseInt(partnerStats.totalFinishCount) || 0;
        const recentVol = parseFloat(partnerStats.recentTradeAmount) || 0;
        const recentCount = parseInt(partnerStats.recentFinishCount) || 0;

        const totalAvg = totalCount > 0 ? (totalVol / totalCount) : 0;
        const recentAvg = recentCount > 0 ? (recentVol / recentCount) : 0;
        const avgCombined = (totalAvg + recentAvg) / 2;
        const safeAvg = avgCombined > 0 ? avgCombined : 1;

        let result = { tier: 0, percent: 0, avg: Math.round(avgCombined), multiplier: 0, actual_avg: safeAvg };

        if (currentUsdtQty < minUsdt) return result;

        if (totalVol > exemptZ || (totalVol > exemptVol && totalAvg > exemptAvg)) {
            return result; 
        }

        if (totalAvg < histUsdt || recentAvg < histUsdt) {
            const actualPercent = (currentUsdtQty / safeAvg) * 100;
            
            if (actualPercent >= spikeTier2) {
                result.tier = 2; // Cấp 2
            } else if (actualPercent >= spikeTier1) {
                result.tier = 1; // Cấp 1
            }
            
            result.percent = Math.round(actualPercent);
            result.multiplier = (actualPercent / 100).toFixed(1);
        }
        return result;
    }

    /* ================= HELPERS ================= */
    function setSelectOptions($sel, options, placeholder){ $sel.empty(); if(placeholder) $sel.append('<option value="">'+placeholder+'</option>'); options.forEach(function(o){ $sel.append('<option value="'+o.val+'">'+o.lbl+'</option>'); }); }
    function setLoading(sel,on){$(sel).toggle(on);}
    function showError(msg){$('#orders-error-area').text(msg||'');}
    function showResult(html){$('#orders-result-area').html(html||'');}
    function normalizeErr(data,fallback){if(!data)return fallback;if(typeof data==='string')return data;try{return JSON.stringify(data);}catch(e){return fallback;}}
    function showAjaxError(xhr,fallback,setter){let msg=(fallback||'Lỗi mạng')+' (HTTP '+xhr.status+' '+xhr.statusText+')';if(xhr.responseText)msg+='\nBody: '+xhr.responseText;setter(msg);}
    function liveMaskDate(val){let d=(val||'').replace(/[^0-9]/g,'').slice(0,8);let o='';if(d.length>=1)o+=d.slice(0,2);if(d.length>=1)o=o.padEnd(2,'_');o+='/';if(d.length>=3)o+=d.slice(2,4);if(d.length>=3)o=o.padEnd(5,'_');o+='/';if(d.length>=5)o+=d.slice(4,8);return o;}
    function parseDateStr(s){ const p=s.split('/'); if(p.length!==3) return null; const d=parseInt(p[0],10), m=parseInt(p[1],10), y=parseInt(p[2],10); if(!d||!m||!y) return null; return new Date(y, m-1, d); }
    function uuidv4() { return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) { var r = Math.random() * 16 | 0, v = c == 'x' ? r : (r & 0x3 | 0x8); return v.toString(16); }); }
    function fixUrl(u){ if(!u)return''; const decoded=$('<textarea>').html(u).text(); if(/^https?:\/\//i.test(decoded))return decoded; if(decoded.startsWith('/fiat/'))return'https://api.bybit.com'+decoded; return decoded; }
    function trimZeros(val) { if (!val) return ''; return parseFloat(val).toString(); }
    
    function fmtMoney(val) { 
        if (!val) return '0'; 
        return parseFloat(val).toLocaleString('en-US', {maximumFractionDigits: 8}); 
    }
    
    function fmtNum(val) { if (!val && val !== 0) return '0'; return parseInt(val).toLocaleString('en-US'); }
    function calcDateBack(daysAgo) { if (!daysAgo) return '-'; const d = new Date(); d.setDate(d.getDate() - parseInt(daysAgo)); return d.toLocaleDateString('vi-VN'); }
    function fmtSimpleDate(ts) { if (!ts) return '-'; const d = new Date(parseInt(ts) * 1000); return d.toLocaleDateString('vi-VN'); }
    function fmtCountdown(seconds) { if (seconds <= 0) return '00:00'; const m = Math.floor(seconds / 60); const s = Math.floor(seconds % 60); return `${m.toString().padStart(2, '0')}:${s.toString().padStart(2, '0')}`; }

    function abortAllRequests() {
        if (activeRequests.length > 0) {
            activeRequests.forEach(function(xhr) { if (xhr && xhr.readyState !== 4) xhr.abort(); });
            activeRequests = [];
        }
    }

    function validateRange(){
        const selectedMode = $('#orders-time-range-select').val();
        const now = Date.now();
        const ONE_DAY_MS = 86400000;
        if (selectedMode === 'custom') {
            const sStr = $('#orders-date-start').val(); const eStr = $('#orders-date-end').val();
            const dStart = parseDateStr(sStr); const dEnd = parseDateStr(eStr);
            if (!dStart || !dEnd) return {ok:false, msg:'Vui lòng nhập ngày hợp lệ (dd/mm/yyyy)'};
            dEnd.setHours(23, 59, 59, 999);
            const startMs = dStart.getTime(); const endMs = dEnd.getTime();
            if (startMs > endMs) return {ok:false, msg:'Ngày bắt đầu phải nhỏ hơn ngày kết thúc'};
            if (endMs > now) return {ok:false, msg:'Không thể tra cứu tương lai'};
            const diffDays = (endMs - startMs) / ONE_DAY_MS;
            if (diffDays > maxDays + 1) return {ok:false, msg: `Khoảng thời gian không được vượt quá ${maxDays} ngày.`};
            return {ok:true, start: startMs, end: endMs};
        } else {
            const days = parseInt(selectedMode);
            if (isNaN(days) || days <= 0) return {ok:false, msg:'Mốc thời gian không hợp lệ'};
            return {ok:true, start: now - (days * ONE_DAY_MS), end: now};
        }
    }

    function setProgress(done,total){ const pct=total>0?Math.round(done/total*100):0; $('#orders-progress-bar').css('width',pct+'%'); $('#orders-progress-text').text(done+'/'+total+' ('+pct+'%)'); }
    
    async function runPool(tasks, limit, onProgress, searchId){
        let done=0,idx=0,active=0;const results=new Array(tasks.length);
        return new Promise(function(resolve){
            const next=function(){ 
                if (searchId !== currentSearchId) { resolve([]); return; }
                if(done===tasks.length){resolve(results);return;} 
                while(active<limit && idx<tasks.length){ 
                    if (searchId !== currentSearchId) { resolve([]); return; }
                    const i=idx++; active++; 
                    tasks[i]().then(function(res){
                        if (searchId !== currentSearchId) { return; }
                        results[i]=res; done++; active--; 
                        if(onProgress) onProgress(done,tasks.length); 
                        next();
                    }); 
                } 
            }; 
            next();
        });
    }

    const dom = { group: () => $('#orders-group-select').val(), accs:  () => { const arr=[]; $('#orders-acc-list input[type="checkbox"]:checked').each(function(){ arr.push($(this).val()); }); return arr; } };
    function accCacheClear(){for(const k in accCache)delete accCache[k];}
    function renderAccountListPlaceholder(text){ if ($('#orders-btn-run').length > 0) { $('#orders-acc-list').show().html('<div class="muted" style="padding:10px;">'+text+'</div>'); } }

    function updateDateUI() { 
        const val = $('#orders-time-range-select').val(); 
        if (val === 'custom') { 
            $('#orders-custom-date-wrap').css('display', 'flex'); 
        } else { 
            $('#orders-custom-date-wrap').hide(); 
            if (dom.group()) doSearch();
        } 
    }
    $('#orders-time-range-select').on('change', updateDateUI);

    function toggleControls(enable) {
        const $btn = $('#orders-btn-run');
        const $auto = $('#orders-auto-trigger');
        if (enable) {
            $btn.prop('disabled', false).removeClass('disabled');
            if (currentTab === 'pending') {
                $auto.removeClass('disabled').css({'opacity': '1', 'pointer-events': 'auto', 'background-color': '#fff'});
            }
        } else {
            $btn.prop('disabled', true).addClass('disabled');
            $auto.addClass('disabled').css({'opacity': '0.5', 'pointer-events': 'none', 'background-color': '#f0f0f0'});
        }
    }

    function handleAutoRefreshChange(val, label) {
        $('#orders-auto-text').text(label);
        $('#orders-auto-trigger').data('current-val', val);
        if (autoTimer) { clearInterval(autoTimer); autoTimer = null; }

        const seconds = parseInt(val);
        const $trigger = $('#orders-auto-trigger');
        const $status = $('#orders-auto-status');

        if (seconds > 0) {
            if (!lastCtx && window.isManualSelection) {
                 showError('Hãy Tra cứu một lần trước khi bật tự động.');
                 handleAutoRefreshChange(0, 'Không tự động');
                 $('.autorefresh-option').removeClass('selected');
                 $('.autorefresh-option[data-val="0"]').addClass('selected');
                 return;
            }
            $trigger.addClass('active');
            if (lastCtx && lastUpdatedText !== '-') {
                $status.text(`(Lần cuối: ${lastUpdatedText})`);
                const ms = seconds * 1000;
                autoTimer = setInterval(function() { doSearch(); }, ms);
            }
        } else {
            $trigger.removeClass('active');
        }
        window.isManualSelection = false;
    }

    function setAutoRefreshState(seconds) {
        let $opt = $(`.autorefresh-option[data-val="${seconds}"]`);
        let targetLabel = "Không tự động";
        let targetVal = 0;

        if ($opt.length > 0) {
            targetLabel = $opt.text(); targetVal = seconds;
            $('.autorefresh-option').removeClass('selected'); $opt.addClass('selected');
        } else if (seconds > 0) {
            const $first = $('.autorefresh-option').not('[data-val="0"]').first();
            if($first.length){
                targetLabel = $first.text(); targetVal = $first.data('val');
                $('.autorefresh-option').removeClass('selected'); $first.addClass('selected');
            }
        } else {
            $('.autorefresh-option').removeClass('selected'); $('.autorefresh-option[data-val="0"]').addClass('selected');
        }
        handleAutoRefreshChange(targetVal, targetLabel);
    }

    function initAutoRefresh() {
        const val = $('#orders-auto-trigger').data('current-val');
        const label = $('#orders-auto-text').text();
        handleAutoRefreshChange(val, label);
    }

    $('#orders-auto-trigger').on('click', function(e) { if($(this).hasClass('disabled')) return; e.stopPropagation(); $('#orders-auto-menu').toggleClass('show'); });
    $('.autorefresh-option').on('click', function(e) { e.stopPropagation(); window.isManualSelection = true; const val = $(this).data('val'); const label = $(this).text(); $('.autorefresh-option').removeClass('selected'); $(this).addClass('selected'); handleAutoRefreshChange(val, label); $('#orders-auto-menu').removeClass('show'); });
    $(document).on('click', function() { $('#orders-auto-menu').removeClass('show'); });

    $('.p2p-tab-btn').on('click', function(e) {
        const isTriggered = e.isTrigger;
        if ($(this).hasClass('active') && !isTriggered) return;

        $('.p2p-tab-btn').removeClass('active'); $(this).addClass('active');
        currentTab = $(this).data('tab');
        const $sel = $('#orders-time-range-select');
        const $autoTrigger = $('#orders-auto-trigger');

        if (currentTab === 'pending') {
            const currentVal = $sel.val();
            if (currentVal !== 'pending_90_fake') savedTimeVal = currentVal;
            $sel.find('option[value="pending_90_fake"]').remove();
            $sel.prepend('<option value="pending_90_fake">180 ngày gần nhất (Pending)</option>');
            $sel.val('pending_90_fake'); $sel.prop('disabled', true); $('#orders-custom-date-wrap').hide();

            if (dom.group()) {
                $autoTrigger.removeClass('disabled').css({'opacity': '1', 'pointer-events': 'auto', 'background-color': '#fff'});
                setAutoRefreshState(DEFAULT_AUTO_REFRESH_SEC);
            }
        } else {
            $sel.find('option[value="pending_90_fake"]').remove();
            if (savedTimeVal) $sel.val(savedTimeVal);
            $sel.prop('disabled', false); updateDateUI();

            $autoTrigger.addClass('disabled').css({'opacity': '0.5', 'pointer-events': 'none', 'background-color': '#f0f0f0'});
            setAutoRefreshState(0); 
        }
        
                if (dom.group()) {
            $('#orders-group-select').trigger('change', [{ force_refresh: true }]);
        }
    });

    $(document).on('click', '.btn-confirm-order', function(e) {
        e.stopPropagation();
        var orderId = $(this).data('order');
        var btn = $(this);
        
        btn.text('Đang xử lý...').prop('disabled', true).css('opacity', '0.7');
        
        $.post(ajaxUrl, {
            action: 'bybit_orders_confirm_order',
            order_id: orderId,
            group: dom.group() || (typeof lastCtx !== 'undefined' && lastCtx ? lastCtx.group : '')
        }, function(response) {
            if (response.success) {
                $('.btn-confirm-order[data-order="'+orderId+'"]').replaceWith(`<div style="color: #52c41a; font-weight: bold; font-size: 11px; margin-top: 4px; background: #f6ffed; border: 1px solid #b7eb8f; padding: 2px 6px; border-radius: 4px; display: inline-block;">✅ Đã xác nhận</div>`);
            } else {
                alert('Lỗi: ' + (response.data || 'Không xác định'));
                btn.text('✅ Xác nhận đơn').prop('disabled', false).css('opacity', '1');
            }
        }).fail(function() {
            alert('Lỗi kết nối mạng tới server!');
            btn.text('✅ Xác nhận đơn').prop('disabled', false).css('opacity', '1');
        });
    });

    $(document).on('click', '.btn-mark-paid', function(e) {
        e.stopPropagation();
        var orderId = $(this).data('order');
        var accIdx = $(this).data('acc');
        var btn = $(this);

        btn.text('Đang xử lý...').prop('disabled', true).css('opacity', '0.7');

        $.post(ajaxUrl, {
            action: 'bybit_orders_mark_paid',
            order_id: orderId,
            acc_idx: accIdx,
            group: dom.group() || (lastCtx ? lastCtx.group : '')
        }, function(response) {
            if (response.success) {
                alert('Thành công: ' + response.data);
                $('.btn-mark-paid[data-order="'+orderId+'"]').replaceWith(`<div style="color: #10b981; font-weight: bold; font-size: 11px; margin-top: 4px; display: inline-block;">✅ Đã thanh toán</div>`);
            } else {
                alert('Lỗi: ' + (response.data || 'Không xác định'));
                btn.text('💸 Đã thanh toán').prop('disabled', false).css('opacity', '1');
            }
        }).fail(function() {
            alert('Lỗi kết nối mạng tới server!');
            btn.text('💸 Đã thanh toán').prop('disabled', false).css('opacity', '1');
        });
    });

    $(document).on('click', '.btn-cancel-order', function(e) {
        e.stopPropagation();
        var orderId = $(this).data('order');
        var uid = $(this).data('uid');
        var btn = $(this);

        if (!confirm('Bạn có chắc chắn muốn HỦY đơn hàng ' + orderId + ' này không?\n(Hủy theo diện lỗi do người bán)')) {
            return;
        }

        btn.text('Đang hủy...').prop('disabled', true).css('opacity', '0.7');

        $.post(ajaxUrl, {
            action: 'bybit_orders_cancel_order',
            order_id: orderId,
            uid: uid
        }, function(response) {
            if (response.success) {
                alert('Thành công: ' + response.data);
                $('.btn-cancel-order[data-order="'+orderId+'"]').replaceWith(`<div style="color: #ef4444; font-weight: bold; font-size: 11px; margin-top: 4px; display: inline-block;">❌ Đã gửi lệnh hủy</div>`);
            } else {
                alert('Lỗi: ' + (response.data || 'Không xác định'));
                btn.text('❌ Hủy đơn').prop('disabled', false).css('opacity', '1');
            }
        }).fail(function() {
            alert('Lỗi kết nối mạng tới server WordPress!');
            btn.text('❌ Hủy đơn').prop('disabled', false).css('opacity', '1');
        });
    });

    /* ====================================================================================
       HÀM HIỂN THỊ BẢNG
       ==================================================================================== */
    function renderCombinedTable(list){
        if(!list||!list.length) return '<p>Không có đơn hàng.</p>';
        
        let html='<table class="p2p-table"><thead><tr><th>Nhóm</th><th>Acc</th><th>Kiểu</th><th>Thời gian tạo</th><th>Mã đơn</th><th>Trạng thái</th><th>Loại</th><th>Tiền tệ (Fiat)</th><th>Số Coin</th><th>Tỉ giá</th><th style="min-width: 180px;">Cảnh báo (SCAM/Vol)</th></tr></thead><tbody>';
        
        list.forEach(function(it){
            const pill = it.side==='Buy' ? '<span class="pill buy">Buy</span>' : '<span class="pill sell">Sell</span>';
            
            let statusRaw = STATUS_TXT[it.status] || ('Code '+(it.status || ''));
            let statusHtml = statusRaw;
            if (parseInt(it.status) === 50) statusHtml = '<span class="text-success">' + statusRaw + '</span>';
            else if (parseInt(it.status) === 40) statusHtml = '<span class="text-danger">' + statusRaw + '</span>';

            if (it.is_assigned) {
                if (it.is_confirmed) {
                    statusHtml += `<div style="color: #52c41a; font-weight: bold; font-size: 11px; margin-top: 4px; background: #f6ffed; border: 1px solid #b7eb8f; padding: 2px 6px; border-radius: 4px; display: inline-block;">✅ Đã xác nhận</div>`;
                } else {
                    statusHtml += `<div style="margin-top: 4px;"><button class="btn-confirm-order" data-order="${it.id}" style="background: #3b82f6; color: white; border: none; padding: 3px 8px; border-radius: 4px; font-size: 11px; cursor: pointer;">✅ Xác nhận đơn</button></div>`;
                }
            }

            if (it.side === 'Buy' && (parseInt(it.status) === 10 || parseInt(it.status) === 20)) {
                statusHtml += `<div style="margin-top: 4px; display: flex; gap: 5px; flex-wrap: wrap;">`;
                if (parseInt(it.status) === 10) statusHtml += `<button class="btn-mark-paid" data-order="${it.id}" data-acc="${it.acc_idx}" style="background: #10b981; color: white; border: none; padding: 3px 8px; border-radius: 4px; font-size: 11px; cursor: pointer;">💸 Đã TT</button>`;
                statusHtml += `<button class="btn-cancel-order" data-order="${it.id}" data-uid="${it.my_uid}" style="background: #ef4444; color: white; border: none; padding: 3px 8px; border-radius: 4px; font-size: 11px; cursor: pointer;">❌ Hủy đơn</button></div>`;
            }

            const safeNick = (it.target_nickname || '').replace(/"/g, '&quot;');
            const cryptoAmount = it.crypto_amount || 0;
            
            let alertColumnHtml = `
                <div class="row-async-alerts" 
                     data-nick="${safeNick}" 
                     data-order="${it.id}" 
                     data-acc="${it.acc_idx}" 
                     data-group="${it.group}"
                     data-qty="${cryptoAmount}"
                     style="display:flex; flex-direction:column; gap:4px;">
                     <div class="async-feedback"></div>
                     <div class="async-scam"></div>
                     <div class="async-spike"></div>
                </div>`;

            let amountColumn = fmtMoney(it.fiat_amount) + ' <small>'+ (it.currency_id||'') +'</small>';
            let rowClass = (it.trade_type === 'Nội bộ' || it.trade_type === 'Internal') ? 'row-internal' : '';

            let unreadHtml = '';
            const selfUnread = parseInt(it.selfUnreadMsgCount || 0);
            if (selfUnread > 0) unreadHtml += `<span style="color:red; font-weight:bold; margin-left:5px;">(${selfUnread})</span>`;

            const orderIdBtn = `<span class="btn-order-id" data-order="${it.id}" data-acc="${it.acc_idx}" data-myuid="${it.my_uid||''}" data-target-nick="${it.target_nickname||''}" data-unread="${it.rawUnread || selfUnread}" data-qty="${it.crypto_amount}">${it.id} ${unreadHtml}</span>`;

            // ----- PHẦN THÊM VÀO: Sửa hiển thị Tên Tài khoản và Nhóm cho Đơn mượn -----
            let displayAccName = it.acc_name || '';
            let displayGroup = it.group || '';
            
            if (it.is_assigned && it._real_acc_name) {
                displayAccName = it._real_acc_name;
                // Hiển thị rõ nhóm gốc -> nhóm mượn (VD: bb10 -> bb1)
                displayGroup = (it._real_group || displayGroup) + ' ➔ ' + displayGroup;
            }
            // -------------------------------------------------------------------------

            html += '<tr class="order-row '+rowClass+'" data-order="'+ (it.id||'') +'" data-acc="'+ (it.acc_idx||'') +'">' + 
                '<td>'+ displayGroup +'</td><td>'+ displayAccName +'</td><td>'+ pill +'</td><td>'+ (it.time || '') +'</td><td>'+ orderIdBtn +'</td><td>'+ statusHtml +'</td><td>'+ (it.trade_type || '') +'</td><td>'+ amountColumn +'</td><td>'+ fmtMoney(it.crypto_amount) +' <small>'+ (it.token_id||'') +'</small></td><td>'+ (it.price || '') +'</td><td>'+ alertColumnHtml +'</td></tr>';
        });
        return html + '</tbody></table>';
    }

    function renderCombined() {
        let combinedMap = new Map(); // Dùng Map để lọc trùng lặp theo ID đơn

        for (const idx in accCache) {
            const accName = accCache[idx].name || '';
            const items = accCache[idx].items || [];
            
            items.forEach(function(it) {
                let newItem = Object.assign({}, it, { 
                    acc_name: it.acc_name || accName, 
                    group: it.group || (lastCtx ? lastCtx.group : '') 
                });
                
                // NẾU ĐƠN NÀY ĐÃ CÓ TRONG DANH SÁCH RỒI
                if (combinedMap.has(newItem.id)) {
                    let existingItem = combinedMap.get(newItem.id);
                    // Ưu tiên ghi đè nếu bản ghi mới là Đơn gán (mượn từ bot)
                    if (newItem.is_assigned && !existingItem.is_assigned) {
                        combinedMap.set(newItem.id, newItem);
                    }
                } else {
                    // Chưa có thì thêm mới vào Map
                    combinedMap.set(newItem.id, newItem);
                }
            });
        }

        // Chuyển lại Map thành Mảng để sắp xếp và vẽ bảng
        let combined = Array.from(combinedMap.values());

        // --- ĐOẠN SẮP XẾP ---
        combined.sort(function(a, b) {
            // Ưu tiên sắp xếp theo createDate (thời gian tạo thực tế)
            if (a.createDate && b.createDate) {
                return parseInt(b.createDate) - parseInt(a.createDate);
            }
            // Fallback: Sắp xếp theo ID đơn hàng
            if (a.id && b.id) {
                if (a.id.length === b.id.length) {
                    return b.id.localeCompare(a.id); 
                }
                return b.id.length - a.id.length; 
            }
            return 0;
        });
        // ---------------------------------

        showResult(renderCombinedTable(combined));
    }
    
    /* ================= GET FEEDBACK & CHI TIẾT DƯỚI NỀN CHO DANH SÁCH BẢNG ================= */
    function fetchRowDetailsForTable() {
        $('.row-async-alerts').each(function() {
            const $container = $(this);
            const nick = $container.data('nick');
            const orderId = $container.data('order');
            const accIdx = $container.data('acc');
            const group = $container.data('group');
            const qty = parseFloat($container.data('qty'));

            const $feedbackBox = $container.find('.async-feedback');
            const $scamBox = $container.find('.async-scam');
            const $spikeBox = $container.find('.async-spike');

            // 1. Tải Feedback
            if (nick) {
                $.ajax({
                    url: `/wp-json/nexcom/v1/rating/get?username=${encodeURIComponent(nick)}`,
                    method: 'GET',
                    success: function(response) {
                        if (response.success && response.stats) {
                            const stats = response.stats;
                            if (stats.legit > 0 || stats.neutral > 0 || stats.risky > 0 || stats.scam > 0) {
                                let html = `<div style="display:flex; flex-wrap:wrap; gap:4px;">`;
                                if (stats.scam > 0) html += `<span style="background:#fef2f2; color:#ef4444; padding:2px 4px; border-radius:4px; font-size:10px; border:1px solid #fecaca; font-weight:bold;">Scam: ${stats.scam}</span>`;
                                if (stats.risky > 0) html += `<span style="background:#fffbeb; color:#d97706; padding:2px 4px; border-radius:4px; font-size:10px; border:1px solid #fde68a; font-weight:bold;">Risky: ${stats.risky}</span>`;
                                if (stats.neutral > 0) html += `<span style="background:#f3f0ff; color:#8b5cf6; padding:2px 4px; border-radius:4px; font-size:10px; border:1px solid #ddd6fe;">Neu: ${stats.neutral}</span>`;
                                if (stats.legit > 0) html += `<span style="background:#e8f5e9; color:#2e7d32; padding:2px 4px; border-radius:4px; font-size:10px; border:1px solid #c8e6c9;">Legit: ${stats.legit}</span>`;
                                html += `</div>`;
                                $feedbackBox.html(html);
                            } else {
                                $feedbackBox.html('<span style="color:#999; font-size:10px;">Chưa có đánh giá</span>');
                            }
                        }
                    }
                });
            }

            // 2 & 3. Tải Chi tiết đơn (Quốc gia) & Lịch sử đối tác (Đột biến)
            if (currentTab === 'pending' && orderId && accIdx && group) {
                $.post(ajaxUrl, { action: 'bybit_orders_get_detail', group: group, acc_idx: accIdx, order_id: orderId }, function(res) {
                    if (res.success && res.data && res.data.is_scam) {
                        $scamBox.html(`<div style="color:#ef4444; font-weight:bold; font-size:10px; padding:4px; background:#fef2f2; border:1px solid #fecaca; border-radius:4px; line-height: 1.3;">
                            <span style="font-size:1.1em;vertical-align:middle;">🚨</span> ${res.data.scam_reason}
                        </div>`);
                    }
                });

                if (qty > 0) {
                    $.post(ajaxUrl, { action: 'bybit_orders_get_counterparty', group: group, acc_idx: accIdx, order_id: orderId, uid: '' }, function(res) {
                        if (res.success && res.data) {
                            let spikeCheck = checkScamSpike(qty, res.data);
                            if (spikeCheck.tier > 0) {
                                let alertColor = spikeCheck.tier === 2 ? '#8b5cf6' : '#f59e0b';
                                let alertBg = spikeCheck.tier === 2 ? '#f3e8ff' : '#fffbeb';
                                let alertBorder = spikeCheck.tier === 2 ? '#d8b4fe' : '#fcd34d';
                                let alertText = spikeCheck.tier === 2 ? 'CỰC KỲ NGUY HIỂM' : 'NGUY HIỂM';
                                
                                $spikeBox.html(`<div style="background-color: ${alertBg}; border: 1px solid ${alertBorder}; border-left: 3px solid ${alertColor}; padding: 4px; border-radius: 4px;">
                                    <strong style="color: ${alertColor}; font-size: 10px;">⚠️ ${alertText}</strong>
                                    <div style="color: #374151; margin-top: 2px; font-size: 10px; line-height: 1.3;">
                                        Tăng <b>${spikeCheck.percent}%</b> (x${spikeCheck.multiplier})
                                        <br>TB cũ: <b>${spikeCheck.avg}</b> USDT/đơn
                                    </div>
                                </div>`);
                            }
                        }
                    });
                }
            }
        });
    }

    function renderAccountListUI(list) {
        const box=$('#orders-acc-list'); let html = '';
        if(!list.length){ html = '<div class="muted" style="padding:10px;">Không có tài khoản</div>'; } 
        else { list.forEach(function(a){ html += '<div class="p2p-acc-item"><input type="checkbox" value="'+a.idx+'" id="orders-acc-'+a.idx+'"><label for="orders-acc-'+a.idx+'">'+a.name+'</label></div>'; }); }
        box.html(html).show();
    }

    function loadGroups(force = false){
        if ($('#orders-btn-run').length === 0) return;
        const sel=$('#orders-group-select');
        sel.prop('disabled', true); sel.html('<option value="">Đang tải nhóm...</option>');
        toggleControls(false);
        const data = { action: 'bybit_orders_list_groups' };
        if(force) data.force_refresh = 1;
        $.post(ajaxUrl, data, function(res){
            sel.empty();
            if(!res.success){ showError(normalizeErr(res.data,'Lỗi tải nhóm')); sel.append('<option value="">-- Lỗi tải nhóm --</option>'); sel.prop('disabled', false); renderAccountListPlaceholder('Lỗi tải nhóm'); return; }
            sel.append('<option value="">-- Chọn nhóm --</option>');
            (res.data || []).forEach(function(g){ sel.append('<option value="'+g+'">'+g+'</option>'); });
            sel.prop('disabled', false); renderAccountListPlaceholder('Chưa chọn nhóm');
        }).fail(function(xhr){ showAjaxError(xhr,'Lỗi tải nhóm',showError); sel.html('<option value="">-- Lỗi tải nhóm --</option>'); sel.prop('disabled', false); renderAccountListPlaceholder('Lỗi tải nhóm'); });
    }

    $('#orders-group-select').on('change',function(e, extraData){
        if ($('#orders-btn-run').length === 0) return;
        const g=dom.group(); 
        if(!g){ toggleControls(false); showError(''); showResult(''); accCacheClear(); renderAccountListPlaceholder('Chưa chọn nhóm'); return; }
        toggleControls(true);
        if (currentTab === 'pending') { $('#orders-auto-trigger').removeClass('disabled').css({'opacity': '1', 'pointer-events': 'auto', 'background-color': '#fff'}); }
        const isForce = (extraData && extraData.force_refresh === true);
        renderAccountListPlaceholder('Đang cập nhật danh sách...');
        const data = { action: 'bybit_orders_list_accounts', group: g, order_type: currentTab };
        if(isForce) data.force_refresh = 1;
        $.post(ajaxUrl, data, function(res){
            if(!res.success){ showError(normalizeErr(res.data,'Lỗi tải tài khoản')); renderAccountListPlaceholder('Lỗi tải tài khoản'); return; }
            const list=res.data.accounts||[]; renderAccountListUI(list);
            if (g && g.toLowerCase() !== 'usdt-vnd') { $('#orders-btn-select-all').click(); }
            doSearch();
        }).fail(function(xhr){ showAjaxError(xhr,'Lỗi tải tài khoản',showError); renderAccountListPlaceholder('Lỗi tải tài khoản'); });
    });

    $('#orders-btn-select-all').on('click',function(){ if ($('#orders-btn-run').length === 0) return; $('#orders-acc-list input[type="checkbox"]').prop('checked',true); });
    $('#orders-btn-deselect-all').on('click',function(){ if ($('#orders-btn-run').length === 0) return; $('#orders-acc-list input[type="checkbox"]').prop('checked',false); });
    $('#orders-btn-refresh-list').on('click',function(){ if ($('#orders-btn-run').length === 0) return; const g = dom.group(); if(g) $('#orders-group-select').trigger('change', [{ force_refresh: true }]); });
    $('#orders-date-start, #orders-date-end').on('input',function(){ const val=$(this).val(); const fmt=liveMaskDate(val); if(fmt!==val)$(this).val(fmt); });

    // --- CHAT LOGIC ---

    function createMsgHash(msgObj) {
        if (!msgObj) return '';
        let contentToHash = '';
        if (msgObj.contentType !== 'str' && msgObj.fileName) {
            contentToHash = 'FILE_' + msgObj.fileName;
        } else {
            contentToHash = 'TEXT_' + (msgObj.message || '').trim();
        }
        return btoa(encodeURIComponent(contentToHash)).replace(/=/g,'');
    }

    function appendMessageToUI(m, tempStatusText = '', statusType = 0, isPrepend = false) {
        const $placeholders = $('#orders-chat-messages').children('.muted');
        $placeholders.each(function() {
            const t = $(this).text().trim();
            if (t === 'Đang tải...' || t === 'Chưa có tin nhắn.') {
                $(this).remove();
            }
        });

        if (displayedMessageIds.has(m.id)) {
            if (!String(m.id).startsWith('temp_')) {
                const $ex = $(`.chat-msg[data-id="${m.id}"]`);
                if (statusType > 0) {
                    const newStatusText = (statusType === 2) ? 'Đã xem' : 'Đã gửi';
                    const statusClass = (statusType === 2) ? 'sent' : 'sending'; 
                    let $st = $ex.find('.msg-status');
                    if ($st.length === 0) {
                        $ex.append(`<div class="msg-status ${statusClass}">${newStatusText}</div>`);
                    } else {
                        $st.text(newStatusText).removeClass('sent sending').addClass(statusClass);
                    }
                }
            }
            return;
        }
        
        const currentHash = createMsgHash(m);
        if (!String(m.id).startsWith('temp_')) {
            const tempMsgs = $('#orders-chat-messages').find('.chat-msg[data-id^="temp_"]');
            tempMsgs.each(function(){
                const $t = $(this);
                const tHash = $t.data('hash');
                if (tHash === currentHash) {
                    const tId = $t.data('id');
                    $t.remove();
                    displayedMessageIds.delete(tId);
                }
            });
        } 
        else {
            const exist = $('#orders-chat-messages').find(`.chat-msg[data-hash="${currentHash}"]`);
            if (exist.length > 0) return; 
        }

        let cls = 'me';
        let senderName = 'Tôi';

        const role = m.roleType ? String(m.roleType).toLowerCase() : 'user';
        const msgNick = m.nickName;
        const msgType = parseInt(m.msgType || 1); 

        if (msgType === 0 || role === 'sys' || role === 'system' || role === 'alarm') {
            cls = 'system';
            senderName = 'Hệ thống';
        } 
        else if (chatState.targetNickName && msgNick === chatState.targetNickName) {
            cls = 'partner';
            senderName = msgNick;
        } 
        else {
            cls = 'me';
            senderName = 'Tôi';
        }

        const timeStr = m.createDate ? new Date(parseInt(m.createDate)).toLocaleString('vi-VN') : '';
        
        let content = ''; 
        
        const isHtmlContent = (m.isHtml === true);

        if(m.contentType==='pic'||m.contentType==='image'){ 
            const url=fixUrl(m.message); 
            content='<a href="'+url+'" target="_blank"><img src="'+url+'" class="chat-img chat-thumb" loading="lazy" /></a>'; 
        } else if(m.contentType==='pdf'){ 
            const url=fixUrl(m.message); 
            content='<a href="'+url+'" target="_blank" class="file-link" style="color: #111827 !important; text-decoration: underline;"><span class="file-icon">📄</span> [PDF] '+ (m.fileName||'File') +'</a>'; 
        } else if(m.contentType==='video'){ 
            const url=fixUrl(m.message); 
            content='<a href="'+url+'" target="_blank" class="file-link" style="color: #111827 !important; text-decoration: underline;"><span class="file-icon">🎥</span> [Video] '+ (m.fileName||'Video') +'</a>'; 
        } else { 
            if (isHtmlContent) {
                content = m.message;
            } else {
                content=$('<div/>').text(m.message).html().replace(/\n/g,'<br>'); 
            }
        }

        if (cls === 'system') {
            const isRemarkMsg = String(m.id).startsWith('remark_');
            let speakerIcon = '';
            
            if (isRemarkMsg) {
                speakerIcon = `<span style="font-size:1.2em; vertical-align:middle; margin-right:5px;">⚠️</span>`; 
                const contentStyle = `background-color: #fff3cd; color: #856404; padding: 8px; border-radius: 6px; border: 1px solid #ffeeba; display:block; width:100%;`;
                content = `<div style="${contentStyle}">${speakerIcon} ${content}</div>`;
            } else {
                speakerIcon = `<svg viewBox="0 0 24 24" width="16" height="16" stroke="#ef4444" stroke-width="2" fill="#ef4444" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:text-bottom; margin-right:4px;"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><path d="M19.07 4.93a10 10 0 0 1 0 14.14M15.54 8.46a5 5 0 0 1 0 7.07"></path></svg>`;
                let isOnlyYou = false;
                let val = m.onlyForCustomer;
                if (val === 1 || val === '1' || val === true || val === 'true') {
                    isOnlyYou = true;
                }

                let onlyYouTag = '';
                if (isOnlyYou) {
                    onlyYouTag = ' <span class="only-you-tag" style="font-weight:600; font-size:0.9em; color:#f59e0b;">[Chỉ bạn thấy tin nhắn]</span> ';
                }
                content = '<div style="display:inline-block;">' + speakerIcon + onlyYouTag + content + '</div>';
            }
        } 
        
        const uuidAttr = m.msgUuid ? `data-uuid="${m.msgUuid}"` : '';
        
        let statusHtml = '';
        if (cls === 'me') {
            if (tempStatusText) {
                statusHtml = `<div class="msg-status sending">${tempStatusText}</div>`;
            } else if (statusType > 0) {
                const showText = (statusType === 2) ? 'Đã xem' : 'Đã gửi';
                const showClass = (statusType === 2) ? 'sent' : 'sending'; 
                statusHtml = `<div class="msg-status ${showClass}">${showText}</div>`;
            }
        }

        let bubbleStyle = '';
        if (cls === 'me') {
            bubbleStyle = 'style="background-color: #f5f5dc; color: #111827;"';
        }

        const html = `<div class="chat-msg ${cls}" data-id="${m.id}" data-hash="${currentHash}" ${uuidAttr}>
                        <div class="chat-meta"><strong>${senderName}</strong> <small>${timeStr}</small></div>
                        <div class="chat-bubble" ${bubbleStyle}>${content}</div>
                        ${statusHtml}
                      </div>`;
        
        if (isPrepend) {
            $('#orders-chat-messages').prepend(html);
        } else {
            $('#orders-chat-messages').append(html);
        }
        
        displayedMessageIds.add(m.id);
        
        if (!isPrepend) {
            const d=$('#orders-chat-messages')[0];
            d.scrollTop=d.scrollHeight;
        }
    }

    function loadChatMessages(isSilent = false){
        if (!isSilent) $('#orders-chat-messages').append('<div class="muted" id="chat-loading-temp">Đang đồng bộ...</div>');
        
        $.post(ajaxUrl,{action:'bybit_orders_get_messages',group:chatState.group,acc_idx:chatState.accIdx,order_id:chatState.orderId},function(res){
            $('#chat-loading-temp').remove();
            
            if(!res.success){
                if(!isSilent) $('#orders-chat-messages').html('<div class="p2p-err">'+normalizeErr(res.data,'Lỗi tải chat')+'</div>');
                return;
            }
            
            const msgs=res.data.messages||[]; 
            if (displayedMessageIds.size === 0) $('#orders-chat-messages').empty();

            if(!msgs.length && displayedMessageIds.size === 0){
                $('#orders-chat-messages').html('<div class="muted">Chưa có tin nhắn.</div>');
                return;
            }
            
            let lastMyMsgId = null;      
            let lastMyMsgIsRead = false; 
            let lastReadMsgId = null;    

            for (let i = 0; i < msgs.length; i++) {
                const m = msgs[i];
                const role = m.roleType ? String(m.roleType).toLowerCase() : 'user';
                const nick = m.nickName || '';
                const msgType = parseInt(m.msgType || 1);
                
                if (msgType === 0 || role === 'sys' || role === 'system' || role === 'alarm') continue;
                
                let isMe = (nick !== chatState.targetNickName);
                
                if (isMe) {
                    const isRead = (parseInt(m.isRead || 0) === 1);

                    if (!lastMyMsgId) {
                        lastMyMsgId = m.id;
                        lastMyMsgIsRead = isRead;
                    }

                    if (!lastReadMsgId && isRead) {
                        lastReadMsgId = m.id;
                    }

                    if (lastMyMsgId && lastReadMsgId) break;
                }
            }

            let idShowSent = null; 
            let idShowRead = null; 

            if (lastMyMsgId) {
                if (lastMyMsgIsRead) {
                    idShowRead = lastMyMsgId;
                } else {
                    idShowSent = lastMyMsgId;
                    if (lastReadMsgId) {
                        idShowRead = lastReadMsgId;
                    }
                }
            }

            const sortedMsgs = msgs.slice().reverse(); 

            sortedMsgs.forEach(function(m){
                let statusType = 0; 
                
                if (m.id === idShowRead) {
                    statusType = 2; 
                } else if (m.id === idShowSent) {
                    statusType = 1; 
                }
                
                appendMessageToUI(m, '', statusType);
            });
            
        }).fail(function(xhr){
            $('#chat-loading-temp').remove();
            if(!isSilent) $('#orders-chat-messages').html('Lỗi tải chat: '+xhr.status);
        });
    }

    function startChatPolling() {
        if (chatPollingTimer) clearInterval(chatPollingTimer);
        chatPollingTimer = setInterval(function(){
            if ($('#orders-chat-backdrop').is(':visible')) {
                loadChatMessages(true); 
            } else {
                clearInterval(chatPollingTimer);
            }
        }, CHAT_POLLING_INTERVAL);
    }

    function loadCounterpartyInfo(uid) {
        $.post(ajaxUrl, {
            action: 'bybit_orders_get_counterparty',
            group: chatState.group,
            acc_idx: chatState.accIdx,
            order_id: chatState.orderId,
            uid: uid
        }, function(res){
            if(!res.success) {
                $('#orders-header-status-area').html('<span style="color:#999; font-size:11px;">(Không lấy được trạng thái)</span>');
                return;
            }
            const r = res.data || {};
            
            const isOnline = !!r.isOnline;
            const statusColor = isOnline ? '#4caf50' : '#f44336';
            let statusText = isOnline ? 'Online' : 'Offline';

            if (!isOnline && r.lastLogoutTime) {
                const nowSec = Math.floor(Date.now() / 1000);
                const logoutSec = parseInt(r.lastLogoutTime);
                const diff = nowSec - logoutSec;

                if (diff > 0) {
                    const days = Math.floor(diff / 86400);
                    const hours = Math.floor((diff % 86400) / 3600);
                    const minutes = Math.floor((diff % 3600) / 60);
                    
                    let timeParts = [];
                    if (days > 0) timeParts.push(`${days} ngày`);
                    if (hours > 0) timeParts.push(`${hours} giờ`);
                    if (minutes > 0) timeParts.push(`${minutes} phút`);
                    
                    if (timeParts.length === 0) {
                        statusText += ` (${diff} giây trước)`;
                    } else {
                        const showStr = timeParts.slice(0, 2).join(' ');
                        statusText += ` (${showStr} trước)`;
                    }
                }
            }

            const statusHtml = `
                <div style="display:flex; align-items:center; gap:5px; margin-left: 10px; font-size:12px; font-weight:500;">
                    <span style="width:8px; height:8px; border-radius:50%; background-color:${statusColor}; display:inline-block;"></span>
                    <span style="color:${statusColor};">${statusText}</span>
                </div>`;
            $('#orders-header-status-area').html(statusHtml);

        }).fail(function(xhr){ });
    }
    
    function uiItem(lbl, val, id='') {
        let idAttr = id ? `id="${id}"` : '';
        return `<div class="detail-item"><span class="detail-label">${lbl}</span><span class="detail-val" ${idAttr}>${val||'-'}</span></div>`;
    }

    /* ================= GET FEEDBACK TỔNG HỢP & NÚT XEM CHI TIẾT FEEDBACK XẤU ================= */
    function fetchAndDisplayFeedback(uid, username, ownerAccName, orderId) {
        if (!uid && !username) return;
        const apiUrl = `/wp-json/nexcom/v1/rating/get?target_uid=${encodeURIComponent(uid || '')}&username=${encodeURIComponent(username || '')}`;

        $.ajax({
            url: apiUrl,
            method: 'GET',
            success: function(response) {
                if (response.success && response.stats) {
                    const stats = response.stats;
                    const feedbackHtml = `
                        <div class="feedback-badges" style="display: flex; gap: 6px; margin-top: 4px; flex-wrap: wrap; align-items: center;">
                            <span style="background:#e8f5e9; color:#2e7d32; padding:2px 6px; border-radius:4px; font-size:11px; border:1px solid #c8e6c9;">
                                Legit: ${stats.legit}
                            </span>
                            <span style="background:#f3f0ff; color:#8b5cf6; padding:2px 6px; border-radius:4px; font-size:11px; border:1px solid #ddd6fe;">
                                Neutral: ${stats.neutral}
                            </span>
                            <span style="background:#fffbeb; color:#d97706; padding:2px 6px; border-radius:4px; font-size:11px; border:1px solid #fde68a;">
                                Risky: ${stats.risky}
                            </span>
                            <span style="background:#fef2f2; color:#ef4444; padding:2px 6px; border-radius:4px; font-size:11px; border:1px solid #fecaca;">
                                Scam: ${stats.scam}
                            </span>
                            <button type="button" id="btn-view-bad-feedbacks" data-ownername="${ownerAccName}" data-partner="${uid}" data-order="${orderId}" style="background:#dc2626; color:#fff; border:none; border-radius:4px; font-size:11px; padding:3px 8px; cursor:pointer; font-weight:bold; box-shadow:0 1px 2px rgba(0,0,0,0.1);">👀 Xem Feedback Xấu</button>
                        </div>
                        <div id="bad-feedbacks-area" style="display:none; margin-top:8px; padding:8px; background:#fff1f2; border:1px solid #fecdd3; border-radius:6px; max-height:180px; overflow-y:auto; font-size:11px;"></div>
                    `;
                    $('#orders-user-header .im-container-caption__info').append(feedbackHtml);
                }
            },
            error: function(err) {
                console.error("[Bybit Orders] Không thể lấy thông tin feedback:", err);
            }
        });
    }

    // XỬ LÝ SỰ KIỆN CLICK CHO NÚT "XEM FEEDBACK XẤU"
    $(document).off('click', '#btn-view-bad-feedbacks').on('click', '#btn-view-bad-feedbacks', function(e) {
        e.stopPropagation();
        const btn = $(this);
        const area = $('#bad-feedbacks-area');
        
        if (area.is(':visible')) {
            area.slideUp(); return;
        }

        const o_name = btn.attr('data-ownername'); // Đã đổi sang lấy Tên Acc thay vì UID
        const p_uid = btn.attr('data-partner');
        const o_id = btn.attr('data-order');

        if (!o_name || !p_uid) {
             area.html('<span style="color:red">❌ Thiếu thông tin (Acc Chủ: ' + (o_name || 'Trống') + ', Khách: ' + (p_uid || 'Trống') + ')</span>').slideDown();
             return;
        }

        btn.text('Đang tải...').prop('disabled', true).css('opacity','0.7');
        
        $.post(ajaxUrl, {
            action: 'bybit_orders_get_bad_feedbacks',
            owner_account_name: o_name, // Gửi Key mới
            partner_uid: p_uid,
            order_id: o_id
        }, function(res) {
            btn.text('👀 Xem Feedback Xấu').prop('disabled', false).css('opacity','1');
            
            if (!res.success) {
                area.html('<span style="color:red">❌ ' + (res.data || 'Lỗi lấy dữ liệu') + '</span>').slideDown();
                return;
            }
            
            const feedbacks = res.data.feedbacks || [];
            if (feedbacks.length === 0) {
                area.html('<span style="color:#059669; font-weight:bold;">✅ Đối tác hiện tại không có feedback xấu (0) nào trên Bybit.</span>').slideDown();
                return;
            }
            
            let html = '<div style="margin-bottom:6px; font-weight:bold; color:#991b1b;">⚠️ Danh sách Feedback xấu trên Bybit:</div>';
            html += '<ul style="margin:0; padding-left:18px; list-style-type:disc; color:#1f2937;">';
            feedbacks.forEach(f => {
                const date = f.updateDate ? new Date(parseInt(f.updateDate)).toLocaleString('vi-VN') : '';
                const nick = f.anonymous == 1 ? 'Ẩn danh' : (f.nickName || 'Người dùng Bybit');
                html += `<li style="margin-bottom:6px; line-height:1.4;"><b>${nick}</b> <span style="color:#6b7280; font-size:10px;">(${date})</span><br><span style="color:#b91c1c; font-style:italic;">"${f.appraiseContent || '(Không có nội dung)'}"</span></li>`;
            });
            html += '</ul>';
            area.html(html).slideDown();
            
        }).fail(function() {
            btn.text('👀 Xem Feedback Xấu').prop('disabled', false).css('opacity','1');
            area.html('<span style="color:red">Lỗi mạng kết nối tới Server WP.</span>').slideDown();
        });
    });

    function loadOrderDetail() {
        if(detailCountdownInterval) { clearInterval(detailCountdownInterval); detailCountdownInterval = null; }

        $('#orders-detail-loading').show(); $('#orders-detail-content').hide().empty();
        $('#orders-header-time').hide().text(''); 
        $('#orders-user-header').hide().empty(); 

        return $.post(ajaxUrl, {
            action: 'bybit_orders_get_detail',
            group: chatState.group,
            acc_idx: chatState.accIdx,
            order_id: chatState.orderId
        }, function(res){
            $('#orders-detail-loading').hide();
            if(!res.success) {
                $('#orders-detail-content').html('<div class="p2p-err">'+normalizeErr(res.data, 'Lỗi tải chi tiết')+'</div>').show();
                return;
            }
            const d = res.data || {};
            
            chatState.targetUid = d.targetUserId;
            chatState.targetNickName = d.targetNickName || d.nickName;

            const createTime = d.createDate ? new Date(parseInt(d.createDate)).toLocaleString('vi-VN') : '';
            $('#orders-header-time').show().text('Thời gian tạo: ' + createTime);

            const targetRealName = (d.side === 1 || d.side === '1') ? d.buyerRealName : d.sellerRealName;
            const targetName = d.targetNickName || targetRealName || 'User';
            const targetUid = d.targetUserId;
            
            chatState.targetRealName = targetRealName; 

            // TÊN ACCOUNT CÓ SẴN (VD: "bba320" như trong ảnh của bạn) 
            const accName = accCache[chatState.accIdx] ? accCache[chatState.accIdx].name : ('#'+chatState.accIdx);
            
            const selfUnread = parseInt(d.selfUnreadMsgCount || 0);
            
            if (selfUnread > 0) {
                $.post(ajaxUrl, {
                    action: 'bybit_orders_mark_read',
                    order_id: chatState.orderId,
                    count: selfUnread
                });
            }

            const $rowBtn = $(`.btn-order-id[data-order="${chatState.orderId}"]`);
            if ($rowBtn.length) {
                $rowBtn.find('span[style*="color:red"]').remove();
            }

            $('#orders-chat-title').text(`Mã đơn: ${chatState.orderId}`);
            
            $('#orders-chat-subtitle').text('Tài khoản: ' + accName + ' (Nhóm: ' + chatState.group + ')');

            const letter = targetName.charAt(0).toUpperCase();
            const verifiedHtml = d.isKyc ? `<div class="moly-space-item"><div class="moly-space flex items-center im-container-caption__info-verified" style="gap: 4px;"><i class="fiat-iconfont fiat-icon--verified" style="font-size: 14px;"></i><span class="moly-typography moly-typography--primary moly-typography--level-6" style="color: rgb(247, 166, 0); font-weight: 500;">Đã xác minh</span></div></div>` : '';
            
            const headerHtml = `
                <div class="by-avatar medium"><div class="by-avatar__container"><div class="by-avatar__container__letter">${letter}</div></div></div>
                <div class="moly-space flex-col inline-flex moly-space-vertical items-start im-container-caption__info" style="gap: 4px;">
                    <div class="moly-space-item moly-space-item-first" style="display:flex; align-items:center;">
                        <div><span class="im-container-caption__info-nickname">${targetName}</span></div>
                        <div id="orders-header-status-area"></div> 
                    </div>
                    <div class="moly-space-item moly-space-item-last">
                        <div class="moly-space flex items-center" style="gap: 8px;">
                            ${verifiedHtml}
                        </div>
                    </div>
                </div>`;
            
            $('#orders-user-header').html(headerHtml).show().off('click');

            loadCounterpartyInfo(targetUid);
            fetchAdditionalPartnerInfo(targetUid, d.targetNickName, d.targetUserId, targetRealName);
            
            // TRUYỀN accName ("bba320") VÀO THAY VÌ UID ĐỂ GỌI API PYTHON
            fetchAndDisplayFeedback(targetUid, chatState.targetNickName, accName, chatState.orderId);

// ---------------- PHẦN SAU ĐÓ CỦA loadOrderDetail() GIỮ NGUYÊN (Không cần copy dòng này, chỉ nối tiếp vào) -------------

            const sideTxt = (d.side === 1 || d.side === '1') ? '<span class="text-danger">BÁN (SELL)</span>' : '<span class="text-success">MUA (BUY)</span>';
            const amountStr = fmtMoney(d.amount) + ' ' + (d.currencyId||'');
            const qtyStr = fmtMoney(d.quantity) + ' ' + (d.tokenId||'');
            const priceStr = trimZeros(d.price);
            const statusStr = STATUS_TXT[d.status] || d.status;
            
            const priceDisplay = `${priceStr} ${d.currencyId || ''}/${d.tokenId || ''}`;

            const tDate = parseInt(d.transferDate || 0);
            const transferDateStr = tDate > 0 ? new Date(tDate).toLocaleString('vi-VN') : '-';
            
            const rawType = d.paymentType || '';
            const paymentName = paymentMap[rawType] ? paymentMap[rawType] : rawType;

            let html = '';

            let alertHtml = '';

            // Nút Xác nhận đơn (Hiển thị cho tất cả đơn hàng)
            if (d.is_confirmed) {
                alertHtml += `<div style="margin-bottom: 15px;"><span style="color: #52c41a; font-weight: bold; background: #f6ffed; border: 1px solid #b7eb8f; padding: 6px 12px; border-radius: 4px; display: inline-block;">✅ Đã xác nhận</span></div>`;
            } else {
                alertHtml += `<div style="margin-bottom: 15px;"><button class="btn-confirm-order" data-order="${chatState.orderId}" style="background: #3b82f6; color: white; border: none; padding: 6px 12px; border-radius: 4px; cursor: pointer; font-weight: bold;">✅ Xác nhận đơn hàng</button></div>`;
            }

            // Nút Mark as Paid & Hủy đơn
            if ((d.side === 0 || d.side === '0' || d.side === 'Buy') && (parseInt(d.status) === 10 || parseInt(d.status) === 20)) {
                alertHtml += `<div style="margin-bottom: 15px; display: flex; gap: 10px;">`;
                if (parseInt(d.status) === 10) {
                    alertHtml += `<button class="btn-mark-paid" data-order="${chatState.orderId}" data-acc="${chatState.accIdx}" style="background: #10b981; color: white; border: none; padding: 6px 12px; border-radius: 4px; cursor: pointer; font-weight: bold;">💸 Đánh dấu đã thanh toán</button>`;
                }
                alertHtml += `<button class="btn-cancel-order" data-order="${chatState.orderId}" data-uid="${chatState.myUid}" style="background: #ef4444; color: white; border: none; padding: 6px 12px; border-radius: 4px; cursor: pointer; font-weight: bold;">❌ Hủy đơn (Lỗi do Seller)</button>
                </div>`;
            }

            // --- VÙNG CHỨA CÁC CẢNH BÁO TẠI TOP ---
            alertHtml += `<div id="top-alerts-container" style="display:flex; flex-direction:column; gap:10px; margin-bottom: 15px;">`;
            
            if (d.is_scam) {
                alertHtml += `<div style="background-color: #fef2f2; border-left: 4px solid #ef4444; padding: 12px; border-radius: 4px;">
                    <strong style="color: #ef4444; font-size: 14px;">🚨 CẢNH BÁO LỪA ĐẢO (SCAM):</strong> <span style="color: #991b1b; display: block; margin-top: 4px;">${d.scam_reason}</span>
                </div>`;
            }
            if (d.has_vol_spike) {
                alertHtml += `<div id="backend-spike-alert" style="background-color: #fffbeb; border-left: 4px solid #f59e0b; padding: 12px; border-radius: 4px;">
                    <strong style="color: #d97706; font-size: 14px;">⚠️ CẢNH BÁO ĐỘT BIẾN KHỐI LƯỢNG (VOLUME SPIKE):</strong> <span style="color: #92400e; display: block; margin-top: 4px;">Đơn hàng này có khối lượng giao dịch cao hơn đáng kể so với trung bình lịch sử của tài khoản này (${fmtMoney(d.stats_avg)} USDT).</span>
                </div>`;
            }
            
            // Container chờ để frontend fill Box màu tím (Tăng đột biến) vào đây
            alertHtml += `<div id="frontend-spike-alert"></div>`;
            
            alertHtml += `</div>`; // End top-alerts-container

            html += alertHtml;

            html += '<div class="detail-section"><h4>Thông tin Giao dịch</h4><div class="detail-grid">';
            html += uiItem('Trạng thái', statusStr);
            html += uiItem('Loại', sideTxt);
            html += uiItem('Giá', priceDisplay);
            html += uiItem('Số lượng Coin', qtyStr);
            html += uiItem('Số tiền', amountStr);
            
            html += uiItem('Phương thức thanh toán đã sử dụng', paymentName);
            html += uiItem('Thời gian đánh dấu thanh toán', transferDateStr);

            let remainingSec = parseInt(d.transferLastSeconds || 0);
            if (remainingSec > 0) {
                html += uiItem('Thời gian chờ thanh toán còn lại', fmtCountdown(remainingSec), 'countdown-timer-val');
                detailCountdownInterval = setInterval(function(){
                    remainingSec--;
                    if (remainingSec <= 0) {
                        $('#countdown-timer-val').text('00:00 (Expired)').css('color', 'red');
                        clearInterval(detailCountdownInterval);
                        detailCountdownInterval = null;
                    } else {
                        $('#countdown-timer-val').text(fmtCountdown(remainingSec));
                    }
                }, 1000);
            } else {
                html += `<div class="detail-item"><span class="detail-label">Thời gian chờ thanh toán còn lại</span><span class="detail-val text-danger" style="font-weight:bold;">${remainingSec} (Đã hết hạn)</span></div>`;
            }

            if (d.paymentTermList && d.paymentTermList.length > 0) {
                d.paymentTermList.forEach(function(p){
                    const pName = paymentMap[p.paymentType] || p.paymentType || 'Bank';
                    let infoParts = [];
                    if(p.bankName) infoParts.push(p.bankName);
                    if(p.accountNo) infoParts.push(p.accountNo);
                    if(p.realName) infoParts.push(`(${p.realName})`);
                    if(p.branchName) infoParts.push(`[CN: ${p.branchName}]`);
                    
                    let info = infoParts.join(' - ').replace(' - (', ' (');
                    if(p.qrcode) info += ` <a href="${p.qrcode}" target="_blank" class="link-qr">[QR Code]</a>`;
                    
                    const labelText = "Phương thức thanh toán (Seller cung cấp)";
                    const valueText = `<b>${pName}</b> - ${info}`;
                    
                    html += uiItem(labelText, valueText);
                });
            }

            html += '</div></div>';

            html += '<div class="detail-section"><h4>Đối tác</h4><div class="detail-grid" id="detail-partner-grid">';
            
            const nickUid = `${d.targetNickName || ''} | UID ${d.targetUserId || ''}`;
            html += uiItem('Nickname | UID', nickUid);
            
            html += '<div id="partner-loading-ph" style="grid-column:1/-1; color:#999; font-style:italic;">Đang tải thêm thông tin đối tác...</div>';

            html += '</div></div>';

            $('#orders-detail-content').html(html).show();

            if (d.remark) {
                const remarkMsgId = `remark_${chatState.orderId}`;
                const fakeMsg = {
                    id: remarkMsgId,
                    roleType: 'system', 
                    nickName: 'Hệ thống',
                    createDate: 0, 
                    contentType: 'str',
                    message: `<b>Ghi chú cho khách:</b><br>${d.remark}`,
                    msgUuid: remarkMsgId,
                    isHtml: true 
                };
                appendMessageToUI(fakeMsg, '', 0, true); 
            }

        }).fail(function(xhr){
            $('#orders-detail-loading').hide();
            $('#orders-detail-content').html('<div class="p2p-err">HTTP '+xhr.status+'</div>').show();
        });
    }

    function fetchAdditionalPartnerInfo(uid, nick, userIdForGrid, realNameFallback) {
        $.post(ajaxUrl, {
            action: 'bybit_orders_get_counterparty',
            group: chatState.group,
            acc_idx: chatState.accIdx,
            order_id: chatState.orderId,
            uid: uid
        }, function(res){
            $('#partner-loading-ph').remove();
            if(!res.success) return; 
            const r = res.data || {};
            
            // --- THÊM: FRONTEND TỰ ĐỘNG TÍNH TOÁN VOLUME SPIKE TẠI TOP DETAIL ---
            if (chatState.currentOrderQty > 0) {
                let spikeCheck = checkScamSpike(chatState.currentOrderQty, r);
                if (spikeCheck.tier > 0) {
                    let alertColor = spikeCheck.tier === 2 ? '#8b5cf6' : '#f59e0b';
                    let alertBg = spikeCheck.tier === 2 ? '#f3e8ff' : '#fffbeb';
                    let alertBorder = spikeCheck.tier === 2 ? '#d8b4fe' : '#fcd34d';
                    let alertText = spikeCheck.tier === 2 ? 'CỰC KỲ NGUY HIỂM' : 'NGUY HIỂM';
                    
                    let spikeHtml = `<div style="background-color: ${alertBg}; border: 1px solid ${alertBorder}; border-left: 4px solid ${alertColor}; padding: 12px; border-radius: 4px;">
                        <strong style="color: ${alertColor}; font-size: 14px;">⚠️ ĐỐI TÁC CÓ KHẢ NĂNG LỪA ĐẢO CAO (${alertText})</strong>
                        <div style="color: #374151; margin-top: 4px; font-size: 13px;">
                            Khối lượng đơn hiện tại (<strong style="color:red">${chatState.currentOrderQty} USDT</strong>) 
                            <br><b>TĂNG ĐỘT BIẾN ${spikeCheck.percent}%</b> so với trung bình lịch sử (Gấp ${spikeCheck.multiplier} lần).
                            <br>Trung bình lịch sử: <b>${spikeCheck.avg} USDT/đơn</b>
                        </div>
                    </div>`;
                    
                    $('#backend-spike-alert').hide();
                    $('#frontend-spike-alert').html(spikeHtml);
                }
            }
            
            const combinedOrders = `
                ${fmtNum(r.totalFinishCount)} 
                (<span class="text-success">Mua: ${fmtNum(r.totalFinishBuyCount)}</span> | 
                 <span class="text-danger">Bán: ${fmtNum(r.totalFinishSellCount)}</span>)
            `;

            const combinedFeedback = `
                ${r.goodAppraiseRate}% 
                (<span class="text-success">Tốt: ${fmtNum(r.goodAppraiseCount)}</span> | 
                 <span class="text-danger">Xu: ${fmtNum(r.badAppraiseCount)}</span>)
            `;
            
            const kycCode = r.kycCountryCode || '';
            const kycName = countryMap[kycCode] ? `${countryMap[kycCode]} (${kycCode})` : kycCode;
            
            const regDate = fmtSimpleDate(r.registerTime);
            const regStr = `${regDate} - ${r.accountCreateDays || 0} ngày`;

            const firstTradeDate = calcDateBack(r.firstTradeDays);
            const firstTradeStr = `${firstTradeDate} - ${r.firstTradeDays || 0} ngày trước`;

            let addHtml = '';
            
            const kyc = r.kycLevel || '0';
            let vip = r.vipLevel;
            if (!vip || vip === '-') vip = '0';
            const kycVipStr = `KYC: ${kyc} | VIP: ${vip}`;
            
            const combinedInfo = `${kycName} | ${kycVipStr} | ${r.email || '-'}`;
            addHtml += uiItem('Quốc gia | Cấp độ | Email', combinedInfo);
            
            addHtml += uiItem('Ngày đăng ký', regStr);
            addHtml += uiItem('Giao dịch đầu', firstTradeStr);
            
            addHtml += uiItem('Tổng số đơn đã hoàn thành', combinedOrders);
            const totalVolRaw = r.totalTradeAmount || 0;
            const totalVol = parseInt(totalVolRaw); 
            const totalFinished = parseInt(r.totalFinishCount || 0);
            let avgOrder = 0;
            if (totalFinished > 0) {
                avgOrder = Math.round(totalVol / totalFinished);
            }
            const combinedTotalVol = `${fmtNum(totalVol)} USDT | Trung bình ${fmtNum(avgOrder)} USDT/đơn`;
            addHtml += uiItem('Tổng khối lượng và trung bình mỗi đơn (Toàn thời gian)', combinedTotalVol);
            
            const recentCount = parseInt(r.recentFinishCount || 0);
            const recentVolRaw = r.recentTradeAmount || 0;
            const recentVol = parseInt(recentVolRaw); 
            const recentRate = r.recentRate || 0;
            
            let avg30d = 0;
            if (recentCount > 0) {
                avg30d = Math.round(recentVol / recentCount);
            }
            
            const combined30dAll = `${recentRate}% | ${fmtNum(recentCount)} đơn | Trung bình ${fmtNum(avg30d)} USDT/đơn`;
            addHtml += uiItem('Tỷ lệ hoàn thành & số đơn trong 30 ngày', combined30dAll);
            
            const timeRelease = r.averageReleaseTime || 0;
            const timeTransfer = r.averageTransferTime || 0;
            const combinedTimes = `Mở khóa: ${timeRelease} phút | Chuyển tiền: ${timeTransfer} phút`;
            addHtml += uiItem('Thời gian mở khóa & chuyển tiền trung bình', combinedTimes);
            
            addHtml += uiItem('Tỷ lệ đánh giá tốt', combinedFeedback);
            
            $('#detail-partner-grid').append(addHtml);

        }).fail(function(){
            $('#partner-loading-ph').text('(Không tải được thông tin chi tiết)');
        });
    }

    function openChat(orderId, accIdx, myUid){ 
        if(!lastCtx){showError('Hãy tra cứu trước.');return;} 
        
        chatState.orderId = orderId; 
        chatState.accIdx = accIdx; 
        chatState.group = lastCtx.group; 
        chatState.myUid = myUid || ''; // Nhận UID của tài khoản từ ngoài danh sách
        
        const $btn = $(`.btn-order-id[data-order="${orderId}"]`);
        const preloadedNick = $btn.data('target-nick') || '';
        chatState.targetNickName = preloadedNick;
        
        chatState.currentOrderQty = parseFloat($btn.data('qty') || 0); 
        
        const currentUnread = parseInt($btn.data('unread') || 0);
        if (currentUnread > 0) {
            $.post(ajaxUrl, {
                action: 'bybit_orders_mark_read',
                order_id: orderId,
                count: currentUnread
            });
            $btn.find('span[style*="color:red"]').remove();
        }

        displayedMessageIds = new Set();
        $('#orders-chat-messages').empty().html('<div class="muted">Đang tải...</div>');

        $('#orders-chat-backdrop').fadeIn(120);
        $('#orders-user-slide').removeClass('active');
        $('#orders-user-header').hide();
        $('#orders-chat-title').text('Mã đơn: ' + orderId); 
        $('#orders-chat-subtitle').text('Đang tải...'); 
        $('#orders-header-time').hide(); 

        const newFooterHtml = `
            <div id="orders-chat-file-preview">
                <span></span> <span class="btn-clear-file">×</span>
            </div>
            <div class="chat-controls">
                <input type="file" id="orders-chat-file" accept="image/png, image/jpeg, image/jpg, application/pdf, video/mp4">
                <button type="button" class="btn-upload-trigger" id="orders-chat-trigger-file" title="Gửi ảnh/video">+</button>
                <input type="text" id="orders-chat-text" class="p2p-input" placeholder="Nhập tin nhắn..." autocomplete="off">
                <button type="button" id="orders-chat-send" class="p2p-btn">Gửi</button>
            </div>
            <div id="orders-chat-status" class="muted" style="font-size:12px; margin-top:4px; min-height:18px;"></div>
        `;
        $('#orders-chat-backdrop .chat-footer').html(newFooterHtml);

        $('#orders-chat-trigger-file').on('click', function(){
            $('#orders-chat-file').trigger('click');
        });

        $('#orders-chat-file').on('change', function(){
            const file = this.files && this.files[0];
            if (file) {
                const MAX_SIZE = 100 * 1024 * 1024;
                if (file.size > MAX_SIZE) {
                    $('#orders-chat-status').text('File quá lớn (Max 100MB)').css('color', 'red');
                    $(this).val('');
                    return;
                }
                chatState.selectedFile = file;
                $('#orders-chat-file-preview').css('display', 'flex').find('span:first').text(file.name);
                $('#orders-chat-text').prop('disabled', true).attr('placeholder', 'Đang gửi file...').val('');
                $('#orders-chat-text').focus();
            }
        });

        $('#orders-chat-backdrop').off('click', '.btn-clear-file').on('click', '.btn-clear-file', function(){
            $('#orders-chat-file').val('');
            chatState.selectedFile = null;
            $('#orders-chat-file-preview').hide();
            $('#orders-chat-text').prop('disabled', false).attr('placeholder', 'Nhập tin nhắn...');
        });

        $('#orders-chat-send').on('click', function(){
            sendChat();
        });

        $('#orders-chat-text').on('keypress', function(e){
            if(e.which === 13) sendChat();
        });

        chatState.selectedFile = null;
        
        loadChatMessages();
        startChatPolling();
        loadOrderDetail();
    }

    function closeChat(){ 
        if(detailCountdownInterval) { clearInterval(detailCountdownInterval); detailCountdownInterval = null; }
        if(chatPollingTimer) { clearInterval(chatPollingTimer); chatPollingTimer = null; }
        $('#orders-chat-backdrop').fadeOut(120); 
    } 
    $('#orders-chat-close').on('click',closeChat); 
    
    $('#orders-user-back').on('click', function(){
        $('#orders-user-slide').removeClass('active');
    });
    
    $(document).on('click', '.btn-order-id', function(e){
        e.stopPropagation(); 
        const orderId = $(this).data('order');
        const accIdx = $(this).data('acc'); 
        const myUid = $(this).data('myuid'); // Nhận UID của tài khoản để đưa vào Chat
        if(!orderId || accIdx===undefined){ showError('Thiếu thông tin đơn'); return; } 
        openChat(orderId, accIdx, myUid); 
    });

    function sendChat(){
        const msgUuid = uuidv4();
        const $status = $('#orders-chat-status');
        const $btn = $('#orders-chat-send');
        
        $btn.prop('disabled',true);
        $status.text('Đang gửi...').css('color', '#6b7280');

        if (chatState.selectedFile) {
            $status.text('Đang tải file lên...');
            const fd = new FormData();
            fd.append('action', 'bybit_orders_upload_file');
            fd.append('group', chatState.group);
            fd.append('acc_idx', chatState.accIdx);
            fd.append('order_id', chatState.orderId);
            fd.append('file', chatState.selectedFile);

            $.ajax({
                url: ajaxUrl,
                method: 'POST',
                data: fd,
                processData: false,
                contentType: false
            }).done(function(r){
                if (!r.success) {
                    $status.text(normalizeErr(r.data, 'Upload thất bại')).css('color', 'red');
                    $btn.prop('disabled', false);
                    return;
                }
                
                const fileUrl = r.data.url;
                const fileTypeRaw = r.data.type || 'IMAGE';
                
                let contentType = 'pic';
                if (String(fileTypeRaw).toUpperCase() === 'PDF') contentType = 'pdf';
                if (String(fileTypeRaw).toUpperCase() === 'VIDEO') contentType = 'video';

                const fakeId = 'temp_' + msgUuid;
                const fakeMsg = {
                    id: fakeId,
                    roleType: 'user',
                    nickName: 'Tôi',
                    createDate: Date.now(),
                    contentType: contentType,
                    message: fileUrl,
                    fileName: chatState.selectedFile.name,
                    msgUuid: msgUuid
                };
                appendMessageToUI(fakeMsg, 'Đang gửi...');

                doSendMessage({
                    message: fileUrl,
                    contentType: contentType,
                    uuid: msgUuid,
                    fileName: r.data.fileName || '',
                    tempId: fakeId 
                }, true); 

            }).fail(function(xhr){
                $status.text('Lỗi Upload: HTTP ' + xhr.status).css('color', 'red');
                $btn.prop('disabled', false);
            });

        } else {
            const txt = ($('#orders-chat-text').val()||'').trim();
            if(!txt){
                $status.text('Nhập nội dung').css('color', 'red');
                $btn.prop('disabled',false);
                return;
            }
            
            const fakeId = 'temp_' + msgUuid;
            const fakeMsg = {
                id: fakeId,
                roleType: 'user',
                nickName: 'Tôi',
                createDate: Date.now(),
                contentType: 'str',
                message: txt,
                msgUuid: msgUuid
            };
            appendMessageToUI(fakeMsg, 'Đang gửi...');

            doSendMessage({
                message: txt,
                contentType: 'str',
                uuid: msgUuid,
                tempId: fakeId
            });
        }
    }

    function doSendMessage(payload, isFile = false) {
        $('#orders-chat-text').val('').prop('disabled', false).attr('placeholder', 'Nhập tin nhắn...');
        $('#orders-chat-text').focus();
        
        if (isFile) {
            $('#orders-chat-file').val('');
            chatState.selectedFile = null;
            $('#orders-chat-file-preview').hide();
        }

        $.post(ajaxUrl, {
            action: 'bybit_orders_send_message',
            group: chatState.group,
            acc_idx: chatState.accIdx,
            order_id: chatState.orderId,
            message: payload.message,
            contentType: payload.contentType,
            uuid: payload.uuid,
            fileName: payload.fileName || ''
        }, function(r){
            $('#orders-chat-send').prop('disabled',false);
            
            const $msgTemp = $(`.chat-msg[data-id="${payload.tempId}"]`);
            const $status = $msgTemp.find('.msg-status');

            if(!r.success){
                const errMsg = r.data && r.data.error ? r.data.error : 'Gửi lỗi';
                $status.text(errMsg).removeClass('sending').addClass('error');
                return;
            } 
            
            $status.text('Đã gửi').removeClass('sending').addClass('sent');
            
            setTimeout(() => loadChatMessages(true), 500);

        }).fail(function(xhr){
            $('#orders-chat-send').prop('disabled',false);
            const $msgTemp = $(`.chat-msg[data-id="${payload.tempId}"]`);
            $msgTemp.find('.msg-status').text('Lỗi mạng').removeClass('sending').addClass('error');
        });
    }

    function doSearch(){
        if ($('#orders-btn-run').length === 0) return;
        
        currentSearchId++;
        const thisSearchId = currentSearchId;
        
        abortAllRequests();
        
        // Bỏ showResult('') đi để GIỮ NGUYÊN BẢNG CŨ trong lúc tải ngầm
        showError(''); 
        $('#orders-auto-status').text('Đang tải ngầm...'); 
        
        accCacheClear(); 

        $('#orders-progress-wrap').show(); // Cho hiện thanh tiến trình ngầm (có thể hide() nếu không muốn thấy)
        setProgress(0,0);
        const g=dom.group(); if(!g){ showError('Hãy chọn nhóm'); return; }
        
        let start_ms=0, end_ms=0;
        if (currentTab === 'all') { const range=validateRange(); if(!range.ok){showError(range.msg);return;} start_ms=Math.floor(range.start); end_ms=Math.floor(range.end); }
        
        let accs = dom.accs();

        if(!accs.length){ showError('Hãy chọn ít nhất 1 tài khoản'); return; }
        const list=accs.map(function(v){const name=$('#orders-acc-'+v).next('label').text()||('acc_'+v);return{idx:v,name:name};});
        
        lastCtx={group:g,accs:accs.slice(),range:{start_ms:start_ms,end_ms:end_ms},listMap:list.reduce(function(m,it){m[it.idx]=it;return m;},{} )};
        
        setLoading('#orders-run-status',true);
        $('#orders-progress-wrap').show();
        setProgress(0,list.length);
        
        const tasks = list.map(function(acc){
            return function(){
                return new Promise(function(resolve){
                    if (thisSearchId !== currentSearchId) { resolve({ok:false, aborted:true}); return; }

                    const xhr = $.post(ajaxUrl, { 
                        action: 'bybit_orders_fetch_orders', 
                        group: g, acc_idx: acc.idx, start_ms: start_ms, end_ms: end_ms, order_type: currentTab 
                    }, function(r){
                        if (thisSearchId !== currentSearchId) { resolve({ok:false, aborted:true}); return; }
                        if(r.success){ 
                            // === THÊM CHỖ NÀY ĐỂ LOG DEBUG ===
                            if (r.data.debug_logs && r.data.debug_logs.length > 0) {
                                console.group('%c[Bybit Assigned Orders Debug] ' + acc.name, 'color: #3b82f6; font-weight: bold;');
                                r.data.debug_logs.forEach(log => console.log(log));
                                console.groupEnd();
                            }
                            // ==================================
                            
                            accCache[acc.idx] = {name:acc.name, items:r.data.items||[], meta:r.data.meta||{}}; 
                            resolve({ok:true}); 
                        } else { 
                            resolve({ok:false, err:normalizeErr(r.data,'Lỗi')}); 
                        }
                    }).fail(function(xhrFail){ 
                        if (thisSearchId !== currentSearchId || xhrFail.statusText === 'abort') {
                            resolve({ok:false, aborted:true});
                        } else {
                            resolve({ok:false, err:'HTTP '+xhrFail.status}); 
                        }
                    });
                    
                    activeRequests.push(xhr);
                    xhr.always(function() {
                        const index = activeRequests.indexOf(xhr);
                        if (index > -1) activeRequests.splice(index, 1);
                    });
                });
            };
        });

        runPool(tasks, poolSize, function(d,t){ setProgress(d,t); }, thisSearchId).then(function(results){
            if (thisSearchId !== currentSearchId) return;

            setLoading('#orders-run-status',false);
            const errs=[]; 
            results.forEach(function(r){
                if(!r.ok && !r.aborted) errs.push(r.err);
            });
            
            renderCombined();
            if (errs.length) showError('Lỗi: '+errs.join(' ; '));
            
            fetchRowDetailsForTable();
            
            const now=new Date(); lastUpdatedText=now.toLocaleTimeString('vi-VN',{hour12:false});
            
            if ($('#orders-auto-trigger').hasClass('active') && !autoTimer) {
                initAutoRefresh();
            } else if ($('#orders-auto-trigger').hasClass('active')) {
                $('#orders-auto-status').text('(Lần cuối: '+lastUpdatedText+')').css('color', '#f7a600');
            } else {
                $('#orders-auto-status').text('(Lần cuối: '+lastUpdatedText+')');
            }
        });
    }
    $('#orders-btn-run').on('click',function(){doSearch();});

    /* Init */
    $(document).ready(function(){
        if ($('#orders-btn-run').length > 0) {
            console.log('[Bybit Orders] Init...');
            renderAccountListPlaceholder('Chưa chọn nhóm');
            loadGroups();
            updateDateUI(); 
            
            currentTab = 'pending';
            $('.p2p-tab-btn').removeClass('active');
            $('.p2p-tab-btn[data-tab="pending"]').addClass('active');
            
            toggleControls(false); 

            const $sel = $('#orders-time-range-select');
            $sel.find('option[value="pending_90_fake"]').remove();
            $sel.prepend('<option value="pending_90_fake">180 ngày gần nhất (Pending)</option>');
            $sel.val('pending_90_fake');
            $sel.prop('disabled', true);
            $('#orders-custom-date-wrap').hide();

            setAutoRefreshState(DEFAULT_AUTO_REFRESH_SEC);

        } else { console.log('[Bybit Orders] Script idle.'); }
    });
})(jQuery);