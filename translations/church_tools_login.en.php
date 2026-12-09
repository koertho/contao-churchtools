<?php

declare(strict_types=1);

return [
    'churchtools_login.button' => 'Sign in with ChurchTools',
    'churchtools_login.logged_in_as' => 'Signed in as %user%.',
    'churchtools_login.logout' => 'Logout',
    'churchtools_login.error.rate_limited' => 'Too many sign-in attempts. Please wait a moment and try again.',
    'churchtools_login.error.access_denied' => 'Sign-in via ChurchTools was cancelled.',
    'churchtools_login.error.state' => 'The sign-in session has expired or is invalid. Please start the sign-in again.',
    'churchtools_login.error.account_unavailable' => 'Sign-in is not possible. Please contact the administrator.',
    'churchtools_login.error.generic' => 'Sign-in via ChurchTools failed. Please try again.',
    'churchtools_login.backend.status_ready' => 'ChurchTools login is enabled.',
    'churchtools_login.backend.status_disabled' => 'ChurchTools login is not enabled.',
    'churchtools_login.backend.status_incomplete' => 'ChurchTools login is enabled, but configuration is incomplete (instance URL or client ID is missing).',
    'churchtools_login.backend.instance_url' => 'ChurchTools instance',
    'churchtools_login.backend.redirect_uri' => 'Redirect URI',
    'churchtools_login.backend.copy_hint' => 'Configure this redirect URI in your ChurchTools OAuth client.',
];
