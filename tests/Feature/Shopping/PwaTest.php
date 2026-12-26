<?php

test('the app ships a valid installable web manifest', function () {
    $path = public_path('manifest.webmanifest');

    expect($path)->toBeFile();

    $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['name'])->toBe('Family Calendar')
        ->and($manifest['start_url'])->toBe('/calendar')
        ->and($manifest['display'])->toBe('standalone')
        ->and($manifest['theme_color'])->toBe('#2563eb')
        ->and($manifest['icons'])->toBeArray();

    foreach ($manifest['icons'] as $icon) {
        $iconPath = public_path(ltrim($icon['src'], '/'));

        expect($iconPath)->toBeFile();

        [$width, $height] = getimagesize($iconPath);

        expect($width.'x'.$height)->toBe($icon['sizes'])
            ->and($icon['type'])->toBe('image/png');
    }
});

test('the root template links the manifest and ios web app meta tags', function () {
    $this->withoutVite()
        ->get(route('login'))
        ->assertOk()
        ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)
        ->assertSee('<meta name="apple-mobile-web-app-capable" content="yes">', false)
        ->assertSee('<meta name="theme-color" content="#2563eb">', false)
        ->assertSee('<link rel="apple-touch-icon" href="/apple-touch-icon.png">', false);
});
