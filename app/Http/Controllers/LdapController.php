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
        $this->saveFromRequest($request, null);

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

        return redirect()->route('desktop.ldap.index')->with('status', __('app.ldap.saved'));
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

    protected function saveFromRequest(Request $request, ?string $id): void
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

        $this->ldap->saveBook($id, $data);
        $this->applyToAccounts();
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
