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
];
