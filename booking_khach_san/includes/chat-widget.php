<?php
// includes/chat-widget.php – Chat nhanh cố định góc phải dưới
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

<!-- ═══ CHAT WIDGET ══════════════════════════════════════════════════════════ -->
<div class="quick-chat-widget" id="quickChatWidget">

    <!-- Nút mở chat -->
    <button class="quick-chat-button" id="quickChatToggle" type="button" aria-label="Chat hỗ trợ">
        <span class="qcb-icon"><i class="fa-solid fa-comment-dots"></i></span>
        <span class="qcb-text">Chat hỗ trợ</span>
        <span class="qcb-badge" id="qcbBadge" style="display:none">1</span>
    </button>

    <!-- Box chat -->
    <div class="quick-chat-box" id="quickChatBox" aria-hidden="true">

        <!-- Header -->
        <div class="quick-chat-header">
            <div class="qch-left">
                <div class="qch-avatar"><i class="fa-solid fa-hotel"></i></div>
                <div class="qch-info">
                    <strong>Hỗ trợ BookingOne</strong>
                    <span class="qch-status"><i class="fa-solid fa-circle"></i> Đang online</span>
                </div>
            </div>
            <button class="qch-close" id="quickChatClose" type="button" aria-label="Đóng">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <!-- Body tin nhắn -->
        <div class="quick-chat-body" id="quickChatBody">
            <!-- Tin chào tự động -->
            <div class="quick-chat-message bot">
                <div class="qcm-avatar"><i class="fa-solid fa-hotel"></i></div>
                <div class="qcm-bubble">
                    <p><?= $_chatGreeting ?></p>
                    <span class="qcm-time">Vừa xong</span>
                </div>
            </div>
        </div>

        <!-- Gợi ý câu hỏi nhanh -->
        <div class="quick-chat-suggestions" id="quickChatSuggestions">
            <button type="button" class="qcs-btn" data-msg="Tôi muốn tìm khách sạn">🔍 Tìm khách sạn</button>
            <button type="button" class="qcs-btn" data-msg="Tôi muốn hỏi về đặt phòng">📋 Hỏi về đặt phòng</button>
            <button type="button" class="qcs-btn" data-msg="Tôi muốn hủy đặt phòng">❌ Hủy đặt phòng</button>
            <button type="button" class="qcs-btn" data-msg="Tôi muốn gia hạn phòng">📅 Gia hạn phòng</button>
            <button type="button" class="qcs-btn" data-msg="Tôi muốn liên hệ khách sạn">💬 Liên hệ khách sạn</button>
        </div>

        <!-- Input -->
        <div class="quick-chat-input">
            <input type="text" id="quickChatInput" placeholder="Nhập tin nhắn..." autocomplete="off" maxlength="300">
            <button type="button" id="quickChatSend" aria-label="Gửi">
                <i class="fa-solid fa-paper-plane"></i>
            </button>
        </div>

    </div><!-- /.quick-chat-box -->
