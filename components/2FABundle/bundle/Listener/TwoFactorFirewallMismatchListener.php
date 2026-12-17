<?php

/**
 * NovaeZ2FABundle.
 *
 * Backport of scheb/2fa security fixes (7.17.0 / 8.10.0) to scheb/2fa 5.13.2.
 *
 * @license   https://github.com/Novactive/NovaeZ2FA/blob/main/LICENSE
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZ2FABundle\Listener;

use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Rejects a TwoFactorToken that belongs to a different firewall than the one handling the check request
 * (GHSA-fgvw-q2h6-f5rx).
 */
final class TwoFactorFirewallMismatchListener implements EventSubscriberInterface
{
    /**
     * @var object Symfony\Bundle\SecurityBundle\Security\FirewallMap
     */
    private $firewallMap;

    public function __construct($firewallMap)
    {
        $this->firewallMap = $firewallMap;
    }

    public static function getSubscribedEvents(): array
    {
        return [TwoFactorAuthenticationEvents::ATTEMPT => ['onAttempt', 255]];
    }

    public function onAttempt(TwoFactorAuthenticationEvent $event): void
    {
        $config = $this->firewallMap->getFirewallConfig($event->getRequest());
        if (null === $config || $config->getName() !== $event->getToken()->getFirewallName()) {
            throw new AccessDeniedException('Two-factor token does not belong to this firewall.');
        }
    }
}
