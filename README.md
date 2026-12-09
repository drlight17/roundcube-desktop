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
- First-run step-by-step account wizard with live IMAP/SMTP connection tests and
  Thunderbird-style automatic server discovery.
- Each account runs an isolated official Roundcube instance on `127.0.0.1`.
- Automatic local login into Roundcube; no second login prompt.
- Local SQLite storage for app data, settings, and per-account Roundcube data.
- Account passwords are kept in the operating system keychain via keytar, not in
  SQLite or Roundcube config files.
- English and Russian interface, selectable in Preferences; the selected app
  language also forces the embedded Roundcube UI language.
- System/light/dark theme for the shell and the embedded Roundcube interface.
- Bundled Roundcube extensions: ManageSieve, Infinite Scroll, ContextMenu,
  Attachment Reminder, ACL, Archive, Mark as Junk, Swipe, and Zip Download.
- Toolbar zoom buttons (`−`/`+`) scale the whole app window. The same value is
  available as **Default zoom** in Preferences, updated by the buttons and
  reapplied on every window load, account switch, and launch.
- Compose and message views open in separate windows with Roundcube's task menu
  hidden; the in-page “open in new window” links are suppressed and the windows
  have a visible close button.
- Account switcher in the Roundcube menu header: provider icon with the
  current unread count, an account dropdown, and an Add-account entry.
- Optional provider icon in the Roundcube logo slot, fetched from the account
  domain; Settings → Accounts → Logo lets you choose among all discovered
  icons (IMAP host, email domain, second-level domain, and `www` variants).
  A generated account icon is shown immediately while remote icons are fetched,
  then swapped in automatically when ready.
- Optional external-sender, spam and SPF warning banners in messages, with a
  per-account “remember this sender as trusted” action.
- Email timestamps follow the operating system timezone.
- Sender avatars in the message view and the vertical/widescreen message list:
  address-book photo, optional custom avatar URL template, Gravatar, optional
  sender-domain icon/favicon, and a stable coloured-initial fallback.
- Plugin backend settings are editable under Settings → Plugins: enable/disable
  each plugin, ManageSieve connection, ContextMenu delay, ACL mode, Archive
  folder, Mark-as-Junk behavior, Swipe actions, and Zip Download limits.
- No native File/Edit menu: the toolbar's ☰ menu contains Add account, Settings,
  About, Show/Hide, and Quit.
- Closing the main window hides it to the tray by default; this can be disabled
  in Preferences, after which closing exits the app.
