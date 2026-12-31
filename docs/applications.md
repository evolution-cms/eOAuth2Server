# Applications and clients

An application, such as ChatGPT, can connect when it is on the list and enabled. A client is one registration of an application. It
gets its client ID in one of three ways: it registers itself, it uses a metadata document, or a manager creates it by hand.

Clients in the [configuration file](configuration.md#clients-in-the-configuration-file) are separate and need no application.

## The OAuth access page

**Tools → OAuth access** in the manager needs the `settings` permission. It shows:

- whether `issuer` is set and matches the address of the site, and whether the discovery addresses answer. The browser of the administrator makes this check, not the server. The page also has the rewrite rules for Apache and nginx.
- the resource addresses to paste into a chat.
- the applications with a switch for each. Custom applications can be added and deleted.
- the manual clients of all managers, which can be deleted.

The issuer itself is only set in the configuration file. Every change is written to the system event log.

## Dynamic registration

A chat can register itself at `POST /oauth/register` ([RFC 7591](https://www.rfc-editor.org/rfc/rfc7591)) when all its callback URLs belong to one enabled application. ChatGPT, Claude, Google Gemini, Perplexity, Grok, Microsoft Copilot, Microsoft 365 Copilot, GitHub Copilot (VS Code) and Mistral Le Chat are built in and enabled by default. Any other callback is refused.

- Callbacks are compared byte for byte. Some applications allow one variable segment at the end of the path, but a client can only use the exact callbacks it registered.
- Disabling an application stops its clients at once: new sign-ins, refreshes and issued access tokens are refused until it is enabled again.
- Registered secrets are stored as password hashes. Clients that never complete a sign-in expire after 24 hours. Registration is limited to 20 requests an hour from one address.
- Clients from the site configuration take priority and do not depend on the application list.

## Client ID metadata documents

A chat can also use the HTTPS URL of its [client ID metadata document](https://datatracker.ietf.org/doc/draft-ietf-oauth-client-id-metadata-document/) as the `client_id`, without registering first. The URL must be on a document host of an enabled application. ChatGPT, Claude, Grok and GitHub Copilot (VS Code) have one.

- The server downloads the document only when a sign-in starts. The site needs the PHP cURL extension, DNS and direct outgoing HTTPS; proxy settings from the environment are ignored.
- The URL must not have a port, user info, a query or a fragment, and can have up to 191 characters. Hosts that resolve to any private or reserved address are refused, redirects are not followed, and a document can have up to 64 KB.
- The document must repeat its own URL as `client_id`, have a `client_name`, list a callback of the application and allow the token endpoint method `none`. These clients are public and use PKCE.
- The last valid copy is kept for 5 minutes to 24 hours, depending on the HTTP cache headers. If a later download fails, the server keeps using that copy and tries again after a minute. One address can cause 10 downloads a minute.
- For local development, `dev.allow_http_loopback` also allows `http://127.0.0.1` and `http://localhost` documents if an application lists that host.

## Manual clients

Some applications ask for a client ID and a secret instead of registering themselves. A manager creates such a client for personal use, like a token. Only its owner can approve access through it; any other manager gets `access_denied`, and codes and refresh tokens are checked against the owner again.

Create one on **Tools → MCP tokens** of eMCP, or from code with the [PHP API](integration.md#manual-clients).

## Switching applications off

Turn an application off on the **OAuth access** page. Its clients cannot sign in or refresh, and the access tokens that it already issued stop working at once. Turning it on again restores the tokens that have not expired.
