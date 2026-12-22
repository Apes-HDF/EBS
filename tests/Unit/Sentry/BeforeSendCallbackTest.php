<?php

declare(strict_types=1);

namespace App\Tests\Unit\Sentry;

use App\Sentry\BeforeSendCallback;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class BeforeSendCallbackTest extends TestCase
{
    /**
     * @dataProvider ignoredProvider
     */
    public function testClientErrorsAreNotSent(\Throwable $exception): void
    {
        self::assertNull($this->send($exception));
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function ignoredProvider(): iterable
    {
        yield '404' => [new NotFoundHttpException()];
        yield '403' => [new AccessDeniedHttpException()];
        yield 'access denied' => [new AccessDeniedException()];
        yield 'authentication' => [new AuthenticationException()];
    }

    public function testServerErrorsAreSent(): void
    {
        self::assertInstanceOf(Event::class, $this->send(new \RuntimeException('boom')));
        self::assertInstanceOf(Event::class, $this->send(new ServiceUnavailableHttpException()));
    }

    /**
     * @dataProvider dbConnectionErrorProvider
     */
    public function testDbConnectionErrorsAreNotSentOutsideProd(\Throwable $exception): void
    {
        self::assertNull($this->send($exception, 'nonprod'));
    }

    /**
     * @dataProvider dbConnectionErrorProvider
     */
    public function testDbConnectionErrorsAreSentInProdOrUnknownEnvironment(\Throwable $exception): void
    {
        foreach (['production', 'prod', null, '', 'whatever'] as $environment) {
            self::assertInstanceOf(Event::class, $this->send($exception, $environment), (string) $environment);
        }
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function dbConnectionErrorProvider(): iterable
    {
        $refused = PdoDriverException::new(new \PDOException('SQLSTATE[08006] [7] connection to server failed: Connection refused'));

        yield 'connection refused' => [new ConnectionException($refused, null)];
        yield 'connection lost' => [new ConnectionLost(PdoDriverException::new(new \PDOException('SQLSTATE[57P01]: terminating connection due to administrator command')), null)];
        yield 'raw PDO 08006' => [new \PDOException('SQLSTATE[08006] [7] FATAL: database "app" does not exist')];
        yield 'raw PDO admin shutdown' => [new \PDOException('SQLSTATE[57P01]: Admin shutdown: 7 FATAL: terminating connection due to administrator command')];
        yield 'driver exception 08006' => [$refused];
        yield 'wrapped by messenger' => [new TransportException('Transport failed', 0, new ConnectionException($refused, null))];
    }

    public function testOtherErrorsAreSentOutsideProd(): void
    {
        self::assertInstanceOf(Event::class, $this->send(new \RuntimeException('boom'), 'nonprod'));
        self::assertInstanceOf(Event::class, $this->send(new \PDOException('SQLSTATE[23505]: Unique violation'), 'nonprod'));
        self::assertInstanceOf(Event::class, $this->send(new TransportException('Transport failed', 0, new \LogicException('boom')), 'nonprod'));
    }

    public function testEventWithoutExceptionIsSent(): void
    {
        self::assertInstanceOf(Event::class, (new BeforeSendCallback())(Event::createEvent(), null));
    }

    private function send(\Throwable $exception, ?string $environment = null): ?Event
    {
        $event = Event::createEvent();
        $event->setEnvironment($environment);

        return (new BeforeSendCallback())($event, EventHint::fromArray(['exception' => $exception]));
    }
}
