# Configuration

Settings live in `core/custom/config/cms/settings/eOpenAuthServer.php`:

```php
<?php
return [
    'issuer' => 'https://your-site.example',
];
```

| Key | Default | Meaning |
|---|---|---|
| `enable` | `true` | `false` switches the OAuth server off |
| `issuer` | empty | Public HTTPS origin of the site, without a path. Nothing can connect until it is set |
| `clients` | `[]` | Clients defined in this file, by client ID |
| `dev.allow_http_loopback` | `false` | Allows `http://` on localhost, for local development only |

Applications are not configured here: use the [OAuth access page](applications.md#the-oauth-access-page).

## Clients in the configuration file

For an OAuth client that is not in the application list:

```php
'clients' => [
    'my-client' => [
        'name' => 'My client',
        'auth_methods' => ['client_secret_basic', 'client_secret_post'],
        'secret_hash' => getenv('MY_CLIENT_SECRET_HASH'),
        'redirect_uris' => ['https://client.example/oauth/callback'],
    ],
],
```

Generate the hash with `password_hash($secret, PASSWORD_DEFAULT)` and give the secret itself only to the client. A public client
has no secret: set `'auth_methods' => ['none']`. Callbacks must match exactly.

## Web server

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

## Database

On MySQL and MariaDB the tables require InnoDB. The migrations explicitly select it, and OAuth operations stop if the credentials table uses another engine. If a pre-release installation already has a table on another engine, ask the database administrator to convert it to InnoDB before rerunning the migration.
