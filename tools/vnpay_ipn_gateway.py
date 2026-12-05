"""
BookingOne — Isolated VNPay Sandbox Callback Gateway (127.0.0.1:8090)
Chỉ cho phép duy nhất GET /BookingOne/vnpay-ipn.php và GET /BookingOne/vnpay-return.php đi qua HTTPS Tunnel.
Chặn tuyệt đối (403) phpMyAdmin, /admin/, /.env, backups và mọi đường dẫn khác trước khi chạm tới Apache.
"""
import http.server
import socketserver
import urllib.error
import urllib.parse
import urllib.request

LISTEN_HOST = "127.0.0.1"
LISTEN_PORT = 8090
APACHE_BASE = "http://127.0.0.1:80"
ALLOWED_PATHS = {"/BookingOne/vnpay-ipn.php", "/BookingOne/vnpay-return.php"}


class IsolatedVnpayGatewayHandler(http.server.BaseHTTPRequestHandler):
    server_version = "BookingOneIPNGateway/1.0"

    def log_message(self, fmt, *args):
        # Không ghi query string nhạy cảm ra log
        pass

    def _deny(self, code=403, msg="403 Forbidden: Isolated VNPay IPN Tunnel Gateway"):
        body = msg.encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "text/plain; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        parsed = urllib.parse.urlsplit(self.path)
        if parsed.path not in ALLOWED_PATHS:
            return self._deny(403)

        target_url = APACHE_BASE + parsed.path + (("?" + parsed.query) if parsed.query else "")
        req = urllib.request.Request(
            target_url,
            method="GET",
            headers={
                "Host": "localhost",
                "X-Forwarded-For": self.headers.get("CF-Connecting-IP")
                or self.headers.get("X-Forwarded-For")
                or "203.0.113.1",
                "X-Forwarded-Proto": "https",
            },
        )
        try:
            with urllib.request.urlopen(req, timeout=15) as resp:
                data = resp.read()
                self.send_response(resp.status)
                ct = resp.headers.get("Content-Type", "application/json; charset=utf-8")
                self.send_header("Content-Type", ct)
                loc = resp.headers.get("Location")
                if loc:
                    self.send_header("Location", loc)
                self.send_header("Content-Length", str(len(data)))
                self.end_headers()
                self.wfile.write(data)
        except urllib.error.HTTPError as he:
            data = he.read()
            self.send_response(he.code)
            self.send_header("Content-Type", he.headers.get("Content-Type", "text/html; charset=utf-8"))
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)
        except Exception:
            self._deny(502, "502 Bad Gateway")

    def do_POST(self):
        self._deny(405, "405 Method Not Allowed")


class ReusableTCPServer(socketserver.ThreadingMixIn, socketserver.TCPServer):
    allow_reuse_address = True


if __name__ == "__main__":
    with ReusableTCPServer((LISTEN_HOST, LISTEN_PORT), IsolatedVnpayGatewayHandler) as httpd:
        print(f"IPN Gateway listening on http://{LISTEN_HOST}:{LISTEN_PORT}", flush=True)
        httpd.serve_forever()