</div><!-- /.quick-chat-widget -->

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var widget   = document.getElementById('quickChatWidget');
    var toggle   = document.getElementById('quickChatToggle');
    var box      = document.getElementById('quickChatBox');
    var closeBtn = document.getElementById('quickChatClose');
    var body     = document.getElementById('quickChatBody');
    var input    = document.getElementById('quickChatInput');
    var sendBtn  = document.getElementById('quickChatSend');
    var badge    = document.getElementById('qcbBadge');
    var suggs    = document.getElementById('quickChatSuggestions');

    if (!widget) return;

    var isOpen = false;

    // Mở/đóng box
    function openChat() {
        isOpen = true;
        box.classList.add('open');
        box.setAttribute('aria-hidden', 'false');
        toggle.classList.add('active');
        if (badge) badge.style.display = 'none';
        setTimeout(function () { if (input) input.focus(); }, 200);
        scrollBottom();
    }
    function closeChat() {
        isOpen = false;
        box.classList.remove('open');
        box.setAttribute('aria-hidden', 'true');
        toggle.classList.remove('active');
    }

    toggle.addEventListener('click', function () {
        isOpen ? closeChat() : openChat();
    });
    if (closeBtn) closeBtn.addEventListener('click', closeChat);

    // Đóng khi click ngoài
    document.addEventListener('click', function (e) {
        if (isOpen && !widget.contains(e.target)) closeChat();
    });

    // Scroll xuống cuối
    function scrollBottom() {
        if (body) setTimeout(function () { body.scrollTop = body.scrollHeight; }, 50);
    }

    // Thêm tin nhắn
    function addMessage(text, type) {
        var div = document.createElement('div');
        div.className = 'quick-chat-message ' + type;
        var now = new Date();
        var time = now.getHours() + ':' + String(now.getMinutes()).padStart(2, '0');
        if (type === 'bot') {
            div.innerHTML = '<div class="qcm-avatar"><i class="fa-solid fa-hotel"></i></div>'
                + '<div class="qcm-bubble"><p>' + escHtml(text) + '</p><span class="qcm-time">' + time + '</span></div>';
        } else {
            div.innerHTML = '<div class="qcm-bubble"><p>' + escHtml(text) + '</p><span class="qcm-time">' + time + '</span></div>';
        }
        body.appendChild(div);
        scrollBottom();
    }

    // Typing indicator
    function showTyping() {
        var div = document.createElement('div');
        div.className = 'quick-chat-message bot typing-indicator';
        div.id = 'qcTyping';
        div.innerHTML = '<div class="qcm-avatar"><i class="fa-solid fa-hotel"></i></div>'
            + '<div class="qcm-bubble"><span class="typing-dots"><span></span><span></span><span></span></span></div>';
        body.appendChild(div);
        scrollBottom();
    }
    function hideTyping() {
        var t = document.getElementById('qcTyping');
        if (t) t.remove();
    }

    // Auto reply
    function autoReply(msg) {
        var m = msg.toLowerCase();
        if (m.includes('đặt phòng') || m.includes('dat phong'))
            return 'Bạn có thể tìm khách sạn, chọn phòng và bấm "Xác nhận đặt phòng" để hoàn tất. Cần hỗ trợ thêm không?';
        if (m.includes('hủy') || m.includes('huy'))
            return 'Bạn có thể vào "Đặt chỗ của tôi" để xem và hủy đơn nếu đơn còn đủ điều kiện hủy.';
        if (m.includes('gia hạn') || m.includes('gia han'))
            return 'Bạn có thể mở Chi tiết đặt phòng và chọn "Gia hạn phòng" nếu đơn đủ điều kiện.';
        if (m.includes('khách sạn') || m.includes('khach san') || m.includes('tìm') || m.includes('tim'))
            return 'Bạn có thể tìm khách sạn theo điểm đến, ngày nhận phòng và số khách trên thanh tìm kiếm ở trang chủ.';
        if (m.includes('liên hệ') || m.includes('lien he') || m.includes('chat'))
            return 'Bạn có thể chat trực tiếp với khách sạn trong mục "Tin nhắn" sau khi đặt phòng.';
        if (m.includes('hoàn tiền') || m.includes('hoan tien'))
            return 'Yêu cầu hoàn tiền có thể gửi trong mục "Hoàn tiền" ở tài khoản của bạn. Chúng tôi xử lý trong 3-7 ngày làm việc.';
        if (m.includes('mật khẩu') || m.includes('mat khau') || m.includes('đăng nhập'))
            return 'Nếu quên mật khẩu, bạn vào trang Đăng nhập và bấm "Quên mật khẩu?" để đặt lại.';
        return 'Cảm ơn bạn đã liên hệ! Nhân viên hỗ trợ sẽ phản hồi trong thời gian sớm nhất. Hotline: 1900 1234.';
    }

    // Gửi tin nhắn
    function sendMessage(text) {
        text = text.trim();
        if (!text) return;
        // Ẩn gợi ý sau lần gửi đầu
        if (suggs) suggs.style.display = 'none';
        addMessage(text, 'user');
        if (input) input.value = '';
        showTyping();
        setTimeout(function () {
            hideTyping();
            addMessage(autoReply(text), 'bot');
        }, 600 + Math.random() * 400);
    }

    if (sendBtn) sendBtn.addEventListener('click', function () { sendMessage(input ? input.value : ''); });
    if (input) input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(input.value); }
    });

    // Câu hỏi nhanh
    document.querySelectorAll('.qcs-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            sendMessage(btn.dataset.msg || btn.textContent);
        });
    });

    // Escape đóng
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && isOpen) closeChat();
    });

    // Escape HTML
    function escHtml(str) {
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    // Hiện badge sau 3 giây nếu chưa mở
    setTimeout(function () {
        if (!isOpen && badge) badge.style.display = 'flex';
    }, 3000);

})();
</script>
