<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        /*
         * The two backup destinations. Deliberately independent env blocks: the
         * point of a second bucket is surviving the first provider's bad day, so
         * nothing should force them onto the same account, region or vendor.
         * Any S3-compatible store works - AWS, DigitalOcean Spaces, Backblaze B2.
         */
        'backup_primary' => [
            'driver' => 's3',
            'key' => env('BACKUP_PRIMARY_ACCESS_KEY_ID'),
            'secret' => env('BACKUP_PRIMARY_SECRET_ACCESS_KEY'),
            'region' => env('BACKUP_PRIMARY_REGION'),
            'bucket' => env('BACKUP_PRIMARY_BUCKET'),
            'endpoint' => env('BACKUP_PRIMARY_ENDPOINT'),
            'use_path_style_endpoint' => env('BACKUP_PRIMARY_PATH_STYLE', false),
            'throw' => true,
            'report' => false,
        ],

        'backup_secondary' => [
            'driver' => 's3',
            'key' => env('BACKUP_SECONDARY_ACCESS_KEY_ID'),
            'secret' => env('BACKUP_SECONDARY_SECRET_ACCESS_KEY'),
            'region' => env('BACKUP_SECONDARY_REGION'),
            'bucket' => env('BACKUP_SECONDARY_BUCKET'),
            'endpoint' => env('BACKUP_SECONDARY_ENDPOINT'),
            'use_path_style_endpoint' => env('BACKUP_SECONDARY_PATH_STYLE', false),
            'throw' => true,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
