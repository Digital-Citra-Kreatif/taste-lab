<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Taste\SourceKind;
use App\Models\Taste\Source;
use Illuminate\Database\Seeder;

/**
 * Seeds the curated design galleries and own portfolio source from SPEC §6.2.
 */
class SourcesSeeder extends Seeder
{
    public function run(): void
    {
        $sources = [
            [
                'name' => 'Awwwards',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://www.awwwards.com/websites/sites_of_the_day/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?awwwards\.com/sites/[^/]+/?$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['awwwards.com', 'assets.awwwards.com'],
                ],
                'active' => true,
            ],
            [
                'name' => 'Godly',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://godly.website/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?godly\.website/website/[^/]+/?$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['godly.website'],
                ],
                'active' => true,
            ],
            [
                'name' => 'Land-book',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://land-book.com/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?land-book\.com/websites/\d+[^/]*$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['land-book.com'],
                ],
                'active' => true,
            ],
            [
                'name' => 'Siteinspire',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://www.siteinspire.com/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?siteinspire\.com/websites/[^/]+/?$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['siteinspire.com'],
                ],
                'active' => true,
            ],
            [
                'name' => 'Lapa Ninja',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://www.lapa.ninja/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?lapa\.ninja/post/[^/]+/?$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['lapa.ninja'],
                ],
                'active' => true,
            ],
            [
                'name' => 'One Page Love',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://onepagelove.com/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?onepagelove\.com/(?!tag/|category/|templates/|inspiration/|about|submit)[^/?]+/?$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['onepagelove.com'],
                ],
                'active' => true,
            ],
            [
                'name' => 'Minimal Gallery',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://minimal.gallery/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?minimal\.gallery/(?!tag/|category/|about|submit)[^/?]+/?$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['minimal.gallery'],
                ],
                'active' => true,
            ],
            [
                'name' => 'Httpster',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://httpster.net/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?httpster\.net/website/[^/]+/?$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['httpster.net'],
                ],
                'active' => true,
            ],
            [
                'name' => 'Hoverstat.es',
                'kind' => SourceKind::Gallery->value,
                'config' => [
                    'url' => 'https://www.hoverstat.es/',
                    'discovery_mode' => 'scrape_then_details',
                    'detail_url_pattern' => '#^https?://(www\.)?hoverstat\.es/features/[^/]+/?$#i',
                    'max_detail_pages' => 25,
                    'wait_ms' => 2500,
                    'outbound_exclude_hosts' => ['hoverstat.es'],
                ],
                'active' => true,
            ],
            [
                'name' => 'imajiner.id/portfolio',
                'kind' => SourceKind::Own->value,
                'config' => [
                    'url' => 'https://imajiner.id/portfolio',
                    'seed_file' => '/home/henry/Desktop/projects/design-library/portfolio-sources.md',
                    'wait_ms' => 2500,
                ],
                'active' => true,
            ],
        ];

        foreach ($sources as $source) {
            Source::query()->updateOrCreate(
                [
                    'name' => $source['name'],
                    'kind' => $source['kind'],
                ],
                [
                    'config' => $source['config'],
                    'active' => $source['active'],
                ],
            );
        }
    }
}
