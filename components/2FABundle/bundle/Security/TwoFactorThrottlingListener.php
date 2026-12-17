<?php

/**
 * NovaeZ2FABundle.
 *
 * Backport of scheb/2fa security fixes (7.17.0 / 8.10.0) to scheb/2fa 5.13.2.
 *
 * @license   https://github.com/Novactive/NovaeZ2FA/blob/main/LICENSE
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZ2FABundle\Security;

use Scheb\TwoFactorBundle\Security\Http\Authenticator\Passport\Credentials\TwoFactorCodeCredentials;
use Scheb\TwoFactorBundle\Security\Http\Authenticator\Passport\TwoFactorPassport;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Gives the 2FA passport a UserBadge so Symfony's LoginThrottlingListener applies to the 2FA check
 * (GHSA-mjv9-m7xm-x45p). The identifier is an HMAC so the throttling key (stored in cache and exposed as
 * LAST_USERNAME) neither leaks the user identifier nor collides with the login throttling key.
 *
 * Registered on each 2FA firewall dispatcher by TwoFactorSecurityCompilerPass.
 */
final class TwoFactorThrottlingListener implements EventSubscriberInterface
{
    /**
     * @var string
     */
    private $secret;

    public function __construct(string $secret)
    {
        $this->secret = $secret;
    }

    public static function getSubscribedEvents(): array
    {
        // Must run before LoginThrottlingListener (2080)
        return [CheckPassportEvent::class => ['checkPassport', 2090]];
    }

    public function checkPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (
            !$passport instanceof TwoFactorPassport ||
            !$passport->hasBadge(TwoFactorCodeCredentials::class) ||
            $passport->hasBadge(UserBadge::class)
        ) {
            return;
        }

        $token = $passport->getTwoFactorToken();
        $identifier = hash_hmac(
            'sha256',
            (string) $token->getCurrentTwoFactorProvider()."\0".$token->getUserIdentifier(),
            $this->secret
        );
        $user = $passport->getUser();

        $passport->addBadge(new UserBadge($identifier, static function () use ($user) {
            return $user;
        }));
    }
}
