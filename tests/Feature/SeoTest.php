<?php

beforeEach(function () {
    config(['app.url' => 'https://hcr.example.test']);
});

it('points the canonical URL and share image at APP_URL, whatever host the request used', function () {
    $this->get('http://other-host.test/')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="https://hcr.example.test/">', escape: false)
        ->assertSee('<meta property="og:image" content="https://hcr.example.test/og-image.png">', escape: false)
        ->assertSee('<meta name="twitter:card" content="summary_large_image">', escape: false)
        ->assertSee('<meta name="robots" content="index, follow, max-image-preview:large">', escape: false);
});

it('embeds valid WebApplication structured data', function () {
    $html = $this->get(route('home'))->assertOk()->getContent();

    preg_match('#<script type="application/ld\+json">(.+?)</script>#s', (string) $html, $matches);
    $data = json_decode($matches[1] ?? '', true, flags: JSON_THROW_ON_ERROR);

    expect($data)
        ->{'@type'}->toBe('WebApplication')
        ->url->toBe('https://hcr.example.test/')
        ->image->toBe('https://hcr.example.test/og-image.png')
        ->alternateName->toContain('ناسینەوەی پیتی دەستنووسی کوردی')
        ->and($data['isBasedOn']['url'])->toBe('https://doi.org/10.17632/f8z9jts5nb.3');
});

it('links to Kurdish OCR', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee('href="https://ocr.rebin.info"', escape: false);
});

it('serves robots.txt that keeps crawlers out of endpoints and links the sitemap', function () {
    $this->get('/robots.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Disallow: /api/')
        ->assertSee('Disallow: /demo/')
        ->assertSee('Sitemap: https://hcr.example.test/sitemap.xml')
        ->assertDontSee('Disallow: /'."\n");
});

it('lists the home page in sitemap.xml', function () {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
        ->assertSee('<loc>https://hcr.example.test/</loc>', escape: false);
});

it('ships the 1200x630 share image', function () {
    expect(array_slice((array) getimagesize(public_path('og-image.png')), 0, 2))->toBe([1200, 630]);
});
