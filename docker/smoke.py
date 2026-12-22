import base64
import hashlib
import http.cookiejar
import json
import os
import re
import secrets
import urllib.error
import urllib.parse
import urllib.request


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def new_opener():
    return urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


opener = new_opener()
base = os.environ.get("EOAS_DEMO_URL", "http://127.0.0.1:8399")
resource = base + "/mcp/content"
callback = "http://127.0.0.1:8390/callback"


def request(url, data=None, headers=None, status=200, browser=None):
    headers = dict(headers or {})
    if isinstance(data, dict):
        data = urllib.parse.urlencode(data, doseq=True).encode()
        headers.setdefault("Content-Type", "application/x-www-form-urlencoded")
    req = urllib.request.Request(url, data=data, headers=headers)
    try:
        response = (browser or opener).open(req, timeout=20)
    except urllib.error.HTTPError as error:
        response = error
    body = response.read().decode()
    assert response.status == status, (url.split('?')[0], response.status, status)
    return response.headers, body


def sign_in(browser):
    request(base + "/manager/", browser=browser)
    request(base + "/manager/?a=0", {"username": "admin", "password": "eoas-demo-local", "ajax": "1"},
            {"X-Requested-With": "XMLHttpRequest", "Referer": base + "/manager/", "Origin": base}, browser=browser)


def scope_set(headers):
    return set(re.search(r'scope="([^"]*)"', headers["WWW-Authenticate"]).group(1).split())


def rpc(method, params, token=None, status=200):
    headers = {"Content-Type": "application/json", "Accept": "application/json"}
    if token:
        headers["Authorization"] = "Bearer " + token
    return request(resource, json.dumps({"jsonrpc": "2.0", "id": 1, "method": method, "params": params}).encode(), headers, status)


headers, _ = rpc("tools/list", {}, status=401)
metadata_url = re.search(r'resource_metadata="([^"]+)"', headers["WWW-Authenticate"]).group(1)
metadata = json.loads(request(metadata_url)[1])
assert metadata["resource"] == resource and metadata["authorization_servers"] == [base]
server = json.loads(request(base + "/.well-known/oauth-authorization-server")[1])
assert set(metadata["scopes_supported"]) | {"offline_access"} == set(server["scopes_supported"])
assert "offline_access" not in metadata["scopes_supported"]
assert server["issuer"] == base and server["code_challenge_methods_supported"] == ["S256"]

verifier = secrets.token_urlsafe(48)
challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
state = secrets.token_urlsafe(16)
query = {"client_id": "demo", "redirect_uri": callback, "response_type": "code", "resource": resource,
         "scope": "mcp:read mcp:call", "code_challenge_method": "S256", "code_challenge": challenge, "state": state}
authorize = server["authorization_endpoint"] + "?" + urllib.parse.urlencode(query)
assert "Sign in to Evolution CMS" in request(authorize)[1]
sign_in(opener)
page = request(authorize)[1]
nonce = re.search(r'name="nonce" value="([a-f0-9]+)"', page)
assert nonce, "Evo manager session did not reach the OAuth consent page"
request(authorize, {"nonce": "bad", "decision": "allow"}, status=400)
page = request(authorize)[1]
nonce = re.search(r'name="nonce" value="([a-f0-9]+)"', page).group(1)
headers, _ = request(authorize, {"nonce": nonce, "decision": "allow", "scopes[]": ["mcp:read", "mcp:call"]}, status=302)
returned = urllib.parse.parse_qs(urllib.parse.urlparse(headers["Location"]).query)
assert returned["state"] == [state] and returned["iss"] == [base]

payload = {"client_id": "demo", "grant_type": "authorization_code", "code": returned["code"][0],
           "redirect_uri": callback, "code_verifier": verifier, "resource": resource}
token_endpoint = server["token_endpoint"]
assert json.loads(request(token_endpoint, {**payload, "code_verifier": "invalid"}, status=400)[1])["error"] == "invalid_grant"
tokens = json.loads(request(token_endpoint, payload)[1])
token = tokens["access_token"]
assert json.loads(rpc("initialize", {"protocolVersion": "2025-06-18", "capabilities": {},
                                    "clientInfo": {"name": "oauth-demo", "version": "1"}}, token)[1])["result"]