- Optional launch at OS login and optional hidden-at-startup mode.
- SMTP `SIZE` limits are detected and applied to the compose attachment limit.
- Settings and About are pages in the main window; no secondary app windows.
- Roundcube's own logo and language control are hidden inside the iframe; the
  desktop shell owns branding and language selection.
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
- **Roundcube core** — the official 1.7.7 release is shipped read-only inside
  the application resources at `extras/roundcube/roundcubemail-1.7.7/`. It is
  never copied into the user's home directory and never edited.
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
accounts/<id>/config/            generated Roundcube config (0600)
accounts/<id>/roundcube.sqlite   per-account Roundcube database
accounts/<id>/temp/              sessions and temp files
accounts/<id>/logs/              Roundcube logs
```

The Roundcube release itself is not stored here. It ships read-only in the
application resources (`extras/roundcube/roundcubemail-1.7.7/`); only writable
account data lives in the app-data directory.

The Laravel database (`database.sqlite`) lives alongside `storage/` in the same
app-data directory.

## Startup and message limits

Preferences include **Start when I log in** and **Start hidden in the tray**.
Autostart uses Electron's login-item API on Windows/macOS and a generated
`~/.config/autostart/roundcube-desktop.desktop` entry on Linux.

When an account is saved, the SMTP server's EHLO `SIZE` capability is detected
and stored per account. A background job fills in the value for existing
accounts. The detected byte limit is written to Roundcube as
`max_message_size`, which drives the compose attachment limit. The local
Roundcube PHP process gets upload/post limits of at least 256 MB or the detected
server limit, so its per-account `max_message_size` governs instead of PHP's
2 MB default.

## Automatic account discovery

The wizard can fill the server settings from the email address using a
Thunderbird-style lookup:

1. the Thunderbird autoconfiguration database (`autoconfig.thunderbird.net`);
2. the domain's `autoconfig.<domain>` and `/.well-known/autoconfig/` XML;
3. DNS SRV records (`_imaps`, `_imap`, `_submissions`, `_submission`);
4. standard `imap.<domain>` / `smtp.<domain>` guesses on 993/465.

Detected values can be edited and are validated by the existing IMAP/SMTP test
buttons. Passwords are never discovered and must be entered manually.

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

- The tray/menu-bar item is implemented with NativePHP's `MenuBar` API.
  Left-click toggles the main window on Linux/Windows; on macOS left-click opens
  the menu like a native menu-bar icon. Right-click opens the menu on every
  platform.
- The native tray context menu is kept attached, so right-click works on every
  platform. A small patch under `patches/nativephp-electron/` adds the platform
  flag to tray click events so the shell toggles the main window on Linux and
  Windows but leaves the macOS menu-bar behavior alone. The same Electron patch
  adds close-to-tray and hidden-start window handling, plus Linux autostart
  support. Patches are applied by Composer scripts, `scripts/run-native.sh`, and
  the build command.
- The icon is generated from pre-rendered PNG badges (`public/tray/`) for counts
  0–99 and `99+`.
- The tooltip and, where supported, the platform badge show the total unread
  count.
- The unread total sums every selectable mailbox except Trash, Drafts, Sent,
  Outbox, Archive, All Mail, and Templates. Junk/Spam unread messages are
  included. New-mail notifications are still generated from INBOX.
- New mail is detected by an IMAP `UNSEEN` search. Each message UID is recorded
  in `seen_messages` to prevent duplicate notifications.
- Notifications carry a reference containing account, mailbox, and UID. The
  click handler navigates the main window to the matching Roundcube message URL.

Unread counting is configurable in **Settings → Preferences**:

- **Scope** — count only INBOX, or count every non-special folder (the default).
- **Display** — choose any combination of tray icon, toolbar, settings account
  list, and account names in brackets.

A `mail:watch` process polls accounts every 15 seconds while the app is running;
open shell and settings pages refresh their counters every 3 seconds, and the
tray badge/menu updates after each poll. The Laravel scheduler keeps a once-a-
minute fallback check, plus the on-demand "Check mail now" action.

## Security notes for the prototype

- IMAP/SMTP passwords are stored in the operating system keychain through
  keytar (macOS Keychain, Windows Credential Manager, Linux Secret Service).
  The SQLite database keeps only a nullable fallback ciphertext when the
  keychain is unavailable.
- Roundcube configs contain no passwords. Passwords are passed to each local
  Roundcube process through its environment at launch, and the `desktop_auth`
  plugin injects the SMTP password into Roundcube's runtime config.
- The Roundcube servers bind to `127.0.0.1` only. Auto-login requires the
  per-account desktop token and a loopback remote address.
- Roundcube's default `X-Frame-Options` is disabled in the generated config so
  the shell can embed it; the `desktop_auth` plugin adds a
  `Content-Security-Policy: frame-ancestors` header restricted to loopback
  origins to keep clickjacking protection.
- The `APP_KEY` must be kept stable for the encrypted database fallback.
- For a production release, consider adding OAuth2 support and moving more
  transient credential handling into the OS keychain.

## Official Roundcube integration

The official 1.7.7 complete release is extracted into the repository under
`extras/roundcube/roundcubemail-1.7.7/` and shipped inside the application
resources. Its source archive and checksum are recorded in
`extras/roundcube/SOURCE.md`.

The application does not modify Roundcube core files. It:

- ships the release read-only in the app and serves it directly from there;
- adds `plugins/desktop_auth/` through Roundcube's official plugin mechanism;
- copies the standard `defaults.inc.php` and `mimetypes.php` into a per-account
  config directory in app data;
- generates a per-account `config.inc.php` outside the core tree;
- keeps only account config, SQLite databases, temp files, and logs in app data.

Upgrading Roundcube means replacing `extras/roundcube/roundcubemail-1.7.7/` with
the new official release and bumping `RoundcubeInstaller::VERSION`.

## Toward mobile

The account model, OS-keychain credential storage, notification reference format,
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
lang/                     English and Russian interface translations
patches/nativephp-electron/  tray click-behavior patch for NativePHP's Electron plugin
extras/roundcube/         official Roundcube release and desktop plugin
public/tray/              generated unread-badge icons
scripts/                  helper scripts
```

