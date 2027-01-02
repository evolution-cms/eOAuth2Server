# Upgrade from `evolution-cms/eopenauthserver`

This package replaces the installation name `evolution-cms/eopenauthserver`. The two cannot be installed together: they register the same service provider, and Composer refuses the new one while the old one is required. Remove the old name first. Back up the site and its database, then run from the `core` directory:

```bash
php artisan package:removerequire evolution-cms/eopenauthserver
php artisan package:installrequire evolution-cms/eoauth2server "^0.2"
php artisan migrate --force
composer optimize
```

- `package:removerequire` takes the package out of `core/custom/composer.json` and runs Composer, which deletes it from `vendor`, and Evo drops its service provider file. No separate `composer install` is needed here.
- `composer optimize` is a script of the Evo core: it runs `composer install --no-dev` and rebuilds the optimized autoloader. Use `composer optimize-dev` on a development copy to keep the development packages.
- Between the first two commands the site works, but chats connected through OAuth are refused.
- The settings file `core/custom/config/cms/settings/eOpenAuthServer.php`, the database tables and the connections in them stay. The PHP namespace and the migration names did not change.
- If the old name is required elsewhere (the root `composer.json` or another package), `package:removerequire` does not remove it. `composer why evolution-cms/eopenauthserver` shows who needs it; update that first.

Checked on Evolution CMS 3.5.11, from `evolution-cms/eopenauthserver` 0.1.0 to `evolution-cms/eoauth2server` 0.2.0.

## Chromium stays on the approval page

In 0.1.0, Chromium can block the redirect to another site after either button because the
approval page sets `form-action 'self'`. The server can send a redirect even though the client
never receives a request. Version 0.2.0 updated the policy for the registered callback's scheme.
After upgrading, check both buttons with the [Chromium demo test](development.md#consent-redirects-in-chromium).
