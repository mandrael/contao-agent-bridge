<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\Service\HttpRequestCounter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class HttpRequestCounterTest extends TestCase
{
    public function testCountsPerHostAcrossCopiesFromWithOptions(): void
    {
        $inner = new MockHttpClient([new MockResponse('[]'), new MockResponse('[]'), new MockResponse('[]'), new MockResponse('[]')]);
        $counter = new HttpRequestCounter($inner);

        $counter->request('GET', 'https://nominatim.example/search?q=Musterweg+1');
        $counter->withOptions(['timeout' => 5])->request('GET', 'https://nominatim.example/search?q=x');
        $counter->request('GET', '/shrink', ['base_uri' => 'https://api.example']);
        $counter->withOptions(['base_uri' => 'https://base.example'])->request('GET', '/resource');

        $this->assertEquals((object) ['nominatim.example' => 2, 'api.example' => 1, 'base.example' => 1], $counter->counts()['http_requests']);
        $this->assertArrayNotHasKey('http_blocked', $counter->counts());
        // MockHttpClient::withOptions() zählt in einer Kopie; der ursprüngliche Client sah zwei.
        $this->assertSame(2, $inner->getRequestsCount());
    }

    public function testBlockedRequestsNeverReachTheClient(): void
    {
        $inner = new MockHttpClient([new MockResponse('[]')]);
        $counter = new HttpRequestCounter($inner);
        $counter->block();

        try {
            $counter->withOptions([])->request('GET', 'https://nominatim.example/search?q=x');
            $this->fail('A blocked request must fail.');
        } catch (TransportExceptionInterface) {
        }

        $this->assertSame(0, $inner->getRequestsCount());
        $this->assertEquals((object) [], $counter->counts()['http_requests'], 'Only requests handed to the client count');
        $this->assertEquals((object) ['nominatim.example' => 1], $counter->counts()['http_blocked']);
        $this->assertSame(1, $counter->refusedCount());
    }
}
