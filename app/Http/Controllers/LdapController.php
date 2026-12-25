<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\LdapSettings;
use App\Services\Roundcube\RoundcubeConfigWriter;
use App\Services\Roundcube\RoundcubeServer;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class LdapController extends Controller
{
    public function __construct(protected LdapSettings $ldap) {}

    public function index()
    {
        $this->ldap->all(); // triggers legacy migration if needed

        $books = array_map(
            fn (array $book) => $book + ['status' => $this->ldap->status((string) ($book['id'] ?? ''))],
            $this->ldap->all(),
        );

        return view('desktop.ldap', [
            'books' => $books,
            'available' => $this->ldap->available(),
            'ignoreSsl' => $this->ldap->ignoreSsl(),
            'caFiles' => $this->ldap->caFiles(),
        ]);
    }

    public function create()
    {
        return view('desktop.ldap-form', [
            'book' => array_merge(['id' => ''], LdapSettings::DEFAULTS),
            'available' => $this->ldap->available(),
        ]);
    }

    public function store(Request $request)
    {
        $id = $this->saveFromRequest($request, null);

        return redirect()->route('desktop.ldap.index')->with('status', __('app.ldap.saved'));
    }

    public function edit(string $id)
    {
        $book = $this->ldap->find($id);

        if (!$book) {
            abort(404);
        }

        return view('desktop.ldap-form', [
            'book' => $book,
            'available' => $this->ldap->available(),
        ]);
    }

    public function update(Request $request, string $id)
    {
        if (!$this->ldap->find($id)) {
            abort(404);
        }

        $this->saveFromRequest($request, $id);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.ldap.saved')]);
        }

        return redirect()->route('desktop.ldap.index')->with('status', __('app.ldap.saved'));
    }

    /**
     * Test connectivity using the values currently in the form (unsaved edits
     * included); a blank password on an existing book reuses its stored one.
     */
    public function test(Request $request, \App\Services\Desktop\LdapDirectory $directory)
    {
        $data = $request->validate([
            'id' => ['nullable', 'string', 'max:120'],
            'name' => ['nullable', 'string', 'max:120'],
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'encryption' => ['nullable', 'string', 'in:none,tls,ssl'],
            'base_dn' => ['nullable', 'string', 'max:255'],
            'bind_dn' => ['nullable', 'string', 'max:255'],
            'bind_pass' => ['nullable', 'string', 'max:1024'],
            'clear_pass' => ['nullable'],
            'filter' => ['nullable', 'string', 'max:512'],
            'email_attr' => ['nullable', 'string', 'max:64'],
            'name_attr' => ['nullable', 'string', 'max:64'],
            'photo_attr' => ['nullable', 'string', 'max:64'],
            'enabled' => ['nullable'],
        ]);

        $saved = !empty($data['id']) ? $this->ldap->find((string) $data['id']) : null;
        $password = (string) ($data['bind_pass'] ?? '');

        if ($password === '' && !$request->boolean('clear_pass') && is_array($saved)) {
            $password = (string) ($saved['bind_pass'] ?? '');
        }

        $book = [
            'name' => (string) ($data['name'] ?? $saved['name'] ?? 'LDAP'),
            'host' => (string) ($data['host'] ?? $saved['host'] ?? ''),
            'port' => (int) ($data['port'] ?? $saved['port'] ?? 389),
            'encryption' => (string) ($data['encryption'] ?? $saved['encryption'] ?? 'none'),
            'base_dn' => (string) ($data['base_dn'] ?? $saved['base_dn'] ?? ''),
            'bind_dn' => (string) ($data['bind_dn'] ?? $saved['bind_dn'] ?? ''),
            'bind_pass' => $password,
            'filter' => (string) ($data['filter'] ?? $saved['filter'] ?? '(objectClass=*)'),
            'email_attr' => (string) ($data['email_attr'] ?? $saved['email_attr'] ?? 'mail'),
            'name_attr' => (string) ($data['name_attr'] ?? $saved['name_attr'] ?? 'cn'),
            'photo_attr' => (string) ($data['photo_attr'] ?? $saved['photo_attr'] ?? 'jpegPhoto'),
        ];

        $result = $directory->testBook($book);
        $savedId = (string) ($data['id'] ?? '');

        if ($savedId !== '' && $this->ldap->find($savedId) !== null) {
            $this->ldap->setStatus($savedId, !empty($result['ok']), (string) ($result['message'] ?? ''));
        }

        $result['test_token'] = !empty($result['ok']) ? $this->connectionFingerprint($book) : '';

        return response()->json($result);
    }

    public function toggle(Request $request, string $id)
    {
        if (!$this->ldap->find($id)) {
            abort(404);
        }

        $this->ldap->setEnabled($id, $request->boolean('enabled'));
        $this->applyToAccounts();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.ldap.saved')]);
        }

        return back()->with('status', __('app.ldap.saved'));
    }

    public function destroy(string $id)
    {
        $this->ldap->delete($id);
        $this->ldap->clearStatus($id);
        $this->applyToAccounts();

        return redirect()->route('desktop.ldap.index')->with('status', __('app.ldap.deleted'));
    }

    public function reorder(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['string'],
        ]);

        $this->ldap->reorder($data['ids']);
        $this->applyToAccounts();

        return response()->json(['ok' => true, 'message' => __('app.ldap.saved')]);
    }

    /**
     * Signed token binding a successful connection test to the tested settings,
     * so a new address book cannot be created without testing it first.
     */
    protected function connectionFingerprint(array $values): string
    {
        $encryption = (string) ($values['encryption'] ?? 'none');

        if ($encryption === 'tls') {
            $encryption = 'ssl';
        }

        $payload = [
            'host' => trim((string) ($values['host'] ?? '')),
            'port' => (int) ($values['port'] ?? 389) ?: 389,
            'encryption' => in_array($encryption, ['none', 'ssl'], true) ? $encryption : 'none',
            'base_dn' => trim((string) ($values['base_dn'] ?? '')),
            'bind_dn' => trim((string) ($values['bind_dn'] ?? '')),
            'bind_pass' => (string) ($values['bind_pass'] ?? ''),
            'filter' => trim((string) ($values['filter'] ?? '')) ?: '(objectClass=*)',
            'email_attr' => trim((string) ($values['email_attr'] ?? '')) ?: 'mail',
            'name_attr' => trim((string) ($values['name_attr'] ?? '')) ?: 'cn',
            'photo_attr' => trim((string) ($values['photo_attr'] ?? '')) ?: 'jpegPhoto',
        ];

        return hash_hmac('sha256', json_encode($payload), (string) config('app.key'));
    }

    protected function saveFromRequest(Request $request, ?string $id): string
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'encryption' => ['nullable', 'string', 'in:none,tls,ssl'],
            'base_dn' => ['nullable', 'string', 'max:255'],
            'bind_dn' => ['nullable', 'string', 'max:255'],
            'bind_pass' => ['nullable', 'string', 'max:1024'],
            'filter' => ['nullable', 'string', 'max:512'],
            'email_attr' => ['nullable', 'string', 'max:64'],
            'name_attr' => ['nullable', 'string', 'max:64'],
            'photo_attr' => ['nullable', 'string', 'max:64'],
            'cache_interval' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'test_token' => ['nullable', 'string', 'max:255'],
        ]);

        if ($id === null) {
            $token = (string) ($data['test_token'] ?? '');
            $expected = $this->connectionFingerprint($data);

            if ($token === '' || !hash_equals($expected, $token)) {
                throw ValidationException::withMessages([
                    'test_token' => __('app.ldap.test_required'),
                ]);
            }
        }

        $existing = $id !== null ? $this->ldap->find($id) : null;
        $data['enabled'] = $request->has('enabled')
            ? $request->boolean('enabled')
            : (bool) ($existing['enabled'] ?? true);
        $data['clear_pass'] = $request->boolean('clear_pass');

        $savedId = $this->ldap->saveBook($id, $data);
        $this->applyToAccounts();

        return $savedId;
    }

    public function bookCache(Request $request, string $id)
    {
        if (!$this->ldap->find($id)) {
            abort(404);
        }

        $data = $request->validate([
            'interval' => ['required', 'integer', 'min:1', 'max:1440'],
        ]);

        $this->ldap->setBookCacheInterval($id, (int) $data['interval']);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => __('app.ldap.cache_saved')]);
        }

        return redirect()->route('desktop.ldap.index')->with('status', __('app.ldap.cache_saved'));
    }

    public function resetBookCache(Request $request, string $id, \App\Services\Desktop\LdapCacheSync $sync)
    {
        if (!$this->ldap->find($id)) {
            abort(404);
        }

        $sync->clearBook($id);
        $sync->requestSync($id);

        $message = __('app.ldap.cache_reset_done');

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message]);
        }

        return redirect()->route('desktop.ldap.index')->with('status', $message);
    }

    public function truststore(Request $request)
    {
        $request->validate([
            'ignore_ssl' => ['nullable'],
            'ca_files' => ['nullable', 'array'],
            'ca_files.*' => ['file', 'max:64'],
        ]);

        $ignore = $request->boolean('ignore_ssl');
        $this->ldap->setIgnoreSsl($ignore);

        if (!$ignore) {
            foreach ($request->file('ca_files', []) as $file) {
                $bytes = (string) $file->get();
                $this->ldap->addCaCertificates($file->getClientOriginalName(), $bytes);
            }
        }

        $this->applyToAccounts();

        return redirect()->route('desktop.ldap.index')->with('status', __('app.ldap.truststore_saved'));
    }

    public function removeTruststoreCa(Request $request)
    {
        $data = $request->validate(['file' => ['required', 'string', 'max:255']]);
        $this->ldap->removeCaFile((string) $data['file']);
        $this->applyToAccounts();

        return redirect()->route('desktop.ldap.index')->with('status', __('app.ldap.truststore_saved'));
    }

    /**
     * Regenerate account configs and restart the Roundcube servers so the new
     * address book order/settings apply immediately.
     */
    protected function applyToAccounts(): void
    {
        $writer = app(RoundcubeConfigWriter::class);

        foreach (Account::query()->get() as $account) {
            try {
                $writer->write($account);
            } catch (\Throwable $e) {
                report($e);
            }

            app(RoundcubeServer::class)->stop($account);
        }
    }
}
