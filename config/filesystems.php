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

        // Super admin › Database backups: a private Railway bucket. Connecting the bucket to the
        // service in Railway adds its variables (any of these names works); nothing is in the code.
        'backups' => [
            'driver' => 's3',
            'key' => env('BACKUP_S3_KEY', env('ACCESS_KEY_ID', env('AWS_ACCESS_KEY_ID'))),
            'secret' => env('BACKUP_S3_SECRET', env('SECRET_ACCESS_KEY', env('AWS_SECRET_ACCESS_KEY'))),
            'region' => env('BACKUP_S3_REGION', env('REGION', env('AWS_DEFAULT_REGION', 'auto'))),
            'bucket' => env('BACKUP_S3_BUCKET', env('BUCKET', env('AWS_S3_BUCKET_NAME', env('AWS_BUCKET')))),
            'endpoint' => env('BACKUP_S3_ENDPOINT', env('ENDPOINT', env('AWS_ENDPOINT_URL', env('AWS_ENDPOINT')))),
            'use_path_style_endpoint' => (bool) env('BACKUP_S3_PATH_STYLE', false),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        // Files merchants upload for Product documents and Order downloads: the same private
        // bucket, under documents/. Never public; shoppers download through Growvia's links.
        'documents' => [
            'driver' => 's3',
            'key' => env('BACKUP_S3_KEY', env('ACCESS_KEY_ID', env('AWS_ACCESS_KEY_ID'))),
            'secret' => env('BACKUP_S3_SECRET', env('SECRET_ACCESS_KEY', env('AWS_SECRET_ACCESS_KEY'))),
            'region' => env('BACKUP_S3_REGION', env('REGION', env('AWS_DEFAULT_REGION', 'auto'))),
            'bucket' => env('BACKUP_S3_BUCKET', env('BUCKET', env('AWS_S3_BUCKET_NAME', env('AWS_BUCKET')))),
            'endpoint' => env('BACKUP_S3_ENDPOINT', env('ENDPOINT', env('AWS_ENDPOINT_URL', env('AWS_ENDPOINT')))),
            'use_path_style_endpoint' => (bool) env('BACKUP_S3_PATH_STYLE', false),
            'root' => 'documents',
            'visibility' => 'private',
            'throw' => true,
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