assert any(tool["name"] == "evo.content.get" for tool in json.loads(rpc("tools/list", {}, token)[1])["result"]["tools"])
read = json.loads(rpc("tools/call", {"name": "evo.content.get", "arguments": {"id": 1}}, token)[1])
assert read.get("result") and not read["result"].get("isError"), "Read tool failed"
scope_headers, _ = rpc("tools/call", {"name": "evo.write.cache.clear", "arguments": {}}, token, status=403)
assert 'error="insufficient_scope"' in scope_headers["WWW-Authenticate"]
assert scope_set(scope_headers) == {"mcp:read", "mcp:call", "mcp:write"}, scope_headers["WWW-Authenticate"]

refresh = {"client_id": "demo", "grant_type": "refresh_token", "refresh_token": tokens["refresh_token"], "resource": resource}
rotated = json.loads(request(token_endpoint, refresh)[1])
rpc("tools/list", {}, rotated["access_token"])
assert json.loads(request(token_endpoint, refresh, status=400)[1])["error"] == "invalid_grant"
rpc("tools/list", {}, rotated["access_token"], status=401)

query.update(client_id="demo-confidential", scope="mcp:read mcp:call mcp:write")
authorize = server["authorization_endpoint"] + "?" + urllib.parse.urlencode(query)
page = request(authorize)[1]
nonce = re.search(r'name="nonce" value="([a-f0-9]+)"', page).group(1)
headers, _ = request(authorize, {"nonce": nonce, "decision": "allow", "scopes[]": ["mcp:read", "mcp:call", "mcp:write"]}, status=302)
confidential_code = urllib.parse.parse_qs(urllib.parse.urlparse(headers["Location"]).query)["code"][0]
payload.update(client_id="demo-confidential", code=confidential_code)
assert json.loads(request(token_endpoint, payload, status=401)[1])["error"] == "invalid_client"
confidential = json.loads(request(token_endpoint, {**payload, "client_secret": "eoas-local-fixture-secret"})[1])
write = json.loads(rpc("tools/call", {"name": "evo.write.cache.clear", "arguments": {}},
                       confidential["access_token"])[1])
assert write.get("result", {}).get("structuredContent", {}).get("item") == {"cleared": True}, ("Write tool failed", write)
basic = base64.b64encode(b"demo-confidential:eoas-local-fixture-secret").decode()
rotated_confidential = json.loads(request(token_endpoint, {"grant_type": "refresh_token", "resource": resource,
    "refresh_token": confidential["refresh_token"]}, {"Authorization": "Basic " + basic})[1])
rpc("tools/list", {}, rotated_confidential["access_token"])
request(server["revocation_endpoint"], {"token": rotated_confidential["refresh_token"]}, {"Authorization": "Basic " + basic})
rpc("tools/list", {}, rotated_confidential["access_token"], status=401)
print("OAuth discovery, Evo login, consent, PKCE, MCP list/read/cache clear, scope denial, refresh replay and revocation passed")

# Everything below runs as the signed-in manager, with clients that the site configuration does not know.
stand_callback = "http://127.0.0.1:8390/callback"
chat_callback = "https://chatgpt.com/connector_platform_oauth_redirect"
document_id = "http://127.0.0.1/assets/eoas-demo-client.json"
MCP_SCOPES = ["mcp:read", "mcp:call", "mcp:write"]


def authorize_url(client_id, redirect, scope, challenge, state, target=None):
    query = {"client_id": client_id, "redirect_uri": redirect, "response_type": "code", "resource": target or resource,
             "scope": scope, "code_challenge_method": "S256", "code_challenge": challenge, "state": state}
    return server["authorization_endpoint"] + "?" + urllib.parse.urlencode(query)


def pkce():
    verifier = secrets.token_urlsafe(48)
    return verifier, base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")


def checkboxes(page):
    return {value: "checked" in tag for tag, value in re.findall(r'(<input type="checkbox" name="scopes\[\]" value="([^"]+)"[^>]*>)', page)}


def approve(client_id, redirect, scopes, requested="mcp:read mcp:call mcp:write", browser=None, target=None):
    """Signs the manager's approval and returns the code with its PKCE verifier."""
    verifier, challenge = pkce()
    state = secrets.token_urlsafe(8)
    url = authorize_url(client_id, redirect, requested, challenge, state, target)
    page = request(url, browser=browser)[1]
    offered = checkboxes(page)
    assert set(MCP_SCOPES) <= set(offered), offered
    assert offered["mcp:read"] and offered["mcp:call"] and not offered["mcp:write"], ("Defaults are ticked", offered)
    nonce = re.search(r'name="nonce" value="([a-f0-9]+)"', page).group(1)
    headers, _ = request(url, {"nonce": nonce, "decision": "allow", "scopes[]": scopes}, status=302, browser=browser)
    returned = urllib.parse.parse_qs(urllib.parse.urlparse(headers["Location"]).query)
    assert returned["state"] == [state] and headers["Location"].startswith(redirect + "?"), headers["Location"]
    return returned["code"][0], verifier


