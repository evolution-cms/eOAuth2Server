"""Exercise the consent form in Chromium against the local Docker demo."""
import base64
import hashlib
import os
import secrets
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlencode, urlsplit

from playwright.sync_api import TimeoutError as PlaywrightTimeoutError, sync_playwright

issuer = "http://127.0.0.1:" + str(int(os.environ.get("EOAS_DEMO_PORT", "8399")))
resource = issuer + "/mcp/content"
callback = "http://localhost:8390/callback"


class Callback(BaseHTTPRequestHandler):
    """Serve a confirmation on the client origin without logging the callback query."""

    def log_message(self, *args):
        # The request URL contains a single-use code.
        pass

    def do_GET(self):
        if urlsplit(self.path).path != "/callback":
            self.send_error(404)
            return
        self.send_response(200)
        self.send_header("Content-Type", "text/plain")
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(b"Callback received")


def decide(page, client, decision):
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    state = secrets.token_urlsafe(16)
    query = urlencode({
        "client_id": "demo", "response_type": "code", "redirect_uri": callback, "resource": resource,
        "scope": "mcp:read mcp:call", "state": state, "code_challenge_method": "S256", "code_challenge": challenge,
    })
    page.goto(issuer + "/oauth/authorize?" + query)
    page.locator(f'button[name="decision"][value="{decision}"]').click()

    # A 302 alone also passes when Chromium blocks the form's cross-origin redirect.
    try:
        page.get_by_text("Callback received", exact=True).wait_for(timeout=5000)
    except PlaywrightTimeoutError:
        raise AssertionError(f"Chromium did not reach the callback after {decision}") from None
    assert page.url.split("?", 1)[0] == callback
    fields = parse_qs(urlsplit(page.url).query, keep_blank_values=True)
    assert fields["state"] == [state] and fields["iss"] == [issuer]
    if decision == "deny":
        assert fields["error"] == ["access_denied"] and "code" not in fields
        return

    assert "error" not in fields and len(fields["code"]) == 1
    response = client.post(issuer + "/oauth/token", form={
        "client_id": "demo", "grant_type": "authorization_code", "code": fields["code"][0],
        "redirect_uri": callback, "resource": resource, "code_verifier": verifier,
    })
    assert response.status == 200, "The client could not redeem the authorization code"
    tokens = response.json()
    assert tokens["access_token"]
    revoked = client.post(issuer + "/oauth/revoke", form={
        "client_id": "demo", "token": tokens["refresh_token"],
    })
    assert revoked.status == 200


def run(playwright):
    with playwright.chromium.launch() as browser:
        page = browser.new_page()
        page.request.get(issuer + "/manager/")
        login = page.request.post(issuer + "/manager/?a=0", form={
            "username": "admin", "password": "eoas-demo-local", "ajax": "1",
        }, headers={"X-Requested-With": "XMLHttpRequest", "Referer": issuer + "/manager/", "Origin": issuer})
        assert login.text().startswith("Location:"), "Demo manager sign-in failed"
        client = playwright.request.new_context()
        for decision in ("allow", "deny"):
            decide(page, client, decision)
            print(f"Chromium {browser.version} reached the client after {decision}")
        client.dispose()


with ThreadingHTTPServer(("127.0.0.1", 8390), Callback) as server, sync_playwright() as playwright:
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        run(playwright)
    finally:
        server.shutdown()
