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


opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
base = os.environ.get("EOAS_DEMO_URL", "http://127.0.0.1:8399")
resource = base + "/mcp/content"
callback = "http://127.0.0.1:8390/callback"


def request(url, data=None, headers=None, status=200):
    headers = dict(headers or {})
    if isinstance(data, dict):
        data = urllib.parse.urlencode(data, doseq=True).encode()
        headers.setdefault("Content-Type", "application/x-www-form-urlencoded")
    req = urllib.request.Request(url, data=data, headers=headers)
    try:
        response = opener.open(req, timeout=20)
    except urllib.error.HTTPError as error:
        response = error
    body = response.read().decode()
    assert response.status == status, (url.split('?')[0], response.status, status)
    return response.headers, body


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
assert server["issuer"] == base and server["code_challenge_methods_supported"] == ["S256"]

verifier = secrets.token_urlsafe(48)
challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
state = secrets.token_urlsafe(16)
query = {"client_id": "demo", "redirect_uri": callback, "response_type": "code", "resource": resource,
         "scope": "mcp:read mcp:call", "code_challenge_method": "S256", "code_challenge": challenge, "state": state}
authorize = server["authorization_endpoint"] + "?" + urllib.parse.urlencode(query)
assert "Sign in to Evolution CMS" in request(authorize)[1]
request(base + "/manager/")
_, login = request(base + "/manager/?a=0", {"username": "admin", "password": "eoas-demo-local", "ajax": "1"},
                   {"X-Requested-With": "XMLHttpRequest", "Referer": base + "/manager/", "Origin": base})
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