def exchange(client_id, code, verifier, redirect, headers=None, extra=None):
    form = {"grant_type": "authorization_code", "code": code, "code_verifier": verifier, "redirect_uri": redirect, "resource": resource}
    if not headers:
        form["client_id"] = client_id
    return json.loads(request(token_endpoint, {**form, **(extra or {})}, headers)[1])


def refused_authorization(client_id, redirect, scope="mcp:read"):
    _, challenge = pkce()
    page = request(authorize_url(client_id, redirect, scope, challenge, "s"), status=400)[1]
    assert 'name="nonce"' not in page


# Trailing slashes: sites that end their addresses with one.
for path in ("/.well-known/oauth-authorization-server/", "/.well-known/oauth-protected-resource/mcp/content/", "/oauth/resource/mcp/content/"):
    assert json.loads(request(base + path)[1]), path
_, challenge = pkce()
slash = authorize_url("demo", callback, "mcp:read", challenge, "s", resource + "/").replace("/oauth/authorize?", "/oauth/authorize/?")
assert 'name="nonce"' in request(slash)[1], "Authorization with trailing slashes"

# Manager forms.
def form_token(page):
    return re.search(r'name="_token" value="([^"]+)"', page).group(1)


def manager_post(url, data, status=302):
    """A browser form: the manager only accepts it from its own pages."""
    return request(url, data, {"Referer": url, "Origin": base}, status)


access = base + "/manager/eoas/access"


def set_app(key, enabled):
    """Submits the page as it is shown, with only this switch changed."""
    page = request(access)[1]
    shown = "1" if re.search(r'name="enabled\[%s\]" value="1" checked' % key, page) else "0"
    form = {"_token": form_token(page), "shown[%s]" % key: shown}
    if enabled:
        form["enabled[%s]" % key] = "1"
    manager_post(access, form)
app_key = re.search(r'name="shown\[(custom-[a-f0-9]+)\]"', request(access)[1]).group(1)
set_app(app_key, True)


# Dynamic registration: only callbacks of one enabled application.
def register(body, status=201):
    return json.loads(request(server["registration_endpoint"], json.dumps(body).encode(), {"Content-Type": "application/json"}, status)[1])


for uris in (["https://evil.example.test/cb"], [chat_callback, "https://claude.ai/api/mcp/auth_callback"], [chat_callback + "/x"],
             ["http://127.0.0.1:9/cb"], ["http://127.0.0.1:8390/callback/"]):
    assert register({"client_name": "Intruder", "redirect_uris": uris}, 400)["error"] == "invalid_redirect_uri", uris
dcr = register({"client_name": "ChatGPT <b>Bank</b>", "redirect_uris": [chat_callback], "token_endpoint_auth_method": "client_secret_basic"})
dcr_basic = {"Authorization": "Basic " + base64.b64encode((dcr["client_id"] + ":" + dcr["client_secret"]).encode()).decode()}
refused_authorization(dcr["client_id"], "https://chatgpt.com/connector_platform_oauth_redirect/other")
refused_authorization(dcr["client_id"], "https://evil.example.test/cb")
code, verifier = approve(dcr["client_id"], chat_callback, ["mcp:read", "mcp:call", "mcp:write"])
request(token_endpoint, {"grant_type": "authorization_code", "code": code, "code_verifier": verifier, "redirect_uri": chat_callback,
                         "resource": resource}, {"Authorization": "Basic " + base64.b64encode((dcr["client_id"] + ":wrong").encode()).decode()}, status=401)
code, verifier = approve(dcr["client_id"], chat_callback, ["mcp:read", "mcp:call", "mcp:write"])
dcr_tokens = exchange(dcr["client_id"], code, verifier, chat_callback, dcr_basic)
assert set(dcr_tokens["scope"].split()) == set(MCP_SCOPES), dcr_tokens
write = json.loads(rpc("tools/call", {"name": "evo.write.cache.clear", "arguments": {}}, dcr_tokens["access_token"])[1])
assert write.get("result", {}).get("structuredContent", {}).get("item") == {"cleared": True}, ("DCR write failed", write)

