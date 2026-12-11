<?php

declare(strict_types=1);

use TasteLab\Curation\Data\FontLookup;

it('bundles at least 1,500 font families from Google Fonts and common foundries', function (): void {
    $lookup = new FontLookup;
    $all = $lookup->all();

    expect(count($all))->toBeGreaterThanOrEqual(1500);
});

it('classifies serif, sans, mono, display, variable, and Next.js hashed font names', function (): void {
    $lookup = new FontLookup;

    expect($lookup->classify('Inter'))->toBe('sans')
        ->and($lookup->classify('"Helvetica Neue"'))->toBe('sans')
        ->and($lookup->classify('Sohne-Var'))->toBe('sans')
        ->and($lookup->classify('__Inter_e8ce0c'))->toBe('sans')
        ->and($lookup->classify('Playfair Display'))->toBe('serif')
        ->and($lookup->classify('Tiempos Headline'))->toBe('serif')
        ->and($lookup->classify('Adobe Garamond Pro'))->toBe('serif')
        ->and($lookup->classify('JetBrains Mono'))->toBe('mono')
        ->and($lookup->classify('SF Mono'))->toBe('mono')
        ->and($lookup->classify('Druk Wide'))->toBe('display')
        ->and($lookup->classify('Bangers'))->toBe('display')
        ->and($lookup->classify('sans-serif'))->toBe('sans')
        ->and($lookup->classify('Crimson Text – Semi Bold'))->toBe('serif')
        ->and($lookup->classify('Crimson Text &#8211'))->toBe('serif')
        ->and(FontLookup::normalizeName('WooCommerce'))->toBeNull()
        ->and(FontLookup::normalizeName('eicons'))->toBeNull()
        ->and($lookup->classify('UnknownBoutiqueFoundryXYZ'))->toBeNull();
});
