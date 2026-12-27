<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\IntegrationEvent;

/** @internal Keep passports, tokens, users and authentication exceptions out of telemetry. */
final class SecuritySubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onEvent',
            LoginFailureEvent::class => 'onEvent',
            LogoutEvent::class => 'onEvent',
            SwitchUserEvent::class => 'onEvent',
        ];
    }

    public function onEvent(LoginSuccessEvent|LoginFailureEvent|LogoutEvent|SwitchUserEvent $event): void
    {
        try {
            IntegrationEvent::target()?->addEvent(match (true) {
                $event instanceof LoginSuccessEvent => 'traceway.security.login.success',
                $event instanceof LoginFailureEvent => 'traceway.security.login.failure',
                $event instanceof LogoutEvent => 'traceway.security.logout',
                $event instanceof SwitchUserEvent => 'traceway.security.switch_user',
            });
        } catch (\Throwable) {
            Health::record('security.event.failure');
        }
    }
}
