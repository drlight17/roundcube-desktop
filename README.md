# Roundcube Desktop

A cross-platform desktop application that brings the official, unmodified
[Roundcube Webmail](https://roundcube.net) release to Linux, Windows, and macOS.
Built with [NativePHP](https://nativephp.com) (Electron + PHP) and Laravel.

The application is the desktop shell: accounts, local Roundcube instances, tray
integration, native notifications, and a first-run account wizard. Roundcube
itself is bundled exactly as published by the Roundcube project.

**Prototype status:** this is the first desktop prototype. Linux is the primary
development target; Windows and macOS builds are planned and structurally
supported by NativePHP.

## Features

- Multiple accounts with independent IMAP and SMTP settings and account context.
- First-run step-by-step account wizard with live IMAP/SMTP connection tests.
- Each account runs an isolated official Roundcube instance on `127.0.0.1`.
- Automatic local login into Roundcube; no second login prompt.
- Local SQLite storage for app data, settings, and per-account Roundcube data.
- System tray / menu bar icon with:
  - unread count badge across all accounts;
  - account switcher;
  - show/hide, check mail now, settings, about, and quit.
- Single Electron instance and a single tray icon per app run.
- Native OS notifications for new mail with sender, subject, and a content
  preview; clicking a notification opens the message in Roundcube.
- Background IMAP polling and unread count synchronization.

## Architecture

```text
┌──────────────────────────────────────────────────────────────┐
│ Electron window (NativePHP)                                  │
│  Laravel shell UI  ── iframe ──►  http://127.0.0.1:<port>/    │
│  accounts, settings, wizard        official Roundcube 1.7.7  │
└───────────────┬───────────────────────────────┬──────────────┘
                │                               │
        SQLite (appdata)                 per-account config + SQLite
                │                               │
        Laravel backend                  php -S child process
        IMAP polling / notifications     (Electron-managed in production)
```

- **Shell** — Laravel + Blade UI, account management, tray, notifications.
- **Roundcube core** — the official `roundcubemail-1.7.7-complete.tar.gz`
  release is bundled in `extras/roundcube/`. It is extracted into app data on
  first use and never edited.
- **Per-account instance** — each account gets its own Roundcube config
  directory, SQLite database, temp/log directory, and local HTTP port. This
  keeps sessions and cookies isolated without patching Roundcube.
- **Auto-login** — a small Roundcube plugin (`desktop_auth`) is added through
  the official plugin mechanism. It accepts a local token from the desktop shell
  and logs in with the account credentials. Roundcube core is untouched.
- **Unread counts and notifications** — a Laravel command polls IMAP through a
  pure-PHP client, records already-notified UIDs, and displays native
  notifications. No PHP `imap` extension is required.
- **Storage** — SQLite with WAL mode. For a single-user desktop app it is the
  right trade-off: zero external services, small footprint, ACID transactions,
  and excellent read performance. App data is stored in the per-user app data
  directory managed by NativePHP/Electron.

## Requirements

- PHP 8.3+
- Composer 2
- Node.js 22+
- Linux, Windows 10+, or macOS 12+
- For Linux tray support, a desktop environment with StatusNotifier/AppIndicator
  or legacy XEmbed tray support.

## Development

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
```

Run the native app:

```bash
php artisan native:run
```

If your shell exports `ELECTRON_RUN_AS_NODE=1` (some Electron-based editors do),
unset it first or use the helper:

```bash
./scripts/run-native.sh
```

Run the test suite:

```bash
php artisan test
```

The bundled PHP binaries are used for development via
`NATIVEPHP_BIN_SOURCE=local`, so no PHP runtime is downloaded from the network.

### Web-only UI preview

The Laravel shell can be served with `php artisan serve`, but the embedded
Roundcube pane requires the native runtime. The fallback server is started with
the system PHP on macOS/Linux only; use the native app for the real experience.

## Building

The project uses `electron-builder` through a wrapper command that prepares the
NativePHP bundle, installs Electron dependencies, builds the requested formats,
and lists the resulting artifacts under `nativephp/electron/dist`.

```bash
./scripts/build.sh build            # native platform, all of its formats
./scripts/build.sh build-linux      # AppImage + deb + rpm + tar.gz
./scripts/build.sh build-win        # exe + msi + zip
./scripts/build.sh build-mac        # dmg for x64 and arm64
```

The same targets are available as Composer aliases:

```bash
composer build
composer build-linux
composer build-win
composer build-mac
```

Individual formats:

| Target | Output | Host |
| --- | --- | --- |
| `build-exe` | NSIS installer (`.exe`) | Windows (or Linux with Wine) |
| `build-msi` | MSI installer | Windows (Wine may not support WiX reliably) |
| `build-zip` | portable Windows `.zip` | any host |
| `build-appimage` | Linux `.AppImage` | Linux |
| `build-deb` | Debian/Ubuntu `.deb` | Linux |
| `build-rpm` | Fedora/RHEL `.rpm` | Linux |
| `build-targz` | portable Linux `.tar.gz` | Linux |
| `build-dmg` | macOS `.dmg` for x64 and arm64 | macOS |

`build` builds the current host's platform with all of its formats. Cross-building
macOS DMGs requires macOS; Windows MSI creation is most reliable on Windows.
Use `--force` to attempt a cross-platform build regardless of host checks.

For a complete multi-platform release, run the matching target on each host (or
in a CI matrix):

```text
Linux runner    → build-linux
Windows runner  → build-win
macOS runner    → build-mac
```

Artifacts are written to `nativephp/electron/dist` and are ignored by git.
Builds are unsigned by default; configure NativePHP's Apple notarization or
Azure Trusted Signing settings before distributing installers.

## Data locations

NativePHP stores data in the platform app-data directory:

| Platform | Location |
| --- | --- |
| Linux | `~/.config/roundcube-desktop/` (Chromium data) and the app `storage/` inside it |
| macOS | `~/Library/Application Support/roundcube-desktop/` |
| Windows | `%APPDATA%\roundcube-desktop\` |

Inside `storage/roundcube-desktop/`:

```text
roundcube/roundcubemail-1.7.7/   official extracted release
accounts/<id>/config/            generated Roundcube config (0600)
accounts/<id>/roundcube.sqlite   per-account Roundcube database
accounts/<id>/temp/              sessions and temp files
accounts/<id>/logs/              Roundcube logs
```

The Laravel database (`database.sqlite`) lives alongside `storage/` in the same
app-data directory.

## Account setup

The first launch opens the wizard. For each account you provide:

1. Account name and email address.
2. IMAP host, port, encryption (`SSL`, `STARTTLS`, or none), username, password,
   and whether to verify the TLS certificate.
3. SMTP host, port, encryption, username, password, TLS verification, and an
   option to reuse the IMAP credentials.
4. Review and save.

The wizard tests the IMAP and SMTP connections before saving. After saving, a
silent first synchronization records existing unread messages so the first poll
does not produce a notification flood.

## Tray, notifications, and unread counts

- The tray/menu-bar item is implemented with NativePHP's `MenuBar` API and
  `onlyShowContextMenu()`, so clicking it opens the menu.
- The icon is generated from pre-rendered PNG badges (`public/tray/`) for counts
  0–99 and `99+`.
- The tooltip and, where supported, the platform badge show the total unread
  count.
- New mail is detected by an IMAP `UNSEEN` search. Each message UID is recorded
  in `seen_messages` to prevent duplicate notifications.
- Notifications carry a reference containing account, mailbox, and UID. The
  click handler navigates the main window to the matching Roundcube message URL.

Polling runs once per minute through the Laravel scheduler while the app is
running, plus an on-demand "Check mail now" action.

## Security notes for the prototype

- IMAP/SMTP passwords are encrypted at rest in the Laravel database using the
  application key (`APP_KEY`).
- Roundcube needs plaintext credentials to authenticate to IMAP; the generated
  per-account `config.inc.php` is therefore written with `0600` permissions in
  the user's app-data directory.
- The Roundcube servers bind to `127.0.0.1` only. Auto-login requires the
  per-account desktop token and a loopback remote address.
- Roundcube's default `X-Frame-Options` is disabled in the generated config so
  the shell can embed it; the `desktop_auth` plugin adds a
  `Content-Security-Policy: frame-ancestors` header restricted to loopback
  origins to keep clickjacking protection.
- The `APP_KEY` must be kept stable. Changing it makes stored passwords
  unreadable.
- For a production release, consider moving secrets to the OS credential store
  (Keychain, Credential Manager, libsecret) and adding OAuth2 support.

## Official Roundcube integration

The bundled archive is the official release asset:

```text
roundcubemail-1.7.7-complete.tar.gz
sha256: cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb
```

The application does not modify Roundcube core files. It:

- extracts the release into app data;
- copies the standard `defaults.inc.php` and `mimetypes.php` into a per-account
  config directory;
- generates a `config.inc.php` outside the core tree;
- adds a plugin through the official `plugins/` extension point.

Upgrading Roundcube means replacing the archive, bumping
`RoundcubeInstaller::VERSION`, and updating the core directory expectation. The
installation is re-extracted when the version marker does not match.

## Toward mobile

The account model, encrypted credential storage, notification reference format,
and IMAP polling service are UI-agnostic and intended to be reused by a future
NativePHP Mobile build. The desktop shell's local Roundcube server and iframe
are desktop-specific and will need a mobile presentation layer; that is
explicitly out of scope for this prototype.

## Project layout

```text
app/Services/Roundcube/   installer, config writer, DB init, local server, URL builder
app/Services/Imap/        pure-PHP IMAP access
app/Services/Mail/        polling, previews, notifications, SMTP testing
app/Services/Desktop/     tray, window actions
app/Http/Controllers/     shell, account wizard, settings
resources/views/desktop/  shell, wizard, settings, about, error views
extras/roundcube/         official Roundcube archive and desktop plugin
public/tray/              generated unread-badge icons
scripts/                  helper scripts
```

## License

GNU General Public License v3.0. Roundcube Webmail is also distributed under the
GPLv3 with skin and plugin exceptions; see the bundled Roundcube license files.
