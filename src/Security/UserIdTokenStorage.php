<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Security;

use OpenTelemetry\SemConv\Incubating\Attributes\UserIncubatingAttributes;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;

/** Records user.id when the firewall stores the token; reading it would start the session on a lazy firewall. */
final class UserIdTokenStorage extends TokenStorage
{
    public function setToken(?TokenInterface $token = null): void
    {
        parent::setToken($token);

        $userId = $token?->getUserIdentifier() ?? '';
        if ('' !== $userId) {
            MainSpan::current()?->setAttribute(UserIncubatingAttributes::USER_ID, $userId);
        }
    }
}
