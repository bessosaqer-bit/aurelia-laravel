<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Aurelia Store Admin Passcode
    |--------------------------------------------------------------------------
    |
    | Optional passcode used for quick admin login via POST /api/auth/admin-passcode.
    | Kept inside config so `php artisan config:cache` never returns null.
    |
    */
    'admin_passcode' => env('ADMIN_PASSCODE', ''),

    /*
    |--------------------------------------------------------------------------
    | Store Base Currency
    |--------------------------------------------------------------------------
    */
    'currency' => env('STORE_CURRENCY', 'ILS'),
    'currency_symbol' => env('STORE_CURRENCY_SYMBOL', '₪'),

    /*
    |--------------------------------------------------------------------------
    | Gemini AI Beauty Suite (Server-Side Only)
    |--------------------------------------------------------------------------
    |
    | Configure GEMINI_API_KEY in `.env` (or Render Environment Variables).
    | Kept inside config so `php artisan config:cache` always reads it safely.
    |
    */
    'gemini_api_key' => env('GEMINI_API_KEY', ''),
    'gemini_model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
    'gemini_api_base' => env('GEMINI_API_BASE', 'https://generativelanguage.googleapis.com/v1beta'),
];
