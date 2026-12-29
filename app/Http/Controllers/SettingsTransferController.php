<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\LdapSettings;
use App\Services\Desktop\SettingsTransfer;
use Illuminate\Http\Request;

class SettingsTransferController extends Controller
{
    public function __construct(
        protected SettingsTransfer $transfer,
        protected LdapSettings $ldap,
    ) {}

    public function index(Request $request)
    {
        $stored = session('transfer_import_payload');
        $summary = is_array($stored) ? $this->transfer->summarize($stored) : null;

        $accounts = Account::query()->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn ($account) => [
                'key' => \App\Services\Desktop\SettingsTransfer::accountKey([
                    'email' => $account->email,
                    'imap_username' => $account->imap_username,
                    'imap_host' => $account->imap_host,
                ]),
                'name' => $account->name,
                'email' => $account->email,
            ])->all();

        return view('desktop.transfer', [
            'books' => $this->ldap->all(),
            'accounts' => $accounts,
            'summary' => $summary,
            'returnTo' => (string) $request->query('return', 'settings'),
        ]);
    }

    public function export(Request $request)
    {
        $categories = array_values(array_intersect(
            ['general', 'notifications', 'unread', 'plugins', 'ldap', 'accounts', 'roundcube'],
            (array) $request->input('categories', []),
        ));
        $ldapIds = array_values(array_filter((array) $request->input('ldap_books', []), 'is_string'));
        $accountKeys = array_values(array_filter((array) $request->input('accounts', []), 'is_string'));

        $includePasswords = $request->boolean('include_passwords');
        $includeAccountIcons = $request->boolean('include_account_icons');
        $payload = $this->transfer->export($categories, $ldapIds, $accountKeys, $includePasswords, $includeAccountIcons);
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $filename = 'roundcube-desktop-settings-' . date('Ymd-His') . '.json';

        return response()->streamDownload(function () use ($json) {
            echo $json;
        }, $filename, ['Content-Type' => 'application/json']);
    }

    public function preview(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'max:4096'],
        ]);

        $contents = (string) $request->file('file')->get();
        $payload = json_decode($contents, true);

        if (!is_array($payload) || (($payload['app'] ?? null) !== 'roundcube-desktop')) {
            return back()->withErrors(['file' => __('app.transfer.invalid_file')]);
        }

        session(['transfer_import_payload' => $payload]);

        return redirect()->route('desktop.transfer.index', $request->filled('return') ? ['return' => $request->input('return')] : []);
    }

    public function apply(Request $request)
    {
        $payload = session('transfer_import_payload');

        if (!is_array($payload)) {
            return redirect()->route('desktop.transfer.index')->withErrors(['file' => __('app.transfer.no_file')]);
        }

        $categories = array_values(array_intersect(
            ['general', 'notifications', 'unread', 'plugins', 'ldap', 'accounts', 'roundcube'],
            (array) $request->input('categories', []),
        ));
        $ldapIds = array_values(array_filter((array) $request->input('ldap_books', []), 'is_string'));
        $accountKeys = array_values(array_filter((array) $request->input('accounts', []), 'is_string'));

        $summary = $this->transfer->summarize($payload);

        if ($accountKeys !== [] && !in_array('accounts', $categories, true) && !empty($summary['accounts'])) {
            $categories[] = 'accounts';
        }

        if ($ldapIds !== [] && !in_array('ldap', $categories, true)) {
            $categories[] = 'ldap';
        }
        $importedAccounts = false;
        $importedLdap = false;
        $accountsMissingPasswords = false;
        $ldapMissingPasswords = false;

        if (in_array('accounts', $categories, true) && !empty($summary['accounts'])) {
            $rows = array_values(array_filter($summary['accounts'], 'is_array'));

            if ($accountKeys !== []) {
                $rows = array_values(array_filter($rows, fn ($row) => in_array(SettingsTransfer::accountKey($row), $accountKeys, true)));
            }

            $importedAccounts = $rows !== [];

            foreach ($rows as $row) {
                if (empty($row['imap_password_enc']) && empty($row['smtp_password_enc'])) {
                    $accountsMissingPasswords = true;
                    break;
                }
            }
        }

        if (in_array('ldap', $categories, true) && !empty($summary['ldap_books'])) {
            $books = array_values(array_filter($summary['ldap_books'], 'is_array'));

            if ($ldapIds !== []) {
                $books = array_values(array_filter($books, fn ($book) => in_array($book['id'] ?? '', $ldapIds, true)));
            }

            $importedLdap = $books !== [];

            foreach ($books as $book) {
                if (empty($book['bind_pass_enc'])) {
                    $ldapMissingPasswords = true;
                    break;
                }
            }
        }

        $warnAccounts = $importedAccounts && $accountsMissingPasswords;
        $warnLdap = $importedLdap && $ldapMissingPasswords;

        if ($warnAccounts || $warnLdap) {
            Setting::set('import_password_warning', json_encode([
                'accounts' => $warnAccounts,
                'ldap' => $warnLdap,
            ]));
        } else {
            Setting::query()->where('key', 'import_password_warning')->delete();
        }

        $this->transfer->import($payload, $categories, $ldapIds, $accountKeys, $request->boolean('include_account_icons'));
        session()->forget('transfer_import_payload');

        // Restart the desktop app so the imported settings apply everywhere.
        try {
            \Native\Desktop\Facades\App::relaunch();
        } catch (\Throwable $e) {
            report($e);
        }

        $target = $request->input('return') === 'setup'
            ? route('desktop.setup')
            : route('desktop.settings');

        return redirect($target)->with('status', __('app.transfer.imported'));
    }

    public function acknowledgePasswordWarning()
    {
        Setting::query()->where('key', 'import_password_warning')->delete();

        return response()->noContent();
    }
}
