<?php

return [
    'site_id' => env('GROWWITHAI_SITE_ID', ''),
    'key_id' => env('GROWWITHAI_KEY_ID', ''),
    'signing_secret' => env('GROWWITHAI_SIGNING_SECRET', ''),
    'secondary_key_id' => env('GROWWITHAI_SECONDARY_KEY_ID'),
    'secondary_signing_secret' => env('GROWWITHAI_SECONDARY_SIGNING_SECRET'),
    'secondary_expires_at' => env('GROWWITHAI_SECONDARY_EXPIRES_AT'),
    'site_url' => env('SITE_URL', env('APP_URL', 'https://example.com')),
    'blog_base_path' => env('GROWWITHAI_BLOG_BASE_PATH', '/blog'),
    'media_output_dir' => function_exists('public_path') ? public_path('uploads/gwa') : (getcwd() . '/public/uploads/gwa'),
    'media_public_prefix' => env('GROWWITHAI_MEDIA_PUBLIC_PREFIX', '/api/growwithai/v1/media'),
    'require_https' => env('GWA_REQUIRE_HTTPS') !== null
        ? filter_var(env('GWA_REQUIRE_HTTPS'), FILTER_VALIDATE_BOOLEAN)
        : env('APP_ENV', 'production') === 'production',
];
