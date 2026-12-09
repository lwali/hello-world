<?php

use Illuminate\Support\Str;

/*
| The database is the source of truth. The schema lives in database/sql as
| numbered SQL parts; Laravel only installs them and connects to them.
|
| One connection per database role the schema creates:
|   staff  -> a login that is a member of app_user            (staff web app)
|   member -> a login that is a member of member_app          (member app)
|   worker -> a login that is a member of notification_worker (message sender)
|   owner  -> the owner / migration login. Installs the SQL parts.
|             Never used by a web request.
*/

$pgsql = fn (string $role, string $defaultUser) => [
    'driver' => 'pgsql',
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '5432'),
    'database' => env('DB_DATABASE', 'ghala'),
    'username' => env("DB_{$role}_USERNAME", $defaultUser),
    'password' => env("DB_{$role}_PASSWORD", ''),
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'search_path' => 'public',
    'sslmode' => env('DB_SSLMODE', 'prefer'),
];

return [

    // Web requests use the staff connection unless a model or action says otherwise.
    'default' => 'staff',

    // The connection `php artisan migrate` installs the SQL parts through.
    'owner_connection' => 'owner',

    'connections' => [
        'staff' => $pgsql('STAFF', 'ghala_staff'),
        'member' => $pgsql('MEMBER', 'ghala_member'),
        'worker' => $pgsql('WORKER', 'ghala_worker'),
        'owner' => $pgsql('OWNER', 'ghala_owner'),
    ],

    // Laravel's own record of which SQL parts are installed. It sits in a
    // separate "laravel" schema that holds no church data.
    'migrations' => [
        'table' => 'laravel.migrations',
        'update_date_on_publish' => false,
    ],

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'ghala')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],

];
