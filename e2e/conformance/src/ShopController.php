<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Conformance;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Traceway\OpenTelemetryBundle\BaggageInterface;
use Traceway\OpenTelemetryBundle\TracingInterface;
use Twig\Environment;

/** Uses everything the bundle instruments, in success and in failure. */
final class ShopController
{
    public function __construct(
        private readonly string $upstream,
        private readonly HttpClientInterface $httpClient,
        private readonly Client $guzzle,
        private readonly TagAwareCacheInterface $cache,
        private readonly Connection $database,
        private readonly Environment $twig,
        private readonly MessageBusInterface $bus,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly TracingInterface $tracing,
        private readonly BaggageInterface $baggage,
        private readonly NotifierInterface $notifier,
        private readonly RateLimiterFactoryInterface $ordersLimiter,
    ) {
    }

    public function item(string $id): Response
    {
        $this->database->fetchOne("SELECT 'private-literal'");
        $this->database->fetchOne('SELECT 1');
        $this->cache->get('private-cache-key', static fn (): int => 1);
        $this->twig->render('page');
        $this->bus->dispatch(new Order());

        $state = match ($this->baggage->all()) {
            [] => 'empty',
            ['experiment' => 'run-'.$id] => 'current',
            default => 'unexpected',
        };

        return new Response($id, headers: ['Content-Type' => 'text/plain', 'X-Test-Baggage' => $state]);
    }

    public function checkout(): Response
    {
        $this->tracing->trace('checkout', static fn (): bool => true);
        $limiter = $this->ordersLimiter->create('private-limiter-key');
        $limiter->consume();
        $limiter->consume();
        $this->notifier->send(new Notification('private-notification', ['browser']), new Recipient('private-recipient@example.org'));

        $this->httpClient->request('GET', $this->upstream.'/ok?token=x')->getContent();
        $this->httpClient->request('POST', $this->upstream.'/missing', ['body' => 'abc'])->getStatusCode();
        self::ignoreFailure(fn () => $this->httpClient->request('GET', 'http://127.0.0.1:1/')->getStatusCode());
        $this->guzzle->get($this->upstream.'/ok');

        $this->cache->get('price', static fn (): int => 1);
        $this->cache->get('price', static fn (): int => 1);
        $this->cache->delete('price');
        $this->cache->invalidateTags(['catalog']);

        $this->database->executeStatement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $this->database->executeStatement('INSERT INTO users (name) VALUES (?)', ['Ada']);
        $this->database->fetchAllAssociative('SELECT u.* FROM users u JOIN users v ON u.id = v.id WHERE u.id = 1');
        $this->database->transactional(static fn (): bool => true);
        self::ignoreFailure(fn () => $this->database->fetchOne('SELECT * FROM missing'));

        $this->twig->render('page');
        $this->bus->dispatch(new Order());
        $this->bus->dispatch(new Order(isValid: false));
        $this->mailer->send((new Email())->from('shop@example.com')->to('ada@example.com')->subject('Order')->text('Thanks'));
        $this->logger->error('Order {id} failed', ['id' => 7, 'exception' => new \RuntimeException('Out of stock')]);

        return new Response('ok', headers: ['Content-Length' => '2']);
    }

    public function fail(): Response
    {
        throw new \LogicException('This page is broken');
    }

    public function stream(): Response
    {
        return new StreamedResponse(static function (): void {
            echo 'x';
        });
    }

    private static function ignoreFailure(\Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable) {
        }
    }
}
