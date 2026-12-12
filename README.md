# eOAuth2Server
OAuth2 server enables connection for OAuth2 clients (such as AI chats, accounting sites, other Evo sites with aSocialAuth or similar OAuth2 client)

The Evolution CMS package is `evolution-cms/eopenauthserver`.

OAuth authorization for Evolution CMS resources. An OAuth client can open a browser sign-in, request permission to access a resource, and make calls with the signed-in manager's permissions. eMCP is the first consumer.

This implementation supports predefined clients, Authorization Code with S256 PKCE, refresh rotation and revocation. It uses opaque credentials with SHA-256 digests stored in the site's database.

On MySQL and MariaDB the credentials table requires InnoDB. The migration explicitly selects it, and OAuth operations stop if the table uses another engine. If a pre-release installation already has a credentials table on another engine, ask the database administrator to convert it to InnoDB before rerunning the migration.

## Connect ChatGPT Web

ChatGPT Web remains unverified until a predefined client completes the flow on a publicly reachable HTTPS staging site.

1. Install `evolution-cms/eopenauthserver` and the OAuth-enabled build of `evolution-cms/emcp` in Evo 3.5.11 or later. Run `php artisan migrate` from the site's `core` directory. [Companion eMCP pull request](https://github.com/evolution-cms/evo-mcp/pull/19)
2. Set `issuer` to the site's public HTTPS origin in the Evo `cms.settings.eOpenAuthServer` configuration. Register a confidential client for the exact redirect URI shown by ChatGPT. Use `password_hash($secret, PASSWORD_DEFAULT)` to generate `secret_hash`. Store the hash in site configuration and give the original secret only to the client.
3. Configure the web server to route the OAuth discovery URLs to Evo. Verify that `/.well-known/oauth-authorization-server` returns the configured `issuer` and that an unauthenticated request to `/mcp/content` advertises its protected resource metadata.
4. In ChatGPT's custom MCP app setup, use `https://your-site.example/mcp/content`, select OAuth and provide the registered client ID and secret. When ChatGPT opens the approval page, sign in through the Evo manager, return to the approval page and grant the requested permissions.

Example site configuration in `core/custom/config/cms/settings/eOpenAuthServer.php`:

```php
<?php
return [
    'issuer' => 'https://your-site.example',
    'clients' => [
        'chatgpt' => [
            'name' => 'ChatGPT',
            'auth_methods' => ['client_secret_basic', 'client_secret_post'],
            'secret_hash' => getenv('EOAS_CHATGPT_CLIENT_SECRET_HASH'),
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
        ],
    ],
];
```

Use the callback shown for the specific ChatGPT connection. The server requires an exact match. `client_secret_basic` and public clients with `none` are also supported. The Apache demo shows where to add the two discovery rewrite rules before the generic `.well-known` bypass.

The MCP manager must have the site's eMCP permission. Remote writes require `mcp:write` in the OAuth grant, `auth.oauth.allow_write` and `security.enable_write_tools` in eMCP, and the same tool permissions that apply to other eMCP callers. ChatGPT developer mode and write capability also depend on the ChatGPT workspace.

- [OpenAI MCP authentication](https://developers.openai.com/plugins/build/auth)
- [OAuth authorization server metadata](https://www.rfc-editor.org/rfc/rfc8414)
- [OAuth protected resource metadata](https://www.rfc-editor.org/rfc/rfc9728)

## Local verification

Point `EMCP_SOURCE` at the eMCP OAuth checkout. Run `docker.exe compose -f docker/compose.yaml up --build -d` from this repository and wait for Evo to finish the initial install. The demo manager is available at `http://127.0.0.1:8399/manager/`. Run `python docker/smoke.py` to exercise login, consent, discovery, PKCE, MCP calls, scope enforcement, refresh rotation and replay rejection.

Run the credential unit test with `EVO_CORE_AUTOLOAD` pointing at the demo installation's Composer autoloader and execute `php tests/CredentialsTest.php`.

The OAuth integration workflow tests the checked-out OAuth server against fixed Evo and eMCP commits on MySQL 8.0, MySQL 8.4, and MariaDB 10.11. To reproduce a database run, check out the eMCP commit specified in the workflow, set `EMCP_SOURCE` to that checkout and set `EOAS_TEST_DB_IMAGE` (for example, `mysql:8.4`). For MariaDB, also set `EOAS_TEST_DB_DRIVER=mariadb`. Use a fresh Compose project for each database.

```sh
docker.exe compose -p eoas-db -f docker/compose.yaml -f docker/compose.database.yaml up --build -d
# Once the demo responds, run the storage checks and then the HTTP flow.
docker.exe compose -p eoas-db -f docker/compose.yaml -f docker/compose.database.yaml exec -T -e EVO_CORE_AUTOLOAD=/var/www/html/core/vendor/autoload.php evo php /eoas/tests/CredentialsTest.php
python docker/smoke.py
```

## License

eOAuth2Server is licensed under the [GNU General Public License, version 3 or later](LICENSE) (`GPL-3.0-or-later`).