## Internationalization

Interface strings live in `lang/en/app.php` and `lang/ru/app.php`. Select the
language under **Settings → Preferences → Language**. Selecting a language:

- applies to the Laravel shell immediately and reloads open shell/settings
  windows when the locale changes;
- rewrites each account's Roundcube config with the matching Roundcube locale
  (`en_US` or `ru_RU`);
- sets `dont_override = ['language']` so Roundcube's own language preference is
  removed from its Preferences page and cannot override the app choice;
- rewrites configs on save, so running Roundcube instances switch on their next
  request.

Add another language by adding `lang/<code>/app.php` and a mapping in
`AppLocale`.

## Plugin settings

Settings → **Plugins** exposes the backend configuration for the bundled
extensions. All settings are global and are written into every account's
generated Roundcube config:

- enable or disable each plugin;
- ManageSieve host/port/encryption and TLS verification;
- ContextMenu hover delay;
- Infinite Scroll and Attachment Reminder defaults;
- ACL advanced mode;
- Archive mailbox;
- Mark-as-Junk mailboxes, flags, and learning/move behavior;
- Swipe actions for the message list;
- Zip Download attachment threshold, selection limit, and filename charset;
- sender avatar size, Gravatar use, custom avatar URL template, sender-domain
  favicons, and initials fallback;
- external-sender, spam and SPF warning banners, each individually toggleable.

Disabling a plugin removes it from the generated config. Saving plugin or
appearance settings restarts the local Roundcube instances so changes apply on
the next shell load.

## Appearance

Preferences also include **Use the mail server's icon in place of the Roundcube
logo**, which discovers icons declared by the site plus the apex/`www`
apple-touch-icon and favicon paths, caching the result. When no icon can be
fetched — or when the option is disabled — a generated coloured-initial icon is
used. The Roundcube switcher and the Settings account list both load the same
icon endpoint, so they always match.

Choose **System**, **Light**, or **Dark** under **Settings → Preferences →
Theme**. The shell applies the theme immediately; `System` follows the OS.

For the embedded Roundcube instance, an explicit Light/Dark choice is forced
through the `colorMode` cookie on the next request. `System` clears a previously
forced cookie once and then lets Roundcube follow the OS.

Theme selection is bidirectional: using Roundcube's own colour-mode toggle posts
the selected mode to the shell, which updates the app theme and all account
configs immediately. Roundcube's About and Logout buttons are hidden in the
iframe; the desktop shell provides those actions.

## Branding

Application, installer, tray, favicon, and in-app brand icons use the desktop
app icon copied from `media/icon.png` to `public/images/app-icon.png`.
`scripts/generate-tray-icons.py` derives the PNG/ICO/ICNS, favicon, and
unread-badge tray icons from it. The local `media/` source directory is ignored
by git.

The `desktop_auth` plugin loads `desktop.css`, which hides Roundcube's own
`#logo`; the menu header uses the account switcher/provider icon instead.

The bundled release also enables ManageSieve, Infinite Scroll, ContextMenu,
Attachment Reminder, ACL, Archive, Mark as Junk, Swipe, and Zip Download.
Third-party plugin sources and versions are recorded in
`extras/roundcube/THIRD_PARTY_PLUGINS.md`.

## License

GNU General Public License v3.0. Roundcube Webmail is also distributed under the
GPLv3 with skin and plugin exceptions; see the bundled Roundcube license files.
