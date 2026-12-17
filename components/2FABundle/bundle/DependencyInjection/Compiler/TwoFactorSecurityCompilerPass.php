<?php

/**
 * NovaeZ2FABundle.
 *
 * Backport of scheb/2fa security fixes (7.17.0 / 8.10.0) to scheb/2fa 5.13.2.
 *
 * @license   https://github.com/Novactive/NovaeZ2FA/blob/main/LICENSE
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZ2FABundle\DependencyInjection\Compiler;

use Novactive\Bundle\eZ2FABundle\Security\TwoFactorThrottlingListener;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * 1. Firewalls sharing a context with a 2FA firewall get its TwoFactorAccessListener (GHSA-q869-8pp7-f9fg),
 *    otherwise a 2FA-pending token is not restricted there.
 * 2. Registers the throttling listener on each 2FA firewall's own event dispatcher (GHSA-mjv9-m7xm-x45p),
 *    as LoginThrottlingListener only lives there.
 */
final class TwoFactorSecurityCompilerPass implements CompilerPassInterface
{
    private const ACCESS_LISTENER_PREFIX = 'security.authentication.access_listener.two_factor.';
    private const CONFIG_PREFIX = 'security.firewall.map.config.';
    private const CONTEXT_PREFIX = 'security.firewall.map.context.';

    public function process(ContainerBuilder $container): void
    {
        $contexts = [];
        $twoFactorByContext = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            if (0 !== strpos($id, self::CONFIG_PREFIX)) {
                continue;
            }

            $firewall = substr($id, \strlen(self::CONFIG_PREFIX));
            $contextName = $this->getContextName($definition) ?: $firewall;
            $contexts[$contextName][] = $firewall;
            if ($container->hasDefinition(self::ACCESS_LISTENER_PREFIX.$firewall)) {
                $twoFactorByContext[$contextName] = $firewall;
            }
        }

        foreach ($twoFactorByContext as $contextName => $twoFactorFirewall) {
            $listenerId = self::ACCESS_LISTENER_PREFIX.$twoFactorFirewall;
            foreach ($contexts[$contextName] as $firewall) {
                if (
                    $firewall !== $twoFactorFirewall &&
                    !$container->hasDefinition(self::ACCESS_LISTENER_PREFIX.$firewall)
                ) {
                    $this->injectListener($container, $firewall, $listenerId);
                }
            }
        }

        if ($container->hasDefinition(TwoFactorThrottlingListener::class)) {
            $throttling = $container->getDefinition(TwoFactorThrottlingListener::class);
            foreach ($twoFactorByContext as $firewall) {
                $throttling->addTag(
                    'kernel.event_subscriber',
                    ['dispatcher' => 'security.event_dispatcher.'.$firewall]
                );
            }
        }
    }

    /**
     * The firewall config is a ChildDefinition: its replaced arguments are keyed "index_N".
     */
    private function getContextName(Definition $definition): ?string
    {
        $arguments = $definition->getArguments();
        $context = $arguments['index_6'] ?? $arguments[6] ?? null;

        return \is_string($context) ? $context : null;
    }

    private function injectListener(ContainerBuilder $container, string $firewall, string $listenerId): void
    {
        $contextId = self::CONTEXT_PREFIX.$firewall;
        if (!$container->hasDefinition($contextId)) {
            return;
        }
        $iterator = $container->getDefinition($contextId)->getArgument(0);
        if (!$iterator instanceof IteratorArgument) {
            return;
        }

        // Must run before Symfony's AccessListener, which is the last listener.
        $listeners = $iterator->getValues();
        $position = \count($listeners);
        foreach ($listeners as $index => $listener) {
            if ($listener instanceof Reference && 'security.access_listener' === (string) $listener) {
                $position = $index;
                break;
            }
        }
        array_splice($listeners, $position, 0, [new Reference($listenerId)]);
        $iterator->setValues($listeners);
    }
}
