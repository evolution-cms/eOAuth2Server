# eOAuth2Server

eOAuth2Server helps Evolution CMS site owners connect ChatGPT, Claude and other apps to their site by letting a manager sign
in and approve access in the browser, with no access token to copy.

The app then works with that manager's permissions, limited to what they ticked. The first package to use it is
[eMCP](https://github.com/evolution-cms/eMCP), which gives AI chats tools for the content of the site.

## How it looks to a manager

1. You paste one address, `https://your-site.example/mcp/content`, into the chat.
2. The chat opens your site. You sign in to the manager as usual.
3. You tick what the chat may do and press **Allow access**.

## What it does

- **Knows the popular chats.** ChatGPT, Claude, Google Gemini, Perplexity, Grok, Microsoft Copilot, Microsoft 365 Copilot,
  GitHub Copilot (VS Code) and Mistral Le Chat are built in. You can [add your own](docs/applications.md#the-oauth-access-page).
- **Needs little setup in the chat.** Most chats [register themselves](docs/applications.md#dynamic-registration); for the others
  you create a [client ID and secret](docs/applications.md#manual-clients).
- **Lets the manager choose.** The [approval page](docs/approval.md) lists each permission, and the app gets exactly the ticked ones.
- **Can be stopped at once.** [Switch an application off](docs/applications.md#switching-applications-off) and its access ends
  immediately.
- **Refuses strangers.** Only applications and clients that the site allows can connect, and only through their own callback
  addresses.
- **Works for other packages.** Any package can [offer its own endpoint](docs/integration.md) for OAuth sign-in.

## Requirements

- Evolution CMS 3.5.11+
- PHP 8.3+ with `ext-curl`
- A public HTTPS address for the site
- InnoDB tables, if the database is MySQL or MariaDB
- For AI chats: [eMCP](https://github.com/evolution-cms/eMCP) 0.5.0+

## Install

```bash
cd core
php artisan package:installrequire evolution-cms/eoauth2server "^0.2"
php artisan migrate
```

Coming from `evolution-cms/eopenauthserver`? Remove it first: see [Upgrade](docs/upgrade.md).

## Quick start

1. Set the public address of the site in `core/custom/config/cms/settings/eOpenAuthServer.php`:

   ```php
   <?php
   return ['issuer' => 'https://your-site.example'];
   ```

2. Open **Tools → OAuth access** in the manager. If a discovery address does not work, add the
   [web server rules](docs/configuration.md#web-server) shown there.
3. Copy the address from that page into the chat. [Where to paste it](docs/chats.md#where-to-paste-the-address) in each chat.
4. Sign in when the chat opens your site, tick the permissions and press **Allow access**.

To let a chat change the site, also turn on **Allow write tools** in **Tools → MCP settings** and tick that permission when you
approve.

## Documentation

- [Connect a chat](docs/chats.md) - where to paste the address, client IDs, staying connected
- [Applications and clients](docs/applications.md) - the OAuth access page, registration, switching off
- [Approval and connections](docs/approval.md) - what the manager approves and how long it lasts
- [Configuration](docs/configuration.md) - config keys, web server rules, database
- [Integrating a package](docs/integration.md) - offer a resource, PHP API
- [Upgrade](docs/upgrade.md) - from the previous Composer package name
- [Development](docs/development.md) - demo stand, tests, what was verified

## Known limits

- **No real chat has been verified yet.** The flow is tested on a Docker stand, not with a live ChatGPT, Claude or other
  account. See [what was verified](docs/development.md#what-was-verified).
- **Gemini may lose its connection.** Google asks servers not to rotate refresh tokens, and this one does. See
  [Staying connected](docs/chats.md#staying-connected).
- **DeepSeek and Meta AI are not built in.** No way was found to connect them through OAuth.

## Standards

Authorization Code with S256 PKCE, refresh token rotation and revocation, dynamic client registration
([RFC 7591](https://www.rfc-editor.org/rfc/rfc7591)),
[client ID metadata documents](https://datatracker.ietf.org/doc/draft-ietf-oauth-client-id-metadata-document/),
[authorization server metadata](https://www.rfc-editor.org/rfc/rfc8414) and
[protected resource metadata](https://www.rfc-editor.org/rfc/rfc9728). Tokens are opaque, and only their SHA-256 digests are
stored. See also [OpenAI MCP authentication](https://developers.openai.com/plugins/build/auth).

## License

[GPL-3.0-or-later](LICENSE)
