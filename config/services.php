<?php

$desktopCodex = '/Applications/ChatGPT.app/Contents/Resources/codex-cli/bin/codex';

return [
    'reminders' => ['binary' => env('BENCH_NOTIFICATION_BIN', (getenv('HOME') ?: '').'/Applications/我的工作台.app/Contents/MacOS/Workbench')],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'codex' => [
        'model' => env('BENCH_CODEX_MODEL'),
        'binary' => env('BENCH_CODEX_BIN', is_executable($desktopCodex) ? $desktopCodex : 'codex'),
        'roots' => explode(',', env('BENCH_CODEX_ROOTS', implode(',', array_map(
            fn (string $name): string => getenv('HOME').'/'.$name, ['Projects', 'Code', 'Documents']
        )))),
    ],
    'knowledge' => [
        'root' => env('BENCH_KNOWLEDGE_ROOT', (getenv('HOME') ?: '').'/knowledge'),
    ],

    'planner' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
    ],
];
