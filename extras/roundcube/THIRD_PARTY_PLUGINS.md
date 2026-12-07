# Bundled third-party Roundcube plugins

The following plugins are added to the official Roundcube 1.7.7 release for the
desktop shell. They live under `roundcubemail-1.7.7/plugins/` and are enabled in
the generated per-account config.

| Folder | Plugin | Version / ref | Source | License |
| --- | --- | --- | --- | --- |
| `plugins/contextmenu` | ContextMenu | 3.3.1 (tag `3.3.1`, `dd13a92a9d8910cce7b2234f45a0b2158214956c`) | https://github.com/johndoh/roundcube-contextmenu | GPL-3.0-or-later |
| `plugins/swipe` | Swipe | 0.6 (tag `0.6`, `1985991dad0f29881a427c5df0a3f72c561a6105`) | https://github.com/johndoh/roundcube-swipe | GPL-3.0-or-later |
| `plugins/infinitescroll` | Infinite Scroll | `master` `525d54685597947e77908b350320aa5656e4500c` (2026-03-11) | https://github.com/messagerie-melanie2/Roundcube-Plugin-Infinite-Scroll | GPL-3.0 |

The following plugins requested for the desktop build are shipped in the
official Roundcube 1.7.7 release itself: `managesieve`, `attachment_reminder`,
`acl`, `archive`, `markasjunk`, and `zipdownload`.

ManageSieve uses the account's IMAP hostname with STARTTLS on the standard
ManageSieve port. Providers without a Sieve service will simply show an
unavailable Filters section.
