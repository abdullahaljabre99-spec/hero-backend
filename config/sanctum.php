<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => array_values(array_unique(array_filter(array_map(
        'trim',
        array_merge(explode(',', env('SANCTUM_STATEFUL_DOMAINS', '')), [
            'localhost',
            'localhost:3000',
            'localhost:5173',
            'localhost:5174',
            '127.0.0.1',
            '127.0.0.1:5173',
            '127.0.0.1:5174',
            '127.0.0.1:8000',
            '::1',
        ]),
    )))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['identity', 'web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. This will override any values set in the token's
    | "expires_at" attribute, but first-party sessions are not affected.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Token lifetime (F-07)
    |--------------------------------------------------------------------------
    |
    | Minutes after creation at which a personal access token stops authenticating. Default: 480
    | (8 hours, one working day), so a leaked or forgotten token has a bounded life. Override with
    | SANCTUM_TOKEN_EXPIRATION_MINUTES. Setting it to 0 disables expiry; that is NOT recommended for
    | production. Expired rows are removed daily by `sanctum:prune-expired` (see routes/console.php).
    | AuthController also stamps `expires_at` on each token it issues, so the lifetime is enforced
    | per token even if this value is later changed.
    */
    'expiration' => (static function () {
        $minutes = (int) env('SANCTUM_TOKEN_EXPIRATION_MINUTES', 480);

        return $minutes > 0 ? $minutes : null;
    })(),

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of numerous
    | security scanning initiatives maintained by open source platforms
    | that notify developers if they commit tokens into repositories.
    |
    | See: https://docs.github.com/en/code-security/secret-scanning/about-secret-scanning
    |
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
