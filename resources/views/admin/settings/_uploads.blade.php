{{-- Settings -> Uploads and storage. Sits inside the settings form. --}}
<div id="storage" class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
    <h2 class="font-medium text-slate-900">Uploads and storage</h2>
    <p class="text-sm text-slate-500">
        Where new uploads are kept. Files already uploaded stay where they are and keep working.
    </p>

    <x-admin.field name="storage_disk" type="select" required label="Keep pictures on"
                   :options="$pictureDisks" :value="$pictureDisk"
                   help="Question, subject, banner and question-set pictures. Needs storage with a public address." />

    <x-admin.field name="private_storage_disk" type="select" required label="Keep help desk screenshots on"
                   :options="$privateDisks" :value="$privateDisk"
                   help="These can show a child's details, so only storage without a public address is offered." />

    <div class="border-t border-slate-100 pt-4">
        <div class="flex items-center justify-between gap-3">
            <h3 class="text-sm font-medium text-slate-700">Cloud storage</h3>
            <a href="{{ route('admin.settings.storage.create') }}"
               class="rounded border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50">Add storage</a>
        </div>
        @forelse ($storageConnections as $connection)
            <div class="mt-3 flex items-start justify-between gap-3 text-sm">
                <div class="min-w-0">
                    <p class="text-slate-800">
                        {{ $connection->name }}
                        <span class="text-slate-500">· {{ $connection->provider->label() }} · {{ $connection->isPublic() ? 'pictures' : 'private files' }}</span>
                    </p>
                    @if ($connection->works())
                        <p class="text-xs text-emerald-700">Working, tested {{ $connection->checked_at->diffForHumans() }}</p>
                    @else
                        <p class="text-xs text-rose-600 break-words">{{ $connection->last_error ?? 'Not tested yet' }}</p>
                    @endif
                </div>
                <a href="{{ route('admin.settings.storage.edit', $connection) }}" class="shrink-0 text-slate-600 underline">Edit</a>
            </div>
        @empty
            <p class="mt-2 text-sm text-slate-500">
                None yet. Add Cloudflare R2, Amazon S3, Supabase or any S3-compatible bucket to choose it above.
            </p>
        @endforelse
    </div>

    <div class="border-t border-slate-100 pt-4 space-y-4">
        <h3 class="text-sm font-medium text-slate-700">Compression</h3>

        <x-admin.field name="compress_images" type="checkbox" label="Compress every uploaded picture"
                       :value="$compressImages"
                       help="Applies to the panel, the app's help desk and AI connectors. If compressing would not make a picture smaller, the original is kept." />

        <x-admin.field name="image_format" type="select" required label="Save pictures as"
                       :options="$imageFormats" :value="$imageFormat" />

        <x-admin.field name="image_quality" type="number" required label="Picture quality (40 to 95)"
                       :value="$imageQuality" help="Lower is smaller. 82 looks the same as the original to most people. PNG files kept as PNG do not lose quality." />

        <x-admin.field name="image_max_side" type="number" required label="Longest side, in pixels (320 to 6000)"
                       :value="$imageMaxSide" help="Bigger pictures are scaled down to this. Smaller ones are never enlarged." />

        <x-admin.field name="compress_files" type="checkbox" label="Compress other files too"
                       :value="$compressFiles"
                       help="Removes what only a design program needs from SVG artwork. Excel imports are deleted after reading and backups are already zipped." />
    </div>
</div>

