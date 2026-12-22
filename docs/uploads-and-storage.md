# Uploads: compression and storage

System → **Settings → Uploads and storage** (administrators only) decides what happens to
every file this app keeps: how it is compressed, and which storage it goes to. Nothing
needs a deploy.

## One door

Everything kept goes through MediaLibrary's `addMedia()`: the panel, the help desk, the
AI connector and the seeders. `Services\Uploads\UploadFileAdder` is bound over
MediaLibrary's `FileAdder` (in `AppServiceProvider`), compresses the file and picks the
disk. **A new upload needs no code for either** - use `addMedia()`, never
`Storage::put()` or `->store()`. The one exception is the Excel import, which writes a
working copy to the `local` disk and deletes it after reading.

## Compression

`Services\Uploads\UploadCompressor`. Defaults in `config('quiz.settings')`:

| Setting | Default | |
|---|---|---|
| `compress_images` | on | JPEG, PNG and WebP |
| `image_format` | `webp` | or `keep`. A collection that does not accept WebP keeps its format |
| `image_quality` | 82 | 40-95; PNG kept as PNG loses nothing |
| `image_max_side` | 1920 | pixels; only ever scales down |
| `compress_files` | on | SVG: comments, editor metadata and indentation |

- Compression **never fails an upload**. The original is stored untouched when the result
  is not at least 5% smaller, the file is under `quiz.uploads.skip_below_kb`, it is
  animated or CMYK, or it is too big for PHP's memory.
- Phone photos are turned upright, because re-encoding drops the EXIF note that says which
  way is up (and the GPS position with it).
- Only new uploads are compressed on their own. For older ones run `uploads:optimize` (below).

## Storage

`storage_connections` rows are buckets on Cloudflare R2, Amazon S3, Supabase or anything
S3-compatible. `Services\Uploads\StorageDisks` turns each into a disk named `cloud_<id>`.
Keys are encrypted, in the database and in the cache, and never shown again.

There are **two** defaults, and they must stay separate:

- **Pictures** (`storage_disk`) - must open for anyone, so the connection needs a public
  address.
- **Help desk screenshots** (`private_storage_disk`) - can show a child's details. Media
  paths are guessable (`/123/file.webp`), so only a connection **without** a public address
  is offered. They are still served through our signed links, read from the bucket by the
  server. Leaving the public address empty does not make a bucket private: check that at
  the provider.

Rules:

- Saving a connection tests it for real: write, read, open the public address, delete.
  Only one that passed can be chosen.
- **Changing the default moves nothing.** Every `media` row names its own disk, so old
  files keep opening from where they are until `uploads:optimize` moves them.
- A connection holding files, or chosen as a default, cannot be removed, moved to another
  bucket, or switched between public and private.
- If the chosen connection does not exist, uploads go to this server.
- `MEDIA_DISK` in `.env` is still the default for pictures until something is chosen here.

## Files uploaded earlier

```bash
php artisan uploads:optimize --dry-run   # what would change, and how much it saves
php artisan uploads:optimize             # compress, and move to the chosen storage
```

`--compress-only` leaves files on the storage they are on; `--keep-originals` deletes
nothing. The old file is removed only after the new one is written, checked and in use, so
it can be stopped and run again: `custom_properties.compressed` marks finished files, and
nothing is compressed twice. Files it cannot read are listed and left alone. A picture's
address changes when it is converted or moved, so a screen already open may miss a picture
until it reloads. **Back up first** - originals are not kept.

At the provider: allow public reading for the pictures bucket, and add a CORS rule
allowing `GET` from the app's address if the Flutter **web** build is used.

**Backups:** `backup:run` copies the database and this server's `storage/app/public`. It
does **not** copy cloud buckets - turn on versioning or replication at the provider.

Tests: `tests/Feature/UploadsAndStorageTest.php`.
