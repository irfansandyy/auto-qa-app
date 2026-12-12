<?php

return [
    'home' => 'Back to workspace',
    'help' => 'Open help',
    'back' => 'Go back',
    'meta' => 'TRACE · HTTP :code',
    403 => [
        'title' => 'Access denied',
        'description' => 'Your account cannot open this page. Check that you are signed in with the right account or ask the project owner for access.',
    ],
    404 => [
        'title' => 'Page not found',
        'description' => 'The page may have moved, or the project or run no longer exists. Check the address or return to your workspace.',
    ],
    419 => [
        'title' => 'Session expired',
        'description' => 'This page stayed open too long and its security token expired. Go back, refresh the page, and try again.',
    ],
    429 => [
        'title' => 'Too many requests',
        'description' => 'You sent several requests in a short time. Wait a moment, then try again.',
    ],
    500 => [
        'title' => 'Server error',
        'description' => 'TRACE could not load this page because of a server error. Try again in a moment. If it happens again, share the page address with the maintainer.',
    ],
    503 => [
        'title' => 'Under maintenance',
        'description' => 'TRACE is being updated. Try again in a few minutes.',
    ],
];
