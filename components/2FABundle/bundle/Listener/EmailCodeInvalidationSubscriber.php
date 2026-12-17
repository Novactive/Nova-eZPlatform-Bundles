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

use Novactive\Bundle\eZ2FABundle\Core\UserRepository;
use Novactive\Bundle\eZ2FABundle\Entity\UserEmailAuth;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Invalidates the email auth code once used (GHSA-m8jq-f39r-5m82).
 * The code is replaced by a random unguessable value, never by an empty string:
 * the email provider compares with "===", so an empty code would validate an empty input.
 */
final class EmailCodeInvalidationSubscriber implements EventSubscriberInterface
{
    /**
     * @var UserRepository
     */
    private $userRepository;

    public function __construct(UserRepository $userRepository)
    {
        $this->userRepository = $userRepository;
    }

    public static function getSubscribedEvents(): array
    {
        return [TwoFactorAuthenticationEvents::SUCCESS => ['onSuccess', 0]];
    }

    public function onSuccess(TwoFactorAuthenticationEvent $event): void
    {
        $user = $event->getToken()->getUser();
        if (!$user instanceof UserEmailAuth) {
            return;
        }

        $code = bin2hex(random_bytes(16));
        $user->setEmailAuthCode($code);
        $this->userRepository->updateEmailAuthenticationCode($user->getAPIUser()->getUserId(), $code);
    }
}
