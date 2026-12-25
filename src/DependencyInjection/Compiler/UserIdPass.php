<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Traceway\OpenTelemetryBundle\Security\UserIdTokenStorage;

/**
 * Swaps SecurityBundle's token storage for {@see UserIdTokenStorage} when traces.record_user_id is on.
 */
final class UserIdPass implements CompilerPassInterface
{
    private const TOKEN_STORAGE_ID = 'security.untracked_token_storage';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('open_telemetry.traces.record_user_id') || true !== $container->getParameter('open_telemetry.traces.record_user_id')) {
            return;
        }

        if (!$container->hasDefinition(self::TOKEN_STORAGE_ID)) {
            throw new \LogicException('The "open_telemetry.traces.record_user_id" option requires symfony/security-bundle to be installed and enabled.');
        }

        $definition = $container->getDefinition(self::TOKEN_STORAGE_ID);
        if (TokenStorage::class === $definition->getClass()) {
            $definition->setClass(UserIdTokenStorage::class);
        }
    }
}
