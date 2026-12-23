<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Desktop\Client\Client;
use Native\Desktop\Facades\Shell;
use RuntimeException;
use Throwable;

/**
 * Checks the latest GitHub release against the bundled application version.
 * Results are cached for an hour; the background worker notifies once per
 * release version with an Electron alert dialog.
 */
class UpdateChecker
{
    public const CHECK_INTERVAL = 3600;

    public const CACHE_VERSION = 2;

    public const SETTING_KEY = 'update_check_result';

    public const NOTIFIED_KEY = 'update_notified_tag';

    public function currentVersion(): string
    {
        return (string) config('nativephp.version', '0.1.0');
    }

    /**
     * @return array<string, mixed>
     */
    public function check(bool $force = false): array
    {
        $cached = $this->cached();

        if (
            !$force
            && is_array($cached)
            && (int) ($cached['cache_version'] ?? 1) === self::CACHE_VERSION
            && array_key_exists('release_body', $cached)
            && array_key_exists('prerelease', $cached)
            && time() - (int) ($cached['checked_at'] ?? 0) < self::CHECK_INTERVAL
        ) {
            return $cached;
        }

        try {
            $release = $this->fetchLatestRelease();
            $tag = is_array($release) ? (string) ($release['tag_name'] ?? '') : '';
            $prerelease = false;
            $result = [
                'cache_version' => self::CACHE_VERSION,
                'checked_at' => time(),
                'current_version' => $this->currentVersion(),
                'latest_tag' => $tag,
                'latest_version' => $tag !== '' ? $this->normalizedVersion($tag) : '',
                'release_url' => is_array($release) ? (string) ($release['html_url'] ?? '') : '',
                'release_name' => is_array($release) ? (string) ($release['name'] ?? '') : '',
                'release_body' => is_array($release) ? (string) ($release['body'] ?? '') : '',
                'published_at' => is_array($release) ? (string) ($release['published_at'] ?? '') : '',
                'prerelease' => $prerelease,
                'available' => is_array($release) && !$prerelease && $this->isNewer($tag, $this->currentVersion()),
            ];

            Setting::set(self::SETTING_KEY, json_encode($result));

            return $result;
        } catch (Throwable $e) {
            if (
                is_array($cached)
                && (int) ($cached['cache_version'] ?? 1) === self::CACHE_VERSION
                && array_key_exists('prerelease', $cached)
            ) {
                return $cached;
            }

            return [
                'cache_version' => self::CACHE_VERSION,
                'checked_at' => time(),
                'current_version' => $this->currentVersion(),
                'latest_tag' => '',
                'latest_version' => '',
                'release_url' => '',
                'prerelease' => false,
                'available' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cached(): ?array
    {
        try {
            $raw = Setting::get(self::SETTING_KEY);
            $data = is_string($raw) ? json_decode($raw, true) : null;

            return is_array($data) ? $data : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function fetchLatestRelease(): ?array
    {
        $repo = $this->repository();
        $response = Http::withHeaders([
            'User-Agent' => 'Roundcube Desktop/' . $this->currentVersion(),
            'Accept' => 'application/vnd.github+json',
        ])->connectTimeout(5)->timeout(10)->get("https://api.github.com/repos/{$repo}/releases?per_page=20");

        if (!$response->successful()) {
            throw new RuntimeException('GitHub API returned HTTP ' . $response->status());
        }

        $data = $response->json();

        if (!is_array($data)) {
            throw new RuntimeException('GitHub releases response is invalid.');
        }

        foreach ($data as $release) {
            if (!is_array($release) || empty($release['tag_name'])) {
                continue;
            }

            if (!empty($release['draft']) || !empty($release['prerelease'])) {
                continue;
            }

            return $release;
        }

        return null;
    }

    public function repository(): string
    {
        $candidates = [
            (string) config('nativephp.repository.url', ''),
            (string) config('nativephp.website', ''),
        ];

        foreach ($candidates as $url) {
            if (preg_match('~github\.com/([^/]+)/([^/?#]+)~i', $url, $match)) {
                return $match[1] . '/' . preg_replace('/\.git$/i', '', $match[2]);
            }
        }

        return 'drlight17/roundcube-desktop';
    }

    public function normalizedVersion(string $tag): string
    {
        $version = ltrim(trim($tag), 'vV');

        if (!preg_match('/(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $match)) {
            return '0.0.0';
        }

        return sprintf('%d.%d.%d', (int) ($match[1] ?? 0), (int) ($match[2] ?? 0), (int) ($match[3] ?? 0));
    }

    public function isNewer(string $latest, string $current): bool
    {
        return version_compare($this->normalizedVersion($latest), $this->normalizedVersion($current), '>');
    }

    /**
     * Render the release notes Markdown with raw HTML allowed (sanitized).
     */
    public function releaseHtml(string $body): string
    {
        $body = trim($body);

        if ($body === '') {
            return '';
        }

        $html = Str::markdown($body, [
            'html_input' => 'allow',
            'allow_unsafe_links' => false,
        ]);

        // Strip scripts/iframes and inline event handlers from raw HTML.
        $html = preg_replace('#<(script|style|iframe|object|embed)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace("/\son[a-z]+\s*=\s*(\"[^\"]*\"|'[^']*'|[^\s>]+)/i", '', $html) ?? $html;
        $html = preg_replace("/href\s*=\s*([\"'])\s*javascript:[^\"']*\1/i", 'href="#"', $html) ?? $html;

        return $html;
    }

    /**
     * Convert rendered Markdown/HTML release notes to readable plain text for
     * the native message box detail.
     */
    public function releasePlainText(string $body): string
    {
        $html = $this->releaseHtml($body);

        if ($html === '') {
            return '';
        }

        $html = preg_replace(
            "~<a\b[^>]*href\s*=\s*[\"']([^\"']+)[\"'][^>]*>(.*?)</a>~is",
            '$2 ($1)',
            $html,
        ) ?? $html;
        $html = preg_replace_callback(
            "~<img\b[^>]*alt\s*=\s*[\"']([^\"']*)[\"'][^>]*>~is",
            fn ($match) => "\n" . ($match[1] !== '' ? $match[1] : 'image') . "\n",
            $html,
        ) ?? $html;
        $html = preg_replace("~<img\b[^>]*>~is", "\nimage\n", $html) ?? $html;
        $html = preg_replace('#<li\b[^>]*>#i', "\n• ", $html) ?? $html;
        $html = preg_replace('#<(br|/p|/div|/li|/tr|/h[1-6]|/blockquote|/pre)\b[^>]*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Show the update dialog once per available release version.
     *
     * @return array<string, mixed>
     */
    public function notifyIfNeeded(): array
    {
        $result = $this->check(true);

        if (empty($result['available']) || empty($result['release_url'])) {
            return $result;
        }

        $tag = (string) ($result['latest_tag'] ?? '');

        try {
            if ($this->lastNotifiedTag() === $tag) {
                return $result;
            }
        } catch (Throwable) {
            // Settings unavailable.
        }

        $this->showUpdateDialog($result);

        return $result;
    }

    /**
     * Show the native update dialog for an available release result.
     * Returns true when the user checked "remember decision until next release".
     *
     * @param  array<string, mixed>  $result
     */
    public function showUpdateDialog(array $result): bool
    {
        if (empty($result['available']) || empty($result['release_url'])) {
            return false;
        }

        $lockFile = storage_path('app/update-dialog.lock');
        $lockDir = dirname($lockFile);

        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0700, true);
        }

        $lock = @fopen($lockFile, 'c');

        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) {
                fclose($lock);
            }

            return false;
        }

        $remembered = false;

        try {
            $client = new Client();
            $releaseHtml = $this->releaseHtml((string) ($result['release_body'] ?? ''));

            $response = $client->post('alert/message', [
                'custom' => true,
                'message' => __('app.about.update_dialog_message', [
                    'version' => $result['latest_version'] ?? ($result['latest_tag'] ?? ''),
                    'current' => $result['current_version'] ?? $this->currentVersion(),
                ]),
                'htmlDetail' => $releaseHtml,
                'type' => 'info',
                'title' => __('app.about.update_dialog_title'),
                'buttons' => [__('app.about.update_later'), __('app.about.open_release')],
                'defaultId' => 1,
                'cancelId' => 0,
                'checkboxLabel' => __('app.about.update_remember'),
                'checkboxChecked' => false,
            ]);

            $choice = (int) ($response->json('result') ?? 0);
            $checked = (bool) ($response->json('checkboxChecked') ?? false);

            if ($checked) {
                $tag = (string) ($result['latest_tag'] ?? '');

                if ($tag !== '') {
                    $this->markNotified($tag);
                    $remembered = true;
                }
            }

            if ($choice === 1) {
                Shell::openExternal((string) $result['release_url']);
            }
        } catch (Throwable $e) {
            report($e);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $remembered;
    }

    public function lastNotifiedTag(): string
    {
        try {
            return (string) Setting::get(self::NOTIFIED_KEY, '');
        } catch (Throwable) {
            return '';
        }
    }

    protected function markNotified(string $tag): void
    {
        Setting::set(self::NOTIFIED_KEY, $tag);
    }
}
