<?php

namespace App\Http\Controllers;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Services\Imap\ImapAccountClient;
use App\Services\Desktop\CredentialStore;
use App\Services\Mail\AutoconfigResolver;
use App\Services\Mail\SmtpConnectionTester;
use App\Services\Roundcube\RoundcubeServer;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class AccountController extends Controller
{
    public function create()
    {
        return view('desktop.account-form', [
            'account' => new Account([
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'imap_verify_tls' => true,
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'smtp_verify_tls' => true,
            ]),
            'action' => route('desktop.setup.store'),
            'method' => 'POST',
            'creating' => true,
        ]);
    }

    public function store(Request $request, RoundcubeServer $server)
    {
        $data = $this->validated($request, null, true);
        $imapPassword = $data['imap_password'] ?? null;
        $smtpPassword = $data['smtp_password'] ?? null;

        unset($data['imap_password'], $data['smtp_password']);

        $data['sort_order'] = ((int) Account::query()->max('sort_order')) + 1;

        $account = Account::create($data);

        $this->storePasswords($account, $imapPassword, $smtpPassword);

        $this->afterSave($account, $server);

        return redirect()
            ->route('desktop.account', ['account' => $account])
            ->with('status', __('app.flash.account_added'));
    }

    public function edit(Request $request, Account $account)
    {
        $reason = (string) $request->query('reason', '');

        if ($reason === 'imap_auth') {
            session()->flash('roundcube_warning', __('app.error.imap_auth_failed', ['account' => $account->name]));
        } elseif ($reason === 'password_missing') {
            session()->flash('roundcube_warning', __('app.error.password_missing', ['account' => $account->name]));
        }

        return view('desktop.account-form', [
            'account' => $account,
            'action' => route('desktop.accounts.update', ['account' => $account]),
            'method' => 'PUT',
            'creating' => false,
        ]);
    }

    public function update(Request $request, Account $account, RoundcubeServer $server, ImapAccountClient $imap)
    {
        $data = $this->validated($request, $account, false);
        $imapPassword = $data['imap_password'] ?? null;
        $smtpPassword = $data['smtp_password'] ?? null;
        $enableAfterSave = $request->boolean('enable_after_save');
        $returnTarget = $request->input('return') === 'settings' ? 'settings' : 'mail';

        unset($data['imap_password'], $data['smtp_password']);

        $account->update($data);

        $this->storePasswords($account, $imapPassword, $smtpPassword);

        $credentialChanged = (is_string($imapPassword) && $imapPassword !== '')
            || (is_string($smtpPassword) && $smtpPassword !== '');
        $imapChanged = $account->wasChanged([
            'imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_verify_tls',
        ]);

        // Credential/settings change: drop the old check error so the next poll
        // validates the new setup instead of reusing a stale IMAP auth failure.
        if ($credentialChanged || $imapChanged) {
            $account->forceFill(['last_poll_error' => null])->save();
        }

        if ($enableAfterSave) {
            if ($account->imapAuthFailed() && !$this->imapAuthWorks($account, $imap)) {
                $message = __('app.error.imap_auth_failed', ['account' => $account->name]);
                $redirect = route('desktop.accounts.edit', [
                    'account' => $account,
                    'return' => $returnTarget,
                    'reason' => 'imap_auth',
                    'enable' => 1,
                ]);

                if ($request->expectsJson()) {
                    return response()->json(['ok' => false, 'message' => $message, 'redirect' => $redirect], 422);
                }

                return redirect($redirect)->with('roundcube_warning', $message);
            }

            $account->forceFill(['is_active' => true, 'last_poll_error' => null])->save();
        }

        // Restart so new credentials and server settings are used immediately.
        $server->stop($account);

        // Roundcube sessions keep the old encrypted password; drop them so the
        // next request re-opens the session with the updated credentials.
        if ((is_string($imapPassword) && $imapPassword !== '') || (is_string($smtpPassword) && $smtpPassword !== '')) {
            $this->forgetRoundcubeSessions($account);
        }

        $this->afterSave($account, $server);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.flash.account_updated')]);
        }

        $target = $request->input('return') === 'settings'
            ? route('desktop.settings')
            : route('desktop.account', ['account' => $account]);

        return redirect($target)->with('status', __('app.flash.account_updated'));
    }

    /**
     * Enable or disable an account. Disabled accounts are skipped by all
     * background workers and cannot be selected from the account switcher.
     */
    public function toggleActive(Request $request, Account $account, RoundcubeServer $server, ImapAccountClient $imap)
    {
        $active = $request->boolean('is_active');

        if ($active && $account->imapAuthFailed()) {
            if (!$this->imapAuthWorks($account, $imap)) {
                $message = __('app.error.imap_auth_failed', ['account' => $account->name]);
                $redirect = route('desktop.accounts.edit', [
                    'account' => $account,
                    'return' => 'settings',
                    'reason' => 'imap_auth',
                    'enable' => 1,
                ]);

                if ($request->expectsJson()) {
                    return response()->json([
                        'ok' => false,
                        'active' => false,
                        'message' => $message,
                        'redirect' => $redirect,
                    ], 422);
                }

                return redirect($redirect)->with('roundcube_warning', $message);
            }

            $account->forceFill(['is_active' => true, 'last_poll_error' => null])->save();
        } else {
            $account->forceFill(['is_active' => $active])->save();
        }

        if ($active) {
            try {
                $server->ensureRunning($account);
            } catch (Throwable $e) {
                report($e);
            }

            try {
                PollAccountsJob::dispatch($account->getKey(), true);
            } catch (Throwable $e) {
                report($e);
            }
        } else {
            try {
                $server->stop($account);
            } catch (Throwable) {
                // Best effort stop.
            }

            try {
                $server->stopCache($account);
            } catch (Throwable) {
                // Best effort stop.
            }

            try {
                app(\App\Services\Desktop\ImapCacheSync::class)->clearProgress($account);
            } catch (Throwable) {
                // Best effort cleanup.
            }
        }

        app(\App\Services\Desktop\TrayManager::class)->refreshFromAccounts();

        $message = $active
            ? __('app.flash.account_enabled')
            : __('app.flash.account_disabled');

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'active' => $active,
                'message' => $message,
            ]);
        }

        $target = $request->input('return') === 'settings'
            ? route('desktop.settings')
            : route('desktop.account', ['account' => $account]);

        return redirect($target)->with('status', $message);
    }

    /**
     * Toggle whether an account counts towards the summary unread total.
     */
    public function excludeUnread(Request $request, Account $account)
    {
        $account->forceFill(['exclude_from_unread' => $request->boolean('exclude_from_unread')])->save();

        app(\App\Services\Desktop\TrayManager::class)->refreshFromAccounts();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.flash.settings_saved')]);
        }

        $target = $request->input('return') === 'settings'
            ? route('desktop.settings')
            : route('desktop.account', ['account' => $account]);

        return redirect($target);
    }

    /**
     * Save per-account offline mail cache settings.
     */
    public function updateCache(Request $request, Account $account)
    {
        $data = $request->validate([
            'imap_cache_message_limit' => ['nullable', 'integer', 'between:1,100'],
            'imap_cache_full' => ['nullable'],
            'imap_cache_sync_interval' => ['nullable', 'integer', 'between:1,1440'],
        ]);

        $full = $request->boolean('imap_cache_full');
        $limit = isset($data['imap_cache_message_limit'])
            ? max(1, min(100, (int) $data['imap_cache_message_limit']))
            : max(1, min(100, (int) ($account->imap_cache_message_limit ?: 15)));
        $interval = isset($data['imap_cache_sync_interval'])
            ? max(1, min(1440, (int) $data['imap_cache_sync_interval']))
            : max(1, min(1440, (int) ($account->imap_cache_sync_interval ?: 15)));

        $account->forceFill([
            'imap_cache_full' => $full,
            'imap_cache_message_limit' => $limit,
            'imap_cache_sync_interval' => $interval,
        ])->save();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.flash.settings_saved')]);
        }

        $target = $request->input('return') === 'settings'
            ? route('desktop.settings')
            : route('desktop.account', ['account' => $account]);

        return redirect($target);
    }

    public function clearCache(Request $request, Account $account, \App\Services\Desktop\ImapCacheSync $sync)
    {
        $sync->clearAccount($account);

        try {
            $sync->requestSync((int) $account->getKey(), null, true);
        } catch (\Throwable) {
            // Best effort immediate resync.
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => __('app.settings_page.clear_imap_cache_done'),
            ]);
        }

        $target = $request->input('return') === 'settings'
            ? route('desktop.settings')
            : route('desktop.account', ['account' => $account]);

        return redirect($target)->with('status', __('app.settings_page.clear_imap_cache_done'));
    }

    public function destroy(Request $request, Account $account, RoundcubeServer $server)
    {
        $server->stop($account);

        app(CredentialStore::class)->forgetAccount($account);

        $account->delete();

        try {
            app(\App\Services\Desktop\OrphanAccountCleanup::class)->cleanupAccount((int) $account->getKey());
        } catch (\Throwable) {
            // Best effort cleanup.
        }

        if ((int) session('current_account_id') === (int) $account->getKey()) {
            session()->forget('current_account_id');
        }

        $target = $request->input('return') === 'settings' || Account::query()->exists()
            ? route('desktop.settings')
            : route('desktop.setup');

        return redirect($target)->with('status', __('app.flash.account_removed'));
    }

    public function autoconfig(Request $request, AutoconfigResolver $resolver)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
        ]);

        return response()->json($resolver->resolve($data['email']));
    }

    public function testImap(Request $request, ImapAccountClient $imap)
    {
        $data = $request->validate([
            'account_id' => ['nullable', 'integer'],
            'imap_host' => ['required', 'string'],
            'imap_port' => ['required', 'integer', 'between:1,65535'],
            'imap_encryption' => ['required', 'in:none,starttls,ssl'],
            'imap_username' => ['required', 'string'],
            'imap_password' => ['nullable', 'string'],
            'imap_verify_tls' => ['nullable'],
        ]);

        $password = (string) ($data['imap_password'] ?? '');

        if ($password === '' && !empty($data['account_id'])) {
            $account = Account::query()->findOrFail($data['account_id']);
            $password = (string) (app(\App\Services\Desktop\CredentialStore::class)->get($account, 'imap') ?? '');
        }

        try {
            $imap->test([
                'host' => $this->normalizeHost($data['imap_host']),
                'port' => (int) $data['imap_port'],
                'encryption' => $data['imap_encryption'],
                'username' => $data['imap_username'],
                'password' => $password,
                'verify_tls' => $request->boolean('imap_verify_tls'),
            ]);

            return response()->json(['ok' => true, 'message' => __('app.setup.imap_ok')]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function testSmtp(Request $request, SmtpConnectionTester $smtp)
    {
        $data = $request->validate([
            'account_id' => ['nullable', 'integer'],
            'smtp_host' => ['required', 'string'],
            'smtp_port' => ['required', 'integer', 'between:1,65535'],
            'smtp_encryption' => ['required', 'in:none,starttls,ssl'],
            'smtp_username' => ['required', 'string'],
            'smtp_password' => ['nullable', 'string'],
            'smtp_verify_tls' => ['nullable'],
        ]);

        $password = (string) ($data['smtp_password'] ?? '');

        if ($password === '' && !empty($data['account_id'])) {
            $account = Account::query()->findOrFail($data['account_id']);
            $password = (string) (app(\App\Services\Desktop\CredentialStore::class)->get($account, 'smtp') ?? '');
        }

        try {
            $smtp->test([
                'host' => $this->normalizeHost($data['smtp_host']),
                'port' => (int) $data['smtp_port'],
                'encryption' => $data['smtp_encryption'],
                'username' => $data['smtp_username'],
                'password' => $password,
                'verify_tls' => $request->boolean('smtp_verify_tls'),
            ]);

            return response()->json(['ok' => true, 'message' => __('app.setup.smtp_ok')]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    protected function validated(Request $request, ?Account $account, bool $creating): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190'],
            'imap_host' => ['required', 'string', 'max:190'],
            'imap_port' => ['required', 'integer', 'between:1,65535'],
            'imap_encryption' => ['required', 'in:none,starttls,ssl'],
            'imap_username' => ['required', 'string', 'max:190'],
            'imap_password' => [$creating ? 'required' : 'nullable', 'string'],
            'smtp_host' => ['required', 'string', 'max:190'],
            'smtp_port' => ['required', 'integer', 'between:1,65535'],
            'smtp_encryption' => ['required', 'in:none,starttls,ssl'],
            'smtp_username' => ['required', 'string', 'max:190'],
            'smtp_password' => ['nullable', 'string'],
            'use_imap_credentials' => ['nullable'],
            'exclude_from_unread' => ['nullable'],
        ]);

        $data['imap_host'] = $this->normalizeHost($data['imap_host']);
        $data['smtp_host'] = $this->normalizeHost($data['smtp_host']);
        if ($request->has('exclude_from_unread')) {
            $data['exclude_from_unread'] = $request->boolean('exclude_from_unread');
        }
        $data['imap_verify_tls'] = $request->boolean('imap_verify_tls');
        $data['smtp_verify_tls'] = $request->boolean('smtp_verify_tls');

        $useImapCredentials = $request->boolean('use_imap_credentials');

        if ($useImapCredentials) {
            $data['smtp_username'] = $data['imap_username'];

            if (empty($data['smtp_password'])) {
                if (!empty($data['imap_password'])) {
                    $data['smtp_password'] = $data['imap_password'];
                } else {
                    unset($data['smtp_password']);
                }
            }
        }

        if ($creating && empty($data['smtp_password'])) {
            throw ValidationException::withMessages([
                'smtp_password' => __('app.validation.smtp_password_required'),
            ]);
        }

        if (!$creating) {
            if (empty($data['imap_password'])) {
                unset($data['imap_password']);
            }

            if (empty($data['smtp_password'])) {
                unset($data['smtp_password']);
            }
        }

        unset($data['use_imap_credentials']);

        return $data;
    }

    /**
     * Remove cached Roundcube sessions for the account so a changed password is
     * picked up on the next request instead of failing against the stored one.
     */
    protected function forgetRoundcubeSessions(Account $account): void
    {
        try {
            $paths = app(\App\Services\Roundcube\AppPaths::class);
            $database = $paths->accountDatabase($account);

            if (is_file($database)) {
                $pdo = new \PDO('sqlite:' . $database);
                $pdo->exec('DELETE FROM session');
            }

            $sessionDir = $paths->accountTempDir($account) . DIRECTORY_SEPARATOR . 'session';

            if (is_dir($sessionDir)) {
                foreach (glob($sessionDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function imapAuthWorks(Account $account, ImapAccountClient $imap): bool
    {
        $password = (string) (app(CredentialStore::class)->get($account, 'imap') ?? '');

        if ($password === '') {
            return false;
        }

        try {
            $imap->test([
                'host' => $account->imap_host,
                'port' => (int) $account->imap_port,
                'encryption' => $account->imap_encryption,
                'username' => $account->imap_username,
                'password' => $password,
                'verify_tls' => (bool) $account->imap_verify_tls,
            ]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    protected function storePasswords(Account $account, ?string $imapPassword, ?string $smtpPassword): void
    {
        $credentials = app(CredentialStore::class);

        if (is_string($imapPassword) && $imapPassword !== '') {
            $credentials->put($account, 'imap', $imapPassword);
        }

        if (is_string($smtpPassword) && $smtpPassword !== '') {
            $credentials->put($account, 'smtp', $smtpPassword);
        }
    }

    protected function afterSave(Account $account, RoundcubeServer $server): void
    {
        session(['current_account_id' => $account->getKey()]);

        try {
            $maxSize = app(SmtpConnectionTester::class)->detectMaxMessageSize([
                'host' => $account->smtp_host,
                'port' => $account->smtp_port,
                'encryption' => $account->smtp_encryption,
                'verify_tls' => $account->smtp_verify_tls,
            ]);

            $account->forceFill(['smtp_max_message_size' => $maxSize])->save();
        } catch (Throwable $e) {
            report($e);
        }

        try {
            $server->ensureRunning($account);
        } catch (Throwable $e) {
            report($e);
            session()->flash('roundcube_warning', __('app.flash.roundcube_start_failed', ['error' => $e->getMessage()]));
        }

        PollAccountsJob::dispatch($account->getKey(), true);
    }

    protected function normalizeHost(string $host): string
    {
        $host = trim($host);
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $host) ?? $host;
        $host = preg_replace('#/.*$#', '', $host) ?? $host;
        $host = preg_replace('#:\d+$#', '', $host) ?? $host;

        return trim($host);
    }
}
