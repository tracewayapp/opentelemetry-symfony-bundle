<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Util;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\ArticleController;
use Traceway\OpenTelemetryBundle\Util\CallableName;

final class CallableNameTest extends TestCase
{
    /**
     * @param callable(): mixed $callable
     */
    #[DataProvider('callableProvider')]
    public function testNamesTheCallable(callable $callable, string $full): void
    {
        self::assertSame($full, CallableName::full($callable));
    }

    /**
     * @return \Generator<string, array{callable, string}>
     */
    public static function callableProvider(): \Generator
    {
        $controller = new ArticleController();

        yield 'object and method' => [[$controller, 'show'], ArticleController::class.'::show'];
        yield 'class and static method' => [[self::class, 'staticMethod'], self::class.'::staticMethod'];
        yield 'invokable object' => [$controller, ArticleController::class.'::__invoke'];
        yield 'first-class callable of a method' => [$controller->show(...), ArticleController::class.'::show'];
        yield 'first-class callable of a function' => [strlen(...), 'strlen'];
        yield 'function name' => ['strlen', 'strlen'];
        yield 'anonymous closure' => [static fn () => null, 'closure'];
    }

    public static function staticMethod(): void
    {
    }
}
