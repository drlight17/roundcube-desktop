<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Throwable;

class PluginSettings
{
    private ?array $cache = null;

    public const ORDER = [
        'managesieve',
        'infinitescroll',
        'contextmenu',
        'attachment_reminder',
        'acl',
        'archive',
        'markasjunk',
        'swipe',
        'zipdownload',
        'desktop_banner',
    ];

    /**
     * Entries shown in the plugins list that are implemented by more than one
     * Roundcube plugin (and so are not in ORDER, which builds that list).
     */
    public const UI_PLUGINS = ['desktop_avatars'];

    public const SWIPE_ACTIONS = [
        'none' => 'None',
        'archive' => 'Archive',
        'delete' => 'Delete',
        'forward' => 'Forward',
        'markasjunk' => 'Mark as junk',
        'move' => 'Move to…',
        'reply' => 'Reply',
        'reply-all' => 'Reply all',
        'swipe-flagged' => 'Flag',
        'swipe-read' => 'Mark as read',
        'swipe-select' => 'Select',
    ];

    public const SWIPE_DOWN_ACTIONS = [
        'none' => 'None',
        'checkmail' => 'Check mail',
    ];

    private const DEFAULTS = [
        'enabled' => [
            'managesieve' => true,
            'infinitescroll' => true,
            'contextmenu' => true,
            'attachment_reminder' => true,
            'acl' => true,
            'archive' => true,
            'markasjunk' => true,
            'swipe' => true,
            'zipdownload' => true,
            'desktop_banner' => true,
            'desktop_avatars' => true,
        ],
        'managesieve' => [
            'host' => '',
            'port' => 4190,
            'encryption' => 'starttls',
            'verify_tls' => true,
        ],
        'infinitescroll' => [
            'default' => true,
        ],
        'contextmenu' => [
            'mouseover_timeout' => 400,
        ],
        'attachment_reminder' => [
            'default' => true,
        ],
        'acl' => [
            'advanced_mode' => false,
        ],
        'archive' => [
            'mailbox' => '',
        ],
        'markasjunk' => [
            'spam_mailbox' => '',
            'ham_mailbox' => '',
            'spam_flag' => 'Junk',
            'ham_flag' => 'NonJunk',
            'read_spam' => false,
            'move_spam' => false,
            'move_ham' => false,
            'spam_only' => false,
        ],
        'swipe' => [
            'left' => 'delete',
            'right' => 'archive',
            'down' => 'none',
        ],
        'zipdownload' => [
            'attachments' => 1,
            'selection' => '50MB',
            'charset' => 'ISO-8859-1',
        ],
        'banner' => [
            'external' => true,
            'spam' => true,
            'spf' => true,
        ],
        'avatars' => [
            'enabled' => true,
            'gravatar' => true,
            'custom_source' => '',
            'size' => 128,
            'letters' => true,
            'domain_icons' => false,
            'sent_recipient' => false,
        ],
    ];

    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $stored = [];

        try {
            $raw = Setting::get('plugin_settings');

            if ($raw !== null) {
                $decoded = json_decode((string) $raw, true);

                if (is_array($decoded)) {
                    $stored = $decoded;
                }
            }
        } catch (Throwable) {
            // Database is not available during first boot.
        }

        return $this->cache = $this->merge(self::DEFAULTS, $stored);
    }

    public function save(array $settings): void
    {
        Setting::set('plugin_settings', json_encode($this->merge(self::DEFAULTS, $settings)));
        $this->cache = null;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $settings = $this->all();

        foreach (explode('.', $key) as $segment) {
            if (!is_array($settings) || !array_key_exists($segment, $settings)) {
                return $default;
            }

            $settings = $settings[$segment];
        }

        return $settings;
    }

    public function enabled(string $plugin): bool
    {
        return (bool) $this->get('enabled.' . $plugin, true);
    }

    public static function defaults(): array
    {
        return self::DEFAULTS;
    }

    private function merge(array $defaults, array $stored): array
    {
        foreach ($stored as $key => $value) {
            if (is_array($value) && isset($defaults[$key]) && is_array($defaults[$key])) {
                $defaults[$key] = $this->merge($defaults[$key], $value);
            } else {
                $defaults[$key] = $value;
            }
        }

        return $defaults;
    }
}
