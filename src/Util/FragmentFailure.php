<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Fragment\FragmentRendererInterface;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Recognises the kernel.exception a fragment renderer dispatches for logging, with the parent request, when it ignores an error.
 *
 * @internal
 */
final class FragmentFailure
{
    public static function isReportedBy(ExceptionEvent $event): bool
    {
        if (HttpKernelInterface::SUB_REQUEST !== $event->getRequestType()) {
            return false;
        }

        // Nothing on the event tells the two apart before Symfony 8.1, so look at who dispatched it.
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            if (is_a($class, FragmentRendererInterface::class, true)) {
                return true;
            }
            if (HttpKernel::class === $class) {
                return false;
            }
        }

        return false;
    }
}
