# eOAuth2Server
OAuth2 server enables connection for OAuth2 clients (such as AI chats, accounting sites, other Evo sites with aSocialAuth or similar OAuth2 client)

The Evolution CMS package is `evolution-cms/eoauth2server`.

OAuth authorization for Evolution CMS resources. An OAuth client can open a browser sign-in, request permission to access a resource, and make calls with the signed-in manager's permissions. eMCP is the first consumer.

This implementation supports predefined clients, client ID metadata documents and dynamic client registration for allowlisted applications, Authorization Code with S256 PKCE, refresh rotation and revocation. It uses opaque credentials with SHA-256 digests stored in the site's database.

On MySQL and MariaDB the tables require InnoDB. The migrations explicitly select it, and OAuth operations stop if the credentials table uses another engine. If a pre-release installation already has a table on another engine, ask the database administrator to convert it to InnoDB before rerunning the migration.

## Manager page

**Tools → OAuth access** in the manager needs the `settings` permission. It shows:

- whether `issuer` is set and matches the address of the site, and whether the discovery addresses answer. The browser of the administrator makes this check, not the server. The page also has the rewrite rules for Apache and nginx.
- the resource addresses to paste into a chat.
- the applications with a switch for each. Custom applications can be added and deleted.
- the manual clients of all managers, which can be deleted.

The issuer itself is only set in the configuration file. Every change is written to the system event log.

## Applications and dynamic registration

