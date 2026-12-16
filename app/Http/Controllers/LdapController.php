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

        return view('desktop.ldap', [
            'books' => $this->ldap->all(),
            'available' => $this->ldap->available(),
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
        $this->handleCertUpload($request, $id);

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
        $this->handleCertUpload($request, $id);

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
            'remove_ca' => ['nullable'],
            'ca_cert_file' => ['nullable', 'file', 'max:64'],
            'filter' => ['nullable', 'string', 'max:512'],
            'email_attr' => ['nullable', 'string', 'max:64'],
            'name_attr' => ['nullable', 'string', 'max:64'],
            'photo_attr' => ['nullable', 'string', 'max:64'],
            'ignore_ssl' => ['nullable'],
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
            'ignore_ssl' => $request->boolean('ignore_ssl'),
            'ca_cert' => is_array($saved) ? ($saved['ca_cert'] ?? '') : '',
        ];

        return response()->json($directory->testBook($book));
    }

    public function destroy(string $id)
    {
        $this->ldap->delete($id);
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

        return response()->json(['ok' => true]);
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

        $data['enabled'] = $request->boolean('enabled');
        $data['clear_pass'] = $request->boolean('clear_pass');
        $data['ignore_ssl'] = $request->boolean('ignore_ssl');

        $savedId = $this->ldap->saveBook($id, $data);
        $this->applyToAccounts();

        return $savedId;
    }

    /**
     * Store or remove the CA certificate for a book.
     */
    protected function handleCertUpload(Request $request, string $id): void
    {
        if ($request->hasFile('ca_cert_file')) {
            try {
                $bytes = (string) $request->file('ca_cert_file')->get();
            } catch (\Throwable) {
                $bytes = '';
            }

            if ($bytes !== '' && strlen($bytes) <= 131072) {
                $name = $this->ldap->storeCaCert($id, $bytes);

                if ($name !== null) {
                    $this->ldap->setCaCert($id, $name);
                    $this->applyToAccounts();
                }
            }
        } elseif ($request->boolean('remove_ca')) {
            $this->ldap->setCaCert($id, null);
            $this->applyToAccounts();
        }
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
