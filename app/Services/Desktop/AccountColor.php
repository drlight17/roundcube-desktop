<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Models\Setting;
use App\Support\IconColor;
use Throwable;

class AccountColor
{
    public function __construct(protected ProviderIcon $icons) {}

    /**
     * The color for message tabs, the account switcher and the settings list,
     * or null when tab colors are off.
     */
    public function display(Account $account): ?string
    {
        return $this->enabled('tabs') ? $this->resolve($account) : null;
    }

    /**
     * The color for the Roundcube mailbox background, or null when mailbox
     * colors are off.
     */
    public function mailbox(Account $account): ?string
    {
        return $this->enabled('mailbox') ? $this->resolve($account) : null;
    }

    /**
     * Whether a scope is on. Each scope has its own setting; both default to
     * the original combined setting, so existing choices carry over.
     */
    public function enabled(string $scope = 'tabs'): bool
    {
        try {
            $combined = Setting::bool('account_colors', true);

            return Setting::bool('account_colors_' . $scope, $combined);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * The account's saved color, generated from its icon and saved when missing.
     */
    public function resolve(Account $account): string
    {
        $saved = (string) ($account->color ?? '');

        if (preg_match('/^#[0-9a-fA-F]{6}$/', $saved)) {
            return strtolower($saved);
        }

        $color = $this->fromIcon($account);
        $account->forceFill(['color' => $color])->save();

        return $color;
    }

    public function fromIcon(Account $account): string
    {
        try {
            if (!empty($account->uploaded_icon)) {
                $average = IconColor::fromImageFile($this->icons->uploadedIconPath($account));

                if ($average !== null) {
                    return $average;
                }
            }

            // Resolve the icon the account actually uses, fetching it when the
            // candidate cache is missing, so the color matches that icon.
            $icon = $this->icons->current($account);

            return IconColor::fromIcon($icon['data'], $icon['mime']);
        } catch (Throwable) {
            return IconColor::fromHash('account|' . $account->getKey());
        }
    }
}
