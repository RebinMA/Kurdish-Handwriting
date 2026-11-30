<?php

/**
 * Boot the application again with AUTH_ENABLED set, so routes are registered accordingly.
 */
function bootWithAuthEnabled(bool $enabled): void
{
    $value = $enabled ? 'true' : 'false';
    putenv("AUTH_ENABLED={$value}");
    $_ENV['AUTH_ENABLED'] = $_SERVER['AUTH_ENABLED'] = $value;

    test()->refreshApplication();
}

afterEach(function () {
    bootWithAuthEnabled(true);
});

it('registers no account routes when AUTH_ENABLED is off', function () {
    bootWithAuthEnabled(false);

    foreach (['/login', '/register', '/forgot-password', '/dashboard', '/settings/profile', '/passkeys/login/options'] as $path) {
        $this->get($path)->assertNotFound();
    }

    $this->post('/login', ['email' => 'a@example.com', 'password' => 'secret'])->assertNotFound();
    $this->get(route('home'))->assertOk();
});

it('registers the account routes when AUTH_ENABLED is on', function () {
    bootWithAuthEnabled(true);

    $this->get('/login')->assertOk();
    $this->get('/dashboard')->assertRedirect('/login');
});
