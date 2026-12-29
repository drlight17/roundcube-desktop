# rc_avatar

[github.com/drlight17/rc_avatar](https://github.com/drlight17/rc_avatar) — version 1.0

Sender avatar plugin for Roundcube Webmail. Resolves avatars from:

1. cached LDAP contact photos (`ldap-photos` cache directory)
2. Gravatar and an optional custom URL template (`desktop-avatars` cache)
3. sender domain site icons/favicons (`desktop-avatar-domains` cache)
4. coloured initial letter fallback (GD)

It also supports showing the recipient avatar in Sent messages, and exposes
`plugin.rc_avatar.state` for version polling.

Fully compatible with [Roundcube Desktop](https://github.com/drlight17/roundcube-desktop) app (it is already a part of it) and your selfhosted Webmail server!

![rc_avatar screenshot](screenshot.png)

## Installation

Requires PHP 7.4+ and works with Roundcube 1.6+.

1. Copy the `rc_avatar` directory into Roundcube's `plugins/` directory and
   make sure the web server user can read it (`chmod -R a+rX rc_avatar`).
2. Add the plugin to `$config['plugins']` in `config/config.inc.php`:
   ```php
   $config['plugins'][] = 'rc_avatar';
   ```
3. Optionally copy `config.inc.php.dist` to `config.inc.php` inside the plugin
   directory, or set the `$config['rc_avatar_*']` keys in Roundcube's main
   config. A plugin-local `config.inc.php` takes precedence, as usual in
   Roundcube; if it is absent, edited keys in `config.inc.php.dist` are also
   honored, with explicit main-config values winning over those defaults.

## Background fetching

By default `rc_avatar_fetch_on_request` is true, so missing avatars/icons are
fetched on demand with bounded timeouts. Set it to false if an external worker
should process the `wanted` marker files in the cache directories.
