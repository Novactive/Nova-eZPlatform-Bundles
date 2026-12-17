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

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Authorization\Voter\CacheableVoterInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Denies IS_AUTHENTICATED while a two-factor authentication is still in progress
 * (GHSA-mm2v-6mcw-h2p4). Decorates the core voter: an additional voter would be
 * ineffective with the "affirmative" strategy.
 */
final class TwoFactorAwareAuthenticatedVoter implements VoterInterface, CacheableVoterInterface
{
    /**
     * @var VoterInterface
     */
    private $inner;

    public function __construct(VoterInterface $inner)
    {
        $this->inner = $inner;
    }

    public function vote(TokenInterface $token, $subject, array $attributes)
    {
        if (
            $token instanceof TwoFactorTokenInterface &&
            \in_array(AuthenticatedVoter::IS_AUTHENTICATED, $attributes, true)
        ) {
            return VoterInterface::ACCESS_DENIED;
        }

        return $this->inner->vote($token, $subject, $attributes);
    }

    public function supportsAttribute(string $attribute): bool
    {
        return !$this->inner instanceof CacheableVoterInterface || $this->inner->supportsAttribute($attribute);
    }

    public function supportsType(string $subjectType): bool
    {
        return !$this->inner instanceof CacheableVoterInterface || $this->inner->supportsType($subjectType);
    }
}