# The stand serves a client document and an application for it, so that a CIMD client needs no configuration.
code, verifier = approve(document_id, stand_callback, ["mcp:read", "mcp:call"])
cimd_tokens = exchange(document_id, code, verifier, stand_callback)
assert cimd_tokens["scope"] == "mcp:read mcp:call", cimd_tokens
rpc("tools/list", {}, cimd_tokens["access_token"])
refused_authorization(document_id, "http://127.0.0.1:8390/other")
refused_authorization(document_id + "?x=1", stand_callback)
refused_authorization("http://127.0.0.1/assets/missing.json", stand_callback)

# No write permission was ticked: the call is refused and the challenge keeps what was granted.
denied, _ = rpc("tools/call", {"name": "evo.write.cache.clear", "arguments": {}}, cimd_tokens["access_token"], status=403)
assert 'error="insufficient_scope"' in denied["WWW-Authenticate"] and scope_set(denied) == set(MCP_SCOPES), denied["WWW-Authenticate"]

# Switching the application off stops its live token at once; switching it on restores it.
page = request(access)[1]
manager_post(access, {"_token": "wrong", "shown[%s]" % app_key: "1"}, 403)
manager_post(access, {"shown[%s]" % app_key: "1"}, 403)
set_app(app_key, True)
rpc("tools/list", {}, cimd_tokens["access_token"])
assert "name=\"enabled[%s]\"" % app_key in page
set_app(app_key, False)
rpc("tools/list", {}, cimd_tokens["access_token"], status=401)
refused_authorization(document_id, stand_callback)
page = request(access)[1]
assert "enabled[%s]" % app_key in page
set_app(app_key, True)
rpc("tools/list", {}, cimd_tokens["access_token"])

# Manager pages with the real middleware: manual client, connection list, disconnect.
tokens_page = base + "/manager/emcp/tokens"
page = request(tokens_page)[1]
assert dcr["client_id"] not in page and "Stand document app" in page
owned = set(re.findall(r'name="client_id" value="(manual-[a-f0-9]+)"', page))
manager_post(tokens_page + "/clients", {"_token": form_token(page), "app": "gemini", "callback": "", "name": "Gemini smoke"})
page = request(tokens_page)[1]
created = set(re.findall(r'name="client_id" value="(manual-[a-f0-9]+)"', page)) - owned
assert len(created) == 1 and "Client created" in page, "The new manual client is listed"
manual_id = created.pop()
assert "Client created" not in request(tokens_page)[1], "The notice is shown once"
manual = request(access)[1]
assert manual_id in manual, "The administrator sees the manual client"
manager_post(tokens_page + "/clients/delete", {"_token": form_token(page), "client_id": manual_id})
assert manual_id not in request(tokens_page)[1] and manual_id not in request(access)[1]

page = request(tokens_page)[1]
families = re.findall(r"/connections/([a-f0-9]{64})/revoke", page)
assert len(families) >= 2, "Connections of the manager are listed"
for family in families:
    manager_post(tokens_page + "/connections/" + family + "/revoke", {"_token": form_token(page)})
    page = request(tokens_page)[1]
assert not re.findall(r"/connections/([a-f0-9]{64})/revoke", page)
rpc("tools/list", {}, dcr_tokens["access_token"], status=401)
rpc("tools/list", {}, cimd_tokens["access_token"], status=401)
assert json.loads(request(token_endpoint, {"grant_type": "refresh_token", "refresh_token": cimd_tokens["refresh_token"], "client_id": document_id,
                                           "resource": resource}, status=400)[1])["error"] == "invalid_grant"

# Returning to the approval after the manager login.
browser = new_opener()
verifier, challenge = pkce()
url = authorize_url("demo", callback, "mcp:read", challenge, "return-state")
assert "Sign in to Evolution CMS" in request(url, browser=browser)[1]
headers, _ = request(url, {"decision": "sign_in"}, status=302, browser=browser)
assert headers["Location"].rstrip("/").endswith("/manager")
sign_in(browser)
headers, _ = request(base + "/manager/", status=302, browser=browser)
assert headers["Location"] == url, headers["Location"]
assert 'name="nonce"' in request(headers["Location"], browser=browser)[1]
assert "Location" not in request(base + "/manager/", browser=browser, status=200)[0]

print("Dynamic registration, client documents, disabled application, permission choice, manager pages and sign-in return passed")
