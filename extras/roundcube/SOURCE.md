# Roundcube release

- Version: **1.7.7**
- Source: https://github.com/roundcube/roundcubemail/releases/download/1.7.7/roundcubemail-1.7.7-complete.tar.gz
- SHA-256: `cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb`

`roundcubemail-1.7.7/` is the official release extracted verbatim, with one
added extension directory: `plugins/desktop_auth/`. Roundcube core files are
unchanged. The release is bundled read-only inside the application and is not
copied into the user's home directory.

Do not edit Roundcube core files inside `roundcubemail-1.7.7/`. Desktop-specific
behavior lives in the added plugin:

- `roundcubemail-1.7.7/plugins/desktop_auth/` — the auto-login plugin, enabled
  through Roundcube's official plugin mechanism.
- Per-account `config.inc.php`, SQLite database, temp, and log files are written
  to the application data directory by the desktop shell.

To upgrade Roundcube, replace this directory with the new official release,
update the SHA above, and bump `RoundcubeInstaller::VERSION`.
