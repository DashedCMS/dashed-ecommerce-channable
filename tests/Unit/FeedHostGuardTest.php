<?php

namespace Dashed\DashedEcommerceChannable\Tests\Unit;

use RuntimeException;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Dashed\DashedEcommerceChannable\Classes\FeedHostGuard;

/**
 * Kale PHPUnit-klasse: het Testbench-harnas van dit pakket boot niet zonder dashed-core (cms()).
 * De bewaking krijgt daarom alles als argument en leunt niet op config() of de container.
 */
class FeedHostGuardTest extends TestCase
{
    private function payload(string $link, int $id = 1): string
    {
        return json_encode(['id' => $id, 'title' => 'Waxinelichthouder', 'link' => $link], JSON_UNESCAPED_SLASHES);
    }

    public static function localSiteUrls(): array
    {
        return [
            'lovora.test' => ['https://lovora.test'],
            'localhost' => ['http://localhost:8000'],
            'ip-adres' => ['http://127.0.0.1'],
            'lokale tld' => ['https://shop.local'],
            'lege url' => [''],
        ];
    }

    #[DataProvider('localSiteUrls')]
    public function test_it_refuses_a_local_site_url_before_anything_is_written(string $appUrl): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('lokale omgeving');

        new FeedHostGuard($appUrl, []);
    }

    public function test_it_accepts_a_production_url(): void
    {
        $this->assertInstanceOf(FeedHostGuard::class, new FeedHostGuard('https://lovora.nl', []));
    }

    public function test_it_lets_links_with_the_site_host_through_also_with_www_and_capitals(): void
    {
        $guard = new FeedHostGuard('https://lovora.nl', []);

        $guard->assertPayload($this->payload('https://lovora.nl/producten/waxinelichthouder-vlecht-brons'));
        $guard->assertPayload($this->payload('https://www.Lovora.nl/producten/waxinelichthouder-vlecht-goud'));

        $this->assertSame(0, $guard->withoutHost());
    }

    public function test_it_refuses_a_link_to_another_host_even_when_the_site_url_is_production(): void
    {
        $guard = new FeedHostGuard('https://lovora.nl', []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('product 4144 linkt naar lovora.test');

        $guard->assertPayload($this->payload('https://lovora.test/producten/waxinelichthouder-vlecht-brons', 4144));
    }

    public function test_it_allows_an_extra_host_when_it_is_set_explicitly(): void
    {
        $guard = new FeedHostGuard('https://lovora.nl', ['lovora.de']);

        $guard->assertPayload($this->payload('https://lovora.de/de/produkte/vase'));

        $this->assertSame(0, $guard->withoutHost());
    }

    public function test_it_counts_empty_and_relative_links_without_stopping_the_feed(): void
    {
        $guard = new FeedHostGuard('https://lovora.nl', []);

        $guard->assertPayload($this->payload(''));
        $guard->assertPayload($this->payload('/producten/vaas'));
        $guard->assertPayload(json_encode(['id' => 3]));

        $this->assertSame(3, $guard->withoutHost());
    }
}
