<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Services\Desktop\AccountColor;
use App\Services\Desktop\ProviderIcon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

class AccountLogoController extends Controller
{
    public function edit(Account $account, ProviderIcon $icons)
    {
        $cached = $icons->cached($account);
        $selected = (string) ($account->provider_icon ?? '');
        $uploadedPath = $icons->uploadedIconPath($account);
        $uploaded = !empty($account->uploaded_icon) && is_file($uploadedPath);

        $candidates = array_map(function (array $candidate) {
            $url = parse_url((string) $candidate['url']);
            $path = ($url['host'] ?? '') . ($url['path'] ?? '');

            return $candidate + $this->iconDetails((string) $candidate['data'], $path);
        }, $cached);

        $automaticPath = __('app.account_logo.generated');

        if ($uploaded) {
            $automaticPath = 'storage/app/account-icons/' . basename($uploadedPath);
        } else {
            foreach ($candidates as $candidate) {
                if ($selected !== '' && $candidate['key'] === $selected) {
                    $automaticPath = $candidate['path'];
                    break;
                }
            }

            if ($automaticPath === __('app.account_logo.generated') && $candidates !== []) {
                $automaticPath = $candidates[0]['path'];
            }
        }

        $automaticIcon = $icons->forAccount($account);
        $uploadedMeta = null;

        if ($uploaded) {
            $data = @file_get_contents($uploadedPath);

            if ($data !== false) {
                $uploadedMeta = $this->iconDetails($data, 'storage/app/account-icons/' . basename($uploadedPath));
            }
        }

        return view('desktop.account-logo', [
            'account' => $account,
            'candidates' => $candidates,
            'selected' => $selected,
            'color' => app(AccountColor::class)->resolve($account),
            'colorEnabled' => app(AccountColor::class)->enabled('tabs') || app(AccountColor::class)->enabled('mailbox'),
            'uploaded' => $uploaded,
            'uploadedMeta' => $uploadedMeta,
            'automaticMeta' => $this->iconDetails((string) $automaticIcon['data'], $automaticPath),
            'customAddress' => (string) ($account->provider_icon_address ?? ''),
        ]);
    }

    /**
     * @return array{path: string, resolution: string, size_bytes: int, size_formatted: string}
     */
    private function iconDetails(string $data, string $path): array
    {
        $bytes = strlen($data);
        $width = 0;
        $height = 0;
        $info = @getimagesizefromstring($data);

        if (is_array($info)) {
            $width = (int) ($info[0] ?? 0);
            $height = (int) ($info[1] ?? 0);
        } elseif (stripos($data, '<svg') !== false) {
            if (preg_match('/<svg[^>]*\bwidth=["\']?([\d.]+)/i', $data, $m)) {
                $width = (int) round((float) $m[1]);
            }
            if (preg_match('/<svg[^>]*\bheight=["\']?([\d.]+)/i', $data, $m)) {
                $height = (int) round((float) $m[1]);
            }
            if ((!$width || !$height) && preg_match('/viewBox=["\']?[\d.\-]+[\s,]+[\d.\-]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $data, $m)) {
                $width = $width ?: (int) round((float) $m[1]);
                $height = $height ?: (int) round((float) $m[2]);
            }
        }

        return [
            'path' => $path,
            'resolution' => $width > 0 && $height > 0 ? $width . '×' . $height : '',
            'size_bytes' => $bytes,
            'size_formatted' => \App\Services\Desktop\ImapCacheSync::formatBytes($bytes),
        ];
    }

    /**
     * Forget the saved color so the default is generated again from the icon.
     */
    public function resetColor(Account $account, AccountColor $colors)
    {
        $account->forceFill(['color' => null])->save();
        $colors->resolve($account);

        // Redirect to a fresh GET so the picker reads the regenerated color and
        // is not restored from the browser's cached form state.
        return redirect()
            ->route('desktop.accounts.logo', ['account' => $account])
            ->with('status', __('app.account_color.reset_done'))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /**
     * Store a user-provided icon image for the account.
     */
    /**
     * Refetch the provider icon candidates from the network.
     */
    public function refreshIcons(Request $request, Account $account, ProviderIcon $icons)
    {
        if ($request->has('provider_icon_address')) {
            $request->validate([
                'provider_icon_address' => ['nullable', 'string', 'max:255'],
            ]);

            $address = trim((string) $request->input('provider_icon_address', ''));
            $oldAddress = trim((string) ($account->provider_icon_address ?? ''));

            if ($address !== $oldAddress) {
                $account->forceFill([
                    'provider_icon_address' => $address !== '' ? $address : null,
                    'provider_icon' => null,
                ])->save();
            }
        }

        $icons->candidates($account, true);

        return redirect()
            ->route('desktop.accounts.logo', ['account' => $account])
            ->with('status', __('app.account_logo.icons_refreshed'));
    }

    public function upload(Request $request, Account $account, ProviderIcon $icons)
    {
        $request->validate([
            'icon' => ['required', 'file', 'max:1024', 'mimes:png,jpg,jpeg,webp,gif,svg'],
        ]);

        $file = $request->file('icon');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
        $ext = in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg'], true) ? $ext : 'png';

        $dir = storage_path('app/account-icons');
        File::ensureDirectoryExists($dir, 0700, true);

        // One file per account; remove any previous upload with another extension.
        foreach (['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg'] as $old) {
            @unlink($dir . '/' . $account->getKey() . '.' . $old);
        }

        $file->move($dir, $account->getKey() . '.' . $ext);
        $account->forceFill(['uploaded_icon' => $ext, 'color' => null])->save();

        // Derive the tab/background color from the new icon.
        app(AccountColor::class)->resolve($account);

        return redirect()
            ->route('desktop.accounts.logo', ['account' => $account])
            ->with('status', __('app.account_logo.upload_done'));
    }

    /**
     * Remove the uploaded icon and fall back to the provider icon.
     */
    public function removeUploaded(Account $account, ProviderIcon $icons)
    {
        foreach (['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg'] as $ext) {
            @unlink(storage_path('app/account-icons/' . $account->getKey() . '.' . $ext));
        }

        $account->forceFill(['uploaded_icon' => null, 'color' => null])->save();

        // Fall back to the color of the provider icon.
        app(AccountColor::class)->resolve($account);

        return redirect()
            ->route('desktop.accounts.logo', ['account' => $account])
            ->with('status', __('app.account_logo.upload_removed'));
    }

    public function update(Request $request, Account $account, ProviderIcon $icons)
    {
        $data = $request->validate([
            'provider_icon' => ['nullable', 'string', 'max:64'],
            'provider_icon_address' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $key = (string) ($data['provider_icon'] ?? '');

        if ($key !== '') {
            $valid = collect($icons->candidates($account))->contains(fn ($candidate) => $candidate['key'] === $key);

            if (!$valid) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => 'That icon is no longer available.',
                        'errors' => ['provider_icon' => ['That icon is no longer available.']],
                    ], 422);
                }

                return back()->withErrors(['provider_icon' => 'That icon is no longer available.']);
            }
        }

        $fields = [
            'provider_icon' => $key !== '' ? $key : null,
            'color' => isset($data['color']) && $data['color'] !== '' ? strtolower($data['color']) : $account->color,
        ];

        if ($request->has('provider_icon_address')) {
            $address = trim((string) ($data['provider_icon_address'] ?? ''));
            $fields['provider_icon_address'] = $address !== '' ? $address : null;
        }

        $account->forceFill($fields)->save();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.account_logo.saved')]);
        }

        return redirect()
            ->route('desktop.settings')
            ->with('status', __('app.account_logo.saved'));
    }
}
