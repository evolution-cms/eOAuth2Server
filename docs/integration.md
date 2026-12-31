# Integrating a package

A package can offer its own endpoint as an OAuth resource, and can manage the connections and manual clients of a manager. eMCP is
the first consumer; its `OAuthBridge` class is a complete example.

## Offer a resource

Register the path on the `ResourceRegistry` singleton while your package boots:

```php
app(\EvolutionCMS\eOpenAuthServer\ResourceRegistry::class)->register(
    '/reports/api',                                             // path on this site
    'Reports',                                                  // name on the approval page
    ['reports:read' => 'Read reports', 'reports:write' => 'Change reports'],
    ['reports:read'],                                           // ticked by default
    fn (int $userId): array => ['reports:read'],                // scopes this manager may grant
);
```

- `ResourceRegistry::CHOOSES_SCOPES` says that the manager ticks each permission on the approval page. A resource can check it before it offers scopes beyond its defaults: versions without it grant every requested scope that the manager may grant.
- `ResourceRegistry::addPage($label, $url, $visible)` links a manager page of the package from the **OAuth access** page, so the manager can go back to it. Label and URL may be `Stringable` and are read when the page is shown; `$visible` (a closure) hides the link from managers who may not open that page. Only `http(s)://` addresses and paths starting with `/` are linked.

## Check a token

Your endpoint checks every request itself:

```php
$token = app(\EvolutionCMS\eOpenAuthServer\Credentials::class)->access($bearer, 'https://your-site.example/reports/api');
if ($token === null) {
    // answer 401
}
// $token->user_id is the manager, $token->scopes the granted scopes, separated by spaces
```

- `access()` returns null for a token that is unknown, expired, revoked or issued for another resource, and when the application is switched off.
- Check that the manager still has the permission. The scopes only say what was approved at that time.
- A `401` answer should point to the metadata of the resource, so that a client can find the sign-in:
  `WWW-Authenticate: Bearer resource_metadata="https://your-site.example/.well-known/oauth-protected-resource/reports/api"`.

## Connections

List and end the connections of a manager:

```php
$connections = app(\EvolutionCMS\eOpenAuthServer\Connections::class);
$connections->forUser($userId);                 // list of arrays, newest first
$connections->revokeForUser($userId, $family);  // false if this manager has no such live connection
```

An entry has `family`, `client_id`, `app` (null for a client from the site configuration or a removed one), `app_name`, `host`, `resource`, `scopes`, `connected_at`, `last_used_at` (null if never used) and `expires_at`. Times are Unix timestamps. Connections of a disabled application are listed too.

## Manual clients

```php
$clients = app(\EvolutionCMS\eOpenAuthServer\ManualClients::class);
$clients->createForUser($userId, 'gemini');          // client_id, client_secret, created_at
$clients->forUser($userId);                          // list of arrays, newest first, without secrets
$clients->deleteForUser($userId, $clientId);         // also ends its connections; false if it is not this manager's client
```

`createForUser` also takes a list of callbacks and a name. Without callbacks it uses the exact ones of the application; an application that only has callbacks with a variable segment needs the callback from the chat. Invalid input throws `InvalidInput` with the public properties `field` (`user`, `app`, `name` or `redirect_uris`) and `reason`. The secret is returned once and only its hash is stored. An entry of the list has `client_id`, `user_id`, `app`, `app_name`, `enabled`, `name`, `redirect_uris`, `created_at` and `last_used_at`.
