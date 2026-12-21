<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\LdapSettings;
use App\Services\Roundcube\RoundcubeConfigWriter;
use App\Services\Roundcube\RoundcubeServer;
use Illuminate\Http\Request;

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
        ]);

        $existing = $id !== null ? $this->ldap->find($id) : null;
        $data['enabled'] = $request->has('enabled')
            ? $request->boolean('enabled')
            : (bool) ($existing['enabled'] ?? true);
        $data['clear_pass'] = $request->boolean('clear_pass');

        $savedId = $this->ldap->saveBook($id, $data);
        $this->applyToAccounts();

        return $savedId;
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
