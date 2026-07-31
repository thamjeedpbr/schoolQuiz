<?php

declare(strict_types=1);

/**
 * The backup wiring is configuration, and configuration rots silently - nobody
 * notices a deleted disk block until the restore that needed it. These pin the
 * shape; the nightly backup:monitor pins the behaviour in production.
 */
it('defines both backup bucket disks', function () {
    foreach (['backup_primary', 'backup_secondary'] as $disk) {
        expect(config("filesystems.disks.{$disk}.driver"))->toBe('s3');
    }
});

it('reads the destination list from the environment', function () {
    // Production sets BACKUP_DESTINATION_DISKS=backup_primary,backup_secondary
    // and this parsing is what turns that one line into two copies.
    expect(config('backup.backup.destination.disks'))->toBeArray()->not->toBeEmpty();
});

it('keeps going when one destination fails', function () {
    // The whole reason there are two buckets is that one will have a bad day. A
    // night where only one copy landed is a warning; a night where neither
    // landed because the first refused would be a design mistake.
    expect(config('backup.backup.destination.continue_on_failure'))->toBeTrue();
});

it('backs up the database and the uploaded files, not the codebase', function () {
    $includes = config('backup.backup.source.files.include');

    expect($includes)->toContain(storage_path('app/public'))
        ->and($includes)->not->toContain(base_path())
        ->and(config('backup.backup.source.databases'))->toContain('mysql');
});

it('sends failure notifications to a real address', function () {
    expect(config('backup.notifications.mail.to'))->not->toBe('your@example.com');
});
