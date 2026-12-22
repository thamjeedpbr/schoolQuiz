<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\TestStorageConnection;
use App\Enums\StorageProvider;
use App\Models\StorageConnection;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Settings -> Uploads and storage -> the cloud buckets. Administrators only
 * (`can:manage-settings` on the routes).
 *
 * Every save is tested against the real bucket first. The keys are write-only:
 * never rendered back, and left blank on edit they stay as they are.
 */
final class StorageConnectionController extends AdminController
{
    /** What decides where a file is: fixed once files are kept there. */
    private const LOCATION = ['provider', 'bucket', 'region', 'endpoint', 'folder'];

    /** The list is part of the Settings screen. */
    public function index(): RedirectResponse
    {
        return redirect()->to(route('admin.settings.index').'#storage');
    }

    public function create(): View
    {
        return $this->form(new StorageConnection);
    }

    public function edit(StorageConnection $connection): View
    {
        return $this->form($connection);
    }

    public function store(Request $request, TestStorageConnection $test): RedirectResponse
    {
        return $this->save(new StorageConnection, $request, $test);
    }

    public function update(Request $request, StorageConnection $connection, TestStorageConnection $test): RedirectResponse
    {
        return $this->save($connection, $request, $test);
    }

    /** "Test again", on the keys already stored. */
    public function test(StorageConnection $connection, TestStorageConnection $test): RedirectResponse
    {
        $error = $test($connection);
        $connection->forceFill(['checked_at' => now(), 'last_error' => $error])->save();

        return $error === null
            ? back()->with('status', "{$connection->name} works.")
            : back()->withErrors(['connection' => "{$connection->name}: {$error}"]);
    }

    public function destroy(StorageConnection $connection): RedirectResponse
    {
        if ($connection->isChosen()) {
            return back()->withErrors(['connection' => 'New uploads are saved here. Choose another place under Settings first.']);
        }

        if (($files = $connection->fileCount()) > 0) {
            return back()->withErrors(['connection' => "{$files} uploads are kept here and would stop opening, so it cannot be removed."]);
        }

        $connection->delete();

        return $this->done('admin.settings.index', 'Storage connection removed. Nothing in the bucket was touched.');
    }

    private function form(StorageConnection $connection): View
    {
        return $this->view('settings.storage', [
            'record' => $connection,
            'providers' => StorageProvider::options(),
            'hints' => collect(StorageProvider::cases())->mapWithKeys(fn (StorageProvider $p): array => [$p->value => $p->hints()])->all(),
            'files' => $connection->exists ? $connection->fileCount() : 0,
        ]);
    }

    private function save(StorageConnection $connection, Request $request, TestStorageConnection $test): RedirectResponse
    {
        $data = $request->validate($this->rules($request, $connection));

        foreach (['endpoint', 'public_url', 'folder'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? trim((string) $data[$field], " \t/") : null;
        }

        foreach (['access_key', 'secret_key'] as $key) {
            if (blank($data[$key] ?? null)) {
                unset($data[$key]);
            }
        }

        $connection->fill($data);
        $inUse = $connection->exists && ($connection->isChosen() || $connection->fileCount() > 0);

        if ($inUse) {
            $this->guardFilesInUse($connection);
        }

        $error = $test($connection);

        if ($inUse && $error !== null) {
            throw ValidationException::withMessages(['connection' => "Not saved, because this storage is in use and the new details do not work. {$error}"]);
        }

        $connection->fill(['checked_at' => now(), 'last_error' => $error])->save();

        return $error === null
            ? $this->done('admin.settings.index', "{$connection->name} works and can be chosen under Uploads and storage.")
            : redirect()->route('admin.settings.storage.edit', $connection)
                ->withErrors(['connection' => "Saved, but it cannot be used yet. {$error}"]);
    }

    /** Files already there must stay reachable, and private ones private. */
    private function guardFilesInUse(StorageConnection $connection): void
    {
        $errors = [];

        foreach (self::LOCATION as $field) {
            if ($connection->isDirty($field)) {
                $errors[$field] = 'Uploads are already kept here, so this cannot change. Add another connection instead.';
            }
        }

        if (filled($connection->getOriginal('public_url')) !== $connection->isPublic()) {
            $errors['public_url'] = 'Storage in use cannot switch between public and private. Add another connection instead.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<string, list<mixed>> */
    private function rules(Request $request, StorageConnection $connection): array
    {
        $provider = StorageProvider::tryFrom((string) $request->input('provider'));
        $key = [$connection->exists ? 'nullable' : 'required', 'string', 'max:500'];

        // Keys and pictures travel over these. Plain http only for a bucket on a developer's machine.
        $url = ['string', 'max:255', app()->isLocal() ? 'url:http,https' : 'url:https'];

        return [
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', Rule::enum(StorageProvider::class)],
            'bucket' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'region' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9-]+$/'],
            'endpoint' => [
                $provider?->needsEndpoint() ? 'required' : 'nullable',
                ...$url,
                function (string $attribute, mixed $value, Closure $fail) use ($provider): void {
                    if ($provider === StorageProvider::S3 && filled($value)) {
                        $fail('Leave the endpoint empty for Amazon S3; it follows from the region.');
                    }
                },
            ],
            'folder' => ['nullable', 'string', 'max:100', 'regex:#^[A-Za-z0-9_/-]+$#'],
            'public_url' => ['nullable', ...$url],
            'access_key' => $key,
            'secret_key' => $key,
        ];
    }
}
