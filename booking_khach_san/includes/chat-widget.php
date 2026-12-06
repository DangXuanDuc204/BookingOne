<?php
// includes/chat-widget.php – Compact 48x48 Floating Chat Widget (BC175)
$_chatUserName = '';
if (!empty($_SESSION['UserName'])) {
    $_chatUserName = $_SESSION['UserName'];
} elseif (!empty($_SESSION['ho_ten'])) {
    $_chatUserName = $_SESSION['ho_ten'];
}
$_chatGreeting = $_chatUserName
    ? 'Xin chào ' . htmlspecialchars($_chatUserName, ENT_QUOTES, 'UTF-8') . '! BookingOne có thể hỗ trợ gì cho bạn?'
    : 'Xin chào! BookingOne có thể hỗ trợ gì cho bạn?';
?>

<!-- ═══ COMPACT FLOATING CHAT WIDGET (48x48 bottom-right) ═══════════════════ -->
<div class="quick-chat-widget" id="quickChatWidget">

    <!-- Nút mở chat gọn 48x48 + tooltip khi hover/focus -->
    <button class="quick-chat-button" id="quickChatToggle" type="button"
            aria-label="Mở hộp thoại hỗ trợ BookingOne"
            aria-expanded="false"
            aria-controls="quickChatBox"
            title="Hỗ trợ trực tuyến">
        <span class="qcb-icon" aria-hidden="true"><i class="fa-solid fa-comment-dots"></i></span>
        <span class="qcb-tooltip" aria-hidden="true">Chat hỗ trợ</span>
        <span class="qcb-badge" id="qcbBadge" style="display:none" aria-hidden="true">1</span>
    </button>

    <!-- Box chat -->
    <div class="quick-chat-box" id="quickChatBox" role="dialog" aria-label="Hỗ trợ BookingOne" aria-hidden="true">

        <!-- Header -->
        <div class="quick-chat-header">
            <div class="qch-left">
                <div class="qch-avatar" aria-hidden="true"><i class="fa-solid fa-hotel"></i></div>
                <div class="qch-info">
                    <strong>Hỗ trợ BookingOne</strong>
                    <span class="qch-status"><i class="fa-solid fa-circle" aria-hidden="true"></i> Đang trực tuyến</span>
                </div>
            </div>
            <button class="qch-close" id="quickChatClose" type="button" aria-label="Đóng hộp thoại hỗ trợ">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>

        <!-- Body tin nhắn -->
        <div class="quick-chat-body" id="quickChatBody" aria-live="polite">
            <div class="quick-chat-message bot">
                <div class="qcm-avatar" aria-hidden="true"><i class="fa-solid fa-hotel"></i></div>
                <div class="qcm-bubble">
                    <p><?= $_chatGreeting ?></p>
                    <span class="qcm-time">Vừa xong</span>
                </div>
            </div>
        </div>

        <!-- Gợi ý câu hỏi nhanh -->
        <div class="quick-chat-suggestions" id="quickChatSuggestions">
            <button type="button" class="qcs-btn" data-msg="Tôi muốn tìm khách sạn"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Tìm khách sạn</button>
            <button type="button" class="qcs-btn" data-msg="Tôi muốn hỏi về đặt phòng"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i> Hỏi về đặt phòng</button>
            <button type="button" class="qcs-btn" data-msg="Tôi muốn hủy đặt phòng"><i class="fa-solid fa-ban" aria-hidden="true"></i> Hủy đặt phòng</button>
            <button type="button" class="qcs-btn" data-msg="Tôi muốn gia hạn phòng"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> Gia hạn phòng</button>
            <button type="button" class="qcs-btn" data-msg="Tôi muốn liên hệ khách sạn"><i class="fa-solid fa-comments" aria-hidden="true"></i> Liên hệ khách sạn</button>
        </div>

        <!-- Input -->
        <div class="quick-chat-input">
            <label for="quickChatInput" class="sr-only">Nhập tin nhắn hỗ trợ</label>
            <input type="text" id="quickChatInput" placeholder="Nhập tin nhắn..." autocomplete="off" maxlength="300">
            <button type="button" id="quickChatSend" aria-label="Gửi tin nhắn">
                <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
            </button>
        </div>

    </div><!-- /.quick-chat-box -->
