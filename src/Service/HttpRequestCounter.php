<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Zählt die HTTP-Anfragen, die ein Schreibbefehl serverseitig über den Symfony-HttpClient auslöst (z. B. Nominatim im
 * onsubmit_callback von mandrael/contao-member-directory, TinyPNG beim Upload), je Host; nie URL oder Parameter (dort
 * steht z. B. die Adresse eines Menschen). Gezählt wird, was an den Client übergeben wurde (Wiederholungen und
 * Weiterleitungen innerhalb des Clients zählen einmal). Im Probelauf scheitert jede Anfrage, bevor sie das Haus verlässt;
 * sie steht dann unter http_blocked. Browser-Anfragen (Karten, Kacheln) und eigene Clients ohne diesen Dienst sieht er nicht.
 */
#[AsDecorator(decorates: 'http_client', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
class HttpRequestCounter implements HttpClientInterface
{
    /** @var \ArrayObject<string, mixed> geteilt mit Kopien aus withOptions() */
    private \ArrayObject $state;

    private string|null $baseHost = null;

    public function __construct(#[AutowireDecorated] private HttpClientInterface $inner)
    {
        $this->state = new \ArrayObject(['blocked' => false, 'hosts' => [], 'refused' => [], 'thrown' => []]);
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: self::host($options['base_uri'] ?? null) ?? $this->baseHost ?? '?');

        if ($this->state['blocked']) {
            $this->add('refused', $host);
            $e = new TransportException(\sprintf('contao-agent-bridge: no network requests during a dry run (%s).', $host));
            $this->state['thrown'] = [...$this->state['thrown'], $e];

            throw $e;
        }

        $response = $this->inner->request($method, $url, $options);
        $this->add('hosts', $host);

        return $response;
    }

    public function stream(ResponseInterface|iterable $responses, float|null $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->inner = $this->inner->withOptions($options);
        $clone->baseHost = self::host($options['base_uri'] ?? null) ?? $this->baseHost;

        return $clone;
    }

    public function block(): void
    {
        $this->state['blocked'] = true;
    }

    public function refusedCount(): int
    {
        return array_sum($this->state['refused']);
    }

    /**
     * Ist $e (oder eine Ursache in der Kette) eine Anfrage, die dieser Zähler im Probelauf verhindert hat?
     */
    public function isRefusal(\Throwable $e): bool
    {
        for ($x = $e; null !== $x; $x = $x->getPrevious()) {
            if (\in_array($x, $this->state['thrown'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, object> http_requests je Host (an den Client übergeben); http_blocked, wenn der Probelauf Anfragen verhindert hat
     */
    public function counts(): array
    {
        return ['http_requests' => (object) $this->state['hosts']] + ([] !== $this->state['refused'] ? ['http_blocked' => (object) $this->state['refused']] : []);
    }

    private function add(string $key, string $host): void
    {
        $hosts = $this->state[$key];
        $hosts[$host] = ($hosts[$host] ?? 0) + 1;
        $this->state[$key] = $hosts;
    }

    private static function host(mixed $uri): string|null
    {
        return \is_string($uri) ? (parse_url($uri, PHP_URL_HOST) ?: null) : null;
    }
}
