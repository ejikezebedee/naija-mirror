<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Models\Supplier;
use App\Models\SupplierFile;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\Suppliers\SupplierFiles;
use App\Services\Shop\Suppliers\SupplierList;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** A supplier's papers, bank details, own list, and the people there who may sign in. */
final class SupplierRecordController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function addFile(Request $request, Supplier $supplier, SupplierFiles $files): RedirectResponse
    {
        $this->allow('shop.purchases');
        $data = $request->validate(['file' => ['required', 'file', 'max:'.SupplierFiles::MAX_KB], 'kind' => ['required', Rule::in(array_keys(SupplierFile::KINDS))], 'valid_until' => ['nullable', 'date_format:Y-m-d']],
            ['file.*' => 'Choose a file of at most '.(SupplierFiles::MAX_KB / 1024).' MB.', 'kind.*' => 'Say what it is.']);
        /** @var UploadedFile $upload */
        $upload = $request->file('file');
        $files->paper($supplier, $upload, $data['kind'], $data['valid_until'] ?? null, $request->user());

        return $this->back($supplier, 'Saved.');
    }

    public function file(Supplier $supplier, int $file): BinaryFileResponse
    {
        $this->allow('shop.purchases');
        $found = $supplier->files()->findOrFail($file);

        return self::give($found, true);
    }

    public function removeFile(Supplier $supplier, int $file, SupplierFiles $files): RedirectResponse
    {
        $this->allow('shop.purchases');
        $found = $supplier->files()->findOrFail($file);
        $files->delete($found);
        $this->audit->record('shop.supplier_file_removed', $supplier, ['kind' => $found->kind]);

        return $this->back($supplier, 'Removed.');
    }

    public static function give(SupplierFile $file, bool $download): BinaryFileResponse
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file->path), 404);
        $headers = ['Content-Type' => $file->type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

        return $download ? response()->download($disk->path($file->path), (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $file->name), $headers) : response()->file($disk->path($file->path), $headers);
    }

    /** An empty box deletes them. The log says that they changed, never what they are. */
    public function bank(Request $request, Supplier $supplier): RedirectResponse
    {
        $this->allow('shop.bank');
        $data = $request->validate(['bank' => ['nullable', 'string', 'max:1000']]);
        $supplier->update(['bank' => $data['bank'] ?? null]);
        $this->audit->record('shop.supplier_bank_changed', $supplier, ['empty' => $supplier->bank === null]);

        return $this->back($supplier, 'Saved.');
    }

    /** Shown once, and written down who looked. */
    public function showBank(Supplier $supplier): RedirectResponse
    {
        $this->allow('shop.bank');
        $this->audit->record('shop.supplier_bank_seen', $supplier);

        return redirect()->route('admin.shop.suppliers.edit', $supplier)->with('show_bank', $supplier->id);
    }

    public function list(Request $request, Supplier $supplier, SupplierList $list): RedirectResponse
    {
        $this->allow('shop.purchases');
        $data = $request->validate(['list' => ['required', 'file', 'max:1024'], 'currency' => ['required', Rule::in(array_keys(Money::CURRENCIES))]], ['list.*' => 'Choose a CSV file of at most 1 MB.']);
        /** @var UploadedFile $upload */
        $upload = $data['list'];
        $done = $list->run($supplier, (string) file_get_contents((string) $upload->getRealPath()), $data['currency']);
        $this->audit->record('shop.supplier_list_read', $supplier, ['changed' => $done['changed'], 'unknown' => count($done['unknown'])]);
        $unknown = $done['unknown'] === [] ? '' : ' '.count($done['unknown']).' lines have a code you did not write down here, and changed nothing: '.implode(', ', array_slice($done['unknown'], 0, 10)).(count($done['unknown']) > 10 ? ' and more' : '').'.';

        return $this->back($supplier, $done['changed'].($done['changed'] === 1 ? ' product' : ' products').' changed.'.$unknown);
    }

    /** Lets a person with the role "Supplier" see this supplier's orders. */
    public function addPerson(Request $request, Supplier $supplier): RedirectResponse
    {
        $this->allow('staff.manage');
        $data = $request->validate(['user' => ['required', 'integer']], ['user.*' => 'Choose a person.']);
        $user = User::query()->where('role', Role::Supplier->value)->where('is_active', true)->whereKey($data['user'])->first();
        if ($user === null || DB::table('supplier_users')->where('user_id', $user->id)->exists()) {
            return redirect()->route('admin.shop.suppliers.edit', $supplier)->withErrors(['user' => 'Choose a person who has the role “Supplier” and no supplier yet.']);
        }
        $supplier->people()->attach($user->id, ['created_at' => now()]);
        $this->audit->record('shop.supplier_person_added', $user, ['supplier' => $supplier->name]);

        return $this->back($supplier, $user->name.' can now see the orders you send to '.$supplier->name.'.');
    }

    public function removePerson(Supplier $supplier, int $user): RedirectResponse
    {
        $this->allow('staff.manage');
        $person = $supplier->people()->findOrFail($user);
        $supplier->people()->detach($user);
        $this->audit->record('shop.supplier_person_removed', $person, ['supplier' => $supplier->name]);

        return $this->back($supplier, $person->name.' sees nothing of '.$supplier->name.' any more.');
    }

    /** Each of these stands on the supplier's page, so the person needs that page too. */
    private function allow(string $ability): void
    {
        abort_unless(Supply::ready(), 404);
        Gate::authorize('shop.purchases');
        Gate::authorize($ability);
    }

    private function back(Supplier $supplier, string $message): RedirectResponse
    {
        return redirect()->route('admin.shop.suppliers.edit', $supplier)->with('message', $message);
    }
}
