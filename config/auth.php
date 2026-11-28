<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Reset Password
    |--------------------------------------------------------------------------
    | Tautan reset mengarah ke URL frontend SPA pada origin yang sama.
    | Frontend menampilkan formulir reset di /?reset=... (lihat DEPLOY.md).
    */

    'resets' => [
        'url' => env('APP_URL').'/reset-password',
    ],

    'expire' => 60,

    'throttle' => 60,

];
