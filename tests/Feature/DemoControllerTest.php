<?php

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;

/**
 * Laravel skips CSRF checks while running tests; turn the check back on.
 */
function enforceCsrf(): void
{
    app()->bind(PreventRequestForgery::class, fn (Application $app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
}

describe('show', function () {
    it('renders the demo page with both tabs', function () {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('dir="rtl" lang="ckb"', escape: false)
            ->assertSee('One letter')
            ->assertSee('Write text')
            ->assertSee('Drawings are not stored');
    });

    it('hides server mode by default', function () {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('data-server-mode="false"', escape: false)
            ->assertDontSee('name="mode"', escape: false)
            ->assertSee('Runs entirely in your browser');
    });

    it('offers server mode when it is enabled', function () {
        config(['hcr.server_mode' => true]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('data-server-mode="true"', escape: false)
            ->assertSee('id="mode-server"', escape: false);
    });
});

it('answers 404 on the demo endpoint when server mode is off', function () {
    fakeClassifier();

    $this->postJson(route('demo.classify'), ['file' => UploadedFile::fake()->image('drawing.png', 280, 280)])
        ->assertNotFound();
});

describe('classify', function () {
    beforeEach(function () {
        config(['hcr.server_mode' => true]);
    });

    it('classifies a drawing without authentication, even with the API switched off', function () {
        config(['hcr.api_enabled' => false]);
        fakeClassifier();

        $this->postJson(route('demo.classify'), ['file' => UploadedFile::fake()->image('drawing.png', 280, 280)])
            ->assertOk()
            ->assertJsonPath('data.predictions.0.letter', 'ب')
            ->assertJsonPath('data.mode', 'server');
    });

    it('rejects a request without a CSRF token', function () {
        enforceCsrf();
        fakeClassifier();

        $this->postJson(route('demo.classify'), ['file' => UploadedFile::fake()->image('drawing.png', 280, 280)])
            ->assertStatus(419)
            ->assertJsonPath('error.code', 'csrf_mismatch');
    });

    it('accepts a request with the session CSRF token', function () {
        enforceCsrf();
        fakeClassifier();

        $this->withSession(['_token' => 'demo-token'])
            ->postJson(route('demo.classify'), ['file' => UploadedFile::fake()->image('drawing.png', 280, 280)], ['X-CSRF-TOKEN' => 'demo-token'])
            ->assertOk();
    });

    it('returns 422 for an upload that is not an image', function () {
        fakeClassifier();

        $this->postJson(route('demo.classify'), ['file' => UploadedFile::fake()->create('drawing.txt', 1, 'text/plain')])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
    });

    it('returns 429 after the configured number of requests per IP', function () {
        config(['hcr.rate_per_minute' => 1]);
        fakeClassifier();

        $this->postJson(route('demo.classify'), ['file' => UploadedFile::fake()->image('a.png', 280, 280)])->assertOk();

        $this->postJson(route('demo.classify'), ['file' => UploadedFile::fake()->image('b.png', 280, 280)])
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'rate_limited');
    });
});