</div><!-- /.quick-chat-widget -->

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    'use strict';
    var widget   = document.getElementById('quickChatWidget');
    var toggle   = document.getElementById('quickChatToggle');
    var box      = document.getElementById('quickChatBox');
    var closeBtn = document.getElementById('quickChatClose');
    var body     = document.getElementById('quickChatBody');
    var input    = document.getElementById('quickChatInput');
    var sendBtn  = document.getElementById('quickChatSend');
    var badge    = document.getElementById('qcbBadge');
    var suggs    = document.getElementById('quickChatSuggestions');

    if (!widget || !toggle || !box) return;

    var isOpen = false;

    function openChat() {
        isOpen = true;
        box.classList.add('open');
        box.setAttribute('aria-hidden', 'false');
        toggle.classList.add('active');
        toggle.setAttribute('aria-expanded', 'true');
        if (badge) badge.style.display = 'none';
        setTimeout(function () { if (input) input.focus(); }, 180);
        scrollBottom();
    }
    function closeChat() {
        isOpen = false;
        box.classList.remove('open');
        box.setAttribute('aria-hidden', 'true');
        toggle.classList.remove('active');
        toggle.setAttribute('aria-expanded', 'false');
    }

    toggle.addEventListener('click', function () {
        if (isOpen) closeChat(); else openChat();
    });
    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            closeChat();
            toggle.focus();
        });
    }

    document.addEventListener('click', function (e) {
        if (isOpen && !widget.contains(e.target)) closeChat();
    });

    function scrollBottom() {
        if (body) setTimeout(function () { body.scrollTop = body.scrollHeight; }, 50);
    }

    function addMessage(text, type) {
        var div = document.createElement('div');
        div.className = 'quick-chat-message ' + type;
        var now = new Date();
        var time = now.getHours() + ':' + String(now.getMinutes()).padStart(2, '0');
        if (type === 'bot') {
            div.innerHTML = '<div class="qcm-avatar" aria-hidden="true"><i class="fa-solid fa-hotel"></i></div>'
                + '<div class="qcm-bubble"><p>' + escHtml(text) + '</p><span class="qcm-time">' + time + '</span></div>';
        } else {
            div.innerHTML = '<div class="qcm-bubble"><p>' + escHtml(text) + '</p><span class="qcm-time">' + time + '</span></div>';
        }
        body.appendChild(div);
        scrollBottom();
    }

    function showTyping() {
        var div = document.createElement('div');
        div.className = 'quick-chat-message bot typing-indicator';
        div.id = 'qcTyping';
        div.innerHTML = '<div class="qcm-avatar" aria-hidden="true"><i class="fa-solid fa-hotel"></i></div>'
            + '<div class="qcm-bubble"><span class="typing-dots"><span></span><span></span><span></span></span></div>';
        body.appendChild(div);
        scrollBottom();
    }
    function hideTyping() {
        var t = document.getElementById('qcTyping');
        if (t) t.remove();
    }

    function autoReply(msg) {
        var m = msg.toLowerCase();
        if (m.includes('đặt phòng') || m.includes('dat phong'))
            return 'Bạn có thể tìm chỗ nghỉ, chọn hạng phòng và bấm "Xác nhận đặt phòng" để hoàn tất. Bạn cần hỗ trợ thêm thông tin nào không?';
        if (m.includes('hủy') || m.includes('huy'))
            return 'Bạn có thể vào mục "Đặt chỗ của tôi" để xem điều kiện hủy và gửi yêu cầu hủy phòng trực tiếp.';
        if (m.includes('gia hạn') || m.includes('gia han'))
            return 'Bạn có thể mở Chi tiết đặt phòng và chọn "Gia hạn phòng" nếu đơn đủ điều kiện.';
        if (m.includes('khách sạn') || m.includes('khach san') || m.includes('tìm') || m.includes('tim'))
            return 'Bạn có thể tìm chỗ nghỉ theo điểm đến, ngày nhận/trả phòng và số khách ngay trên thanh tìm kiếm.';
        if (m.includes('liên hệ') || m.includes('lien he') || m.includes('chat'))
            return 'Bạn có thể nhắn tin trực tiếp với khách sạn trong mục "Tin nhắn" sau khi đặt phòng.';
        if (m.includes('hoàn tiền') || m.includes('hoan tien'))
            return 'Yêu cầu hoàn tiền có thể gửi trong mục "Hoàn tiền" ở tài khoản của bạn. Thời gian xử lý thường 3–7 ngày làm việc.';
        if (m.includes('mật khẩu') || m.includes('mat khau') || m.includes('đăng nhập'))
            return 'Nếu quên mật khẩu, bạn vào trang Đăng nhập và chọn "Quên mật khẩu?" để đặt lại.';
        return 'Cảm ơn bạn đã liên hệ! Đội ngũ hỗ trợ BookingOne luôn sẵn sàng qua Hotline 1900 1234 hoặc mục Trung tâm hỗ trợ.';
    }

    function sendMessage(text) {
        text = text.trim();
        if (!text) return;
        if (suggs) suggs.style.display = 'none';
        addMessage(text, 'user');
        if (input) input.value = '';
        showTyping();
        setTimeout(function () {
            hideTyping();
            addMessage(autoReply(text), 'bot');
        }, 550);
    }

    if (sendBtn) sendBtn.addEventListener('click', function () { sendMessage(input ? input.value : ''); });
    if (input) input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(input.value); }
    });

    document.querySelectorAll('.qcs-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            sendMessage(btn.dataset.msg || btn.textContent);
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && isOpen) {
            closeChat();
            toggle.focus();
        }
    });

    function escHtml(str) {
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
})();
</script>
