<?php

return [
    'google_client_secret' => env('GOOGLE_CLIENT_SECRET'),
    'google_authorized_user' => env('GOOGLE_AUTHORIZED_USER'),
    'spreadsheet_name' => env('GOOGLE_SPREADSHEET_NAME', 'OMAD_Tracker'),
    'spreadsheet_id' => env('GOOGLE_SPREADSHEET_ID'),
    'sheet_in' => env('GOOGLE_SHEET_IN', 'IN'),
    'sheet_out' => env('GOOGLE_SHEET_OUT', 'OUT'),
    'shortcut_secret_key' => env('SHORTCUT_SECRET_KEY'),
    'cache_ttl' => (int) env('TRACKER_CACHE_TTL', 60),
];
