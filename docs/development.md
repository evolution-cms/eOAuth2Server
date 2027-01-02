# Development

## Demo stand

Point `EMCP_SOURCE` at the eMCP OAuth checkout. Run `docker.exe compose -f docker/compose.yaml up --build -d` from this repository and wait for Evo to finish the initial install. The demo manager is available at `http://127.0.0.1:8399/manager/`. Run `python docker/smoke.py` to exercise login, consent, discovery, PKCE, MCP calls, scope enforcement, refresh rotation, dynamic registration, a client document, switching an application off, the manager pages and the return to the approval. The stand adds an application whose client document it serves itself on loopback. `smoke.py` needs `EOAS_DEMO_URL` when the port is not 8399.

## Consent redirects in Chromium

The HTTP smoke test checks the redirect response. Chromium also applies the approval page's
`form-action` policy while following it. To verify that the browser reaches the client after
both approval and denial, run these commands in a Python virtual environment with the demo running:

```sh
python -m pip install playwright==1.56.0
python -m playwright install --only-shell chromium
python docker/consent_browser.py
```

The test starts a local callback server on port 8390. The issuer uses `127.0.0.1` and the client
uses `localhost` so their cookies stay separate. Set `EOAS_DEMO_PORT` if the issuer uses a port
other than 8399. For an existing demo, make sure its `demo` client lists
`http://localhost:8390/callback` as in [demo-config.php](../docker/demo-config.php).

## Unit tests

Run the unit tests with `EVO_CORE_AUTOLOAD` pointing at the demo installation's Composer autoloader: execute `composer test`, or a single file such as `php tests/CredentialsTest.php`.

## Databases

The OAuth integration workflow tests the checked-out OAuth server against fixed Evo and eMCP commits on MySQL 8.0, MySQL 8.4, and MariaDB 10.11. To reproduce a database run, check out the eMCP commit specified in the workflow, set `EMCP_SOURCE` to that checkout and set `EOAS_TEST_DB_IMAGE` (for example, `mysql:8.4`). For MariaDB, also set `EOAS_TEST_DB_DRIVER=mariadb`. Use a fresh Compose project for each database.

```sh
docker.exe compose -p eoas-db -f docker/compose.yaml -f docker/compose.database.yaml up --build -d
# Once the demo responds, run the storage checks and then the HTTP flow.
docker.exe compose -p eoas-db -f docker/compose.yaml -f docker/compose.database.yaml exec -T -e EVO_CORE_AUTOLOAD=/var/www/html/core/vendor/autoload.php evo php /eoas/tests/CredentialsTest.php
python docker/smoke.py
```

## What was verified

- Checked on a Docker stand with Evolution CMS 3.5 and eMCP: discovery, sign-in to the manager and return to the approval page, PKCE, dynamic registration, a client ID metadata document served by the stand itself on loopback, refusal of a foreign callback, the permission choice, a refusal without `mcp:write`, a write after approval, switching an application off and on, creating and deleting a manual client, and disconnecting.
- The same unit and storage tests run on MySQL 8.0, 8.4 and MariaDB 10.11 in CI.
- Not verified: a real ChatGPT, Claude, Gemini, Perplexity, Grok, Copilot, Microsoft 365 Copilot, GitHub Copilot or Le Chat connection. The callbacks come from documentation, client documents or reports that may be out of date. A callback that is wrong shows up as an error page with the callback host.