A chat can register itself at `POST /oauth/register` ([RFC 7591](https://www.rfc-editor.org/rfc/rfc7591)) when all its callback URLs belong to one enabled application. ChatGPT, Claude, Google Gemini, Perplexity, Grok, Microsoft Copilot, GitHub Copilot (VS Code) and Mistral Le Chat are built in and enabled by default. Any other callback is refused.

- Callbacks are compared byte for byte. Some applications allow one variable segment at the end of the path, but a client can only use the exact callbacks it registered.
- Disabling an application stops its clients at once: new sign-ins, refreshes and issued access tokens are refused until it is enabled again.
- Registered secrets are stored as password hashes. Clients that never complete a sign-in expire after 24 hours. Registration is limited to 20 requests an hour from one address.
- Clients from the site configuration take priority and do not depend on the application list.

## Client ID metadata documents

A chat can also use the HTTPS URL of its [client ID metadata document](https://datatracker.ietf.org/doc/draft-ietf-oauth-client-id-metadata-document/) as the `client_id`, without registering first. The URL must be on a document host of an enabled application. ChatGPT, Claude and GitHub Copilot (VS Code) have one.

- The server downloads the document only when a sign-in starts. The site needs the PHP cURL extension, DNS and direct outgoing HTTPS; proxy settings from the environment are ignored.
- The URL must not have a port, user info, a query or a fragment, and can have up to 191 characters. Hosts that resolve to any private or reserved address are refused, redirects are not followed, and a document can have up to 64 KB.
- The document must repeat its own URL as `client_id`, have a `client_name`, list a callback of the application and allow the token endpoint method `none`. These clients are public and use PKCE.
- The last valid copy is kept for 5 minutes to 24 hours, depending on the HTTP cache headers. If a later download fails, the server keeps using that copy and tries again after a minute. One address can cause 10 downloads a minute.
- For local development, `dev.allow_http_loopback` also allows `http://127.0.0.1` and `http://localhost` documents if an application lists that host.

## Approval and connections

The approval page shows every permission that the signed-in manager can grant for the resource. The default ones are ticked; permissions that the app asked for are only marked as requested. The token gets exactly what the manager ticked, and its `scope` says so.

- The page names the application from the allowlist and the host of the callback. The name that a client gives itself is shown separately as unverified.
- After signing in to the manager, the browser returns to the approval page. Only the query of a checked request is kept in the session, for 10 minutes, so the return address is always the site's own approval page.
- Each approval is a separate connection of one manager. Other managers, and other chats of the same manager, keep their own permissions and tokens.
- Credentials are removed 30 days after they expire.
- `ResourceRegistry::CHOOSES_SCOPES` says that the page works this way. A resource can check it before it offers scopes beyond its defaults: versions without it grant every requested scope that the manager may grant.
- `ResourceRegistry::addPage($label, $url, $visible)` links a manager page of the package from the **OAuth access** page, so the manager can go back to it. Label and URL may be `Stringable` and are read when the page is shown; `$visible` (a closure) hides the link from managers who may not open that page. Only `http(s)://` addresses and paths starting with `/` are linked.

Other packages can list and end connections:

```php
$connections = app(\EvolutionCMS\eOpenAuthServer\Connections::class);
$connections->forUser($userId);                 // list of arrays, newest first
$connections->revokeForUser($userId, $family);  // false if this manager has no such live connection
```

An entry has `family`, `client_id`, `app` (null for a client from the site configuration or a removed one), `app_name`, `host`, `resource`, `scopes`, `connected_at`, `last_used_at` (null if never used) and `expires_at`. Times are Unix timestamps. Connections of a disabled application are listed too.

## Manual clients

Some applications ask for a client ID and a secret instead of registering themselves. A manager creates such a client for personal use, like a token. Only its owner can approve access through it; any other manager gets `access_denied`, and codes and refresh tokens are checked against the owner again.

```php
$clients = app(\EvolutionCMS\eOpenAuthServer\ManualClients::class);
$clients->createForUser($userId, 'gemini');          // client_id, client_secret, created_at
$clients->forUser($userId);                          // list of arrays, newest first, without secrets
$clients->deleteForUser($userId, $clientId);         // also ends its connections; false if it is not this manager's client
```

`createForUser` also takes a list of callbacks and a name. Without callbacks it uses the exact ones of the application; an application that only has callbacks with a variable segment needs the callback from the chat. Invalid input throws `InvalidInput` with the public properties `field` (`user`, `app`, `name` or `redirect_uris`) and `reason`. The secret is returned once and only its hash is stored. An entry of the list has `client_id`, `user_id`, `app`, `app_name`, `enabled`, `name`, `redirect_uris`, `created_at` and `last_used_at`.

## Upgrade from the previous Composer package name

This package replaces the installation name `evolution-cms/eopenauthserver`. The old and new packages must not be installed together: they register the same service provider. Once a compatible release of the new package is available, back up your database, test on a staging copy, and update the root Composer requirements and lockfile together to remove the old name and add the new one. Keep the existing settings and database tables; the PHP namespace, settings filename, and migration identities have not changed in this rename. Run the usual migrations for the new release. If another package requires the old name, update that dependency first.

## Connect a chat

Install `evolution-cms/eoauth2server` and a build of `evolution-cms/emcp` with the OAuth bridge in Evo 3.5.11 or later, then run `php artisan migrate` from the `core` directory.

1. Set `issuer` to the public origin of the site in `core/custom/config/cms/settings/eOpenAuthServer.php`, for example `'issuer' => 'https://your-site.example'`.
2. Route the discovery addresses to Evo (see the web server rules below).
3. Give the chat one address: `https://your-site.example/mcp/content`. Choose OAuth if the chat asks. Most chats find everything else themselves and register on their own.
4. The chat opens the approval page. Sign in to the manager and tick the permissions to grant.

The **OAuth access** page checks the issuer and the discovery addresses, and shows the resource addresses.

### Applications

| Application | How it connects | Where the callback comes from |
|---|---|---|
| ChatGPT | Client ID metadata document or dynamic registration | OpenAI; the document was checked |
| Claude | Client ID metadata document or dynamic registration | The document of claude.ai was checked |
| GitHub Copilot (VS Code) | Client ID metadata document or dynamic registration | VS Code documentation; the document was checked |
| Perplexity | Dynamic registration, or a manual client | Perplexity Help Center |
| Microsoft Copilot | Dynamic registration, or a manual client | Modes: Microsoft Learn. Address: third-party reports |
| Grok | Dynamic registration | Third-party reports; xAI does not document it |
| Google Gemini | Manual client | Google Cloud documentation for Enterprise; third-party article for the Gemini app |
| Mistral Le Chat | Dynamic registration, or a manual client | Third-party reports that contradict each other |

DeepSeek and Meta AI are not built in: no way was found to connect an own MCP server to them through OAuth. An administrator can add an application with its callback on the **OAuth access** page.

Gemini and, probably, Le Chat ask for a client ID and a secret. Create them on **Tools → MCP tokens**: pick the application, copy the client ID and the secret (shown once) into the chat. If the application only has callbacks with a variable segment, paste the callback that the chat shows.

### Web server

The discovery addresses must reach Evo, with or without a trailing slash. Apache, before the generic `.well-known` rule:

```apache
RewriteRule ^\.well-known/oauth-authorization-server/?$ index.php [L,QSA]
RewriteRule ^\.well-known/oauth-protected-resource(?:/.*)?$ index.php [L,QSA]
```

nginx, in the server block. The `^~` prefix is needed: a location like `^~ /.well-known/` would take the requests before any regular expression rule.

```nginx
location ^~ /.well-known/oauth- {
    rewrite ^ /index.php last;
}
```

Sites that end their addresses with a slash are supported: the discovery addresses, `/oauth/resource/…` and `/oauth/authorize` answer with or without it, and a `resource` ending with a slash means the address of the metadata. Do not redirect these addresses with a 301 to a form that drops the query string or the method.

### Switching applications off

Turn an application off on the **OAuth access** page. Its clients cannot sign in or refresh, and the access tokens that it already issued stop working at once. Turning it on again restores the tokens that have not expired.

### Permissions

The approval page offers every permission of the resource that the manager has: `mcp:read` and `mcp:call` are ticked, the others are only marked when the chat asked for them. The token gets what was ticked. Whether write tools exist at all is decided by the site-wide switches on the **MCP settings** page of eMCP (`enable_write_tools` and the others), not by the OAuth settings. A call without `mcp:write` answers 403, and its `WWW-Authenticate` header names the granted permissions plus the missing one.

### What was verified

- Checked on a Docker stand with Evolution CMS 3.5 and eMCP: discovery, sign-in to the manager and return to the approval page, PKCE, dynamic registration, a client ID metadata document served by the stand itself on loopback, refusal of a foreign callback, the permission choice, a refusal without `mcp:write`, a write after approval, switching an application off and on, creating and deleting a manual client, and disconnecting.
- The same unit and storage tests run on MySQL 8.0, 8.4 and MariaDB 10.11 in CI.
- Not verified: a real ChatGPT, Claude, Gemini, Perplexity, Grok, Copilot, GitHub Copilot or Le Chat connection. The callbacks of the last five come from documentation or reports that may be out of date. A callback that is wrong shows up as an error page with the callback host.

Links:

- [OpenAI MCP authentication](https://developers.openai.com/plugins/build/auth)
- [OAuth authorization server metadata](https://www.rfc-editor.org/rfc/rfc8414)
- [OAuth protected resource metadata](https://www.rfc-editor.org/rfc/rfc9728)

## Local verification

Point `EMCP_SOURCE` at the eMCP OAuth checkout. Run `docker.exe compose -f docker/compose.yaml up --build -d` from this repository and wait for Evo to finish the initial install. The demo manager is available at `http://127.0.0.1:8399/manager/`. Run `python docker/smoke.py` to exercise login, consent, discovery, PKCE, MCP calls, scope enforcement, refresh rotation, dynamic registration, a client document, switching an application off, the manager pages and the return to the approval. The stand adds an application whose client document it serves itself on loopback. `smoke.py` needs `EOAS_DEMO_URL` when the port is not 8399.

Run the unit tests with `EVO_CORE_AUTOLOAD` pointing at the demo installation's Composer autoloader: execute `composer test`, or a single file such as `php tests/CredentialsTest.php`.

The OAuth integration workflow tests the checked-out OAuth server against fixed Evo and eMCP commits on MySQL 8.0, MySQL 8.4, and MariaDB 10.11. To reproduce a database run, check out the eMCP commit specified in the workflow, set `EMCP_SOURCE` to that checkout and set `EOAS_TEST_DB_IMAGE` (for example, `mysql:8.4`). For MariaDB, also set `EOAS_TEST_DB_DRIVER=mariadb`. Use a fresh Compose project for each database.

```sh
docker.exe compose -p eoas-db -f docker/compose.yaml -f docker/compose.database.yaml up --build -d
# Once the demo responds, run the storage checks and then the HTTP flow.
docker.exe compose -p eoas-db -f docker/compose.yaml -f docker/compose.database.yaml exec -T -e EVO_CORE_AUTOLOAD=/var/www/html/core/vendor/autoload.php evo php /eoas/tests/CredentialsTest.php
python docker/smoke.py
```

## License

eOAuth2Server is licensed under the [GNU General Public License, version 3 or later](LICENSE) (`GPL-3.0-or-later`).
