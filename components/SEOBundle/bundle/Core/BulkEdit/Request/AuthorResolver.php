<?php

/**
 * NovaeZSEOBundle AuthorResolver.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Contracts\Core\Repository\Values\User\User;

/**
 * Looks up request authors (users) in sudo mode, so the answer does not depend on the current user's rights.
 */
class AuthorResolver
{
    public function __construct(
        private readonly Repository $repository,
        private readonly UserService $userService
    ) {
    }

    /**
     * The author, or null when the user no longer exists.
     */
    public function load(int $userId): ?User
    {
        try {
            return $this->repository->sudo(fn (): User => $this->userService->loadUser($userId));
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * Login of the author, or null when the user no longer exists.
     */
    public function login(int $userId): ?string
    {
        return $this->load($userId)?->login;
    }
}
