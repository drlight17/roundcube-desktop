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
     * The color to show for the account, or null when the feature is off.
     */
    public function display(Account $account): ?string
    {
        if (!$this->enabled()) {
            return null;
        }

        return $this->resolve($account);
    }

    public function enabled(): bool
    {
        try {
            return Setting::bool('account_colors', true);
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
            $icon = $this->icons->forAccount($account);

            return IconColor::fromIcon($icon['data'], $icon['mime']);
        } catch (Throwable) {
            return IconColor::fromHash('account|' . $account->getKey());
        }
    }
}
