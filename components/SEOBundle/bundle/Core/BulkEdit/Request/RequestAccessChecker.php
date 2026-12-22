<?php

/**
 * NovaeZSEOBundle RequestAccessChecker.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Rights of the current back-office user on bulk edit requests.
 */
class RequestAccessChecker
{
    public function __construct(private readonly PermissionResolver $permissionResolver)
    {
    }

    public function canCreate(): bool
    {
        return $this->hasAccess('create');
    }

    public function canViewAll(): bool
    {
        return $this->hasAccess('view_all');
    }

    public function getCurrentUserId(): int
    {
        return (int) $this->permissionResolver->getCurrentUserReference()->getUserId();
    }

    public function isOwner(BulkEditRequest $request): bool
    {
        return $request->getAuthorId() === $this->getCurrentUserId();
    }

    public function canView(BulkEditRequest $request): bool
    {
        return $this->isOwner($request) || $this->canViewAll();
    }

    /**
     * @throws AccessDeniedException
     */
    public function assertCanCreate(): void
    {
        $this->assert($this->canCreate());
    }

    /**
     * Pages of the module (list, example file) are open to users who may create or view all requests.
     *
     * @throws AccessDeniedException
     */
    public function assertCanAccessModule(): void
    {
        $this->assert($this->canCreate() || $this->canViewAll());
    }

    /**
     * @throws AccessDeniedException
     */
    public function assertCanView(BulkEditRequest $request): void
    {
        $this->assert($this->canView($request));
    }

    /**
     * Only the author may confirm or cancel a request.
     *
     * @throws AccessDeniedException
     */
    public function assertCanDecide(BulkEditRequest $request, bool $requireCreate): void
    {
        $this->assert((!$requireCreate || $this->canCreate()) && $this->isOwner($request));
    }

    private function hasAccess(string $function): bool
    {
        return (bool) $this->permissionResolver->hasAccess('novaseobundle.bulk_edit', $function);
    }

    private function assert(bool $granted): void
    {
        if (!$granted) {
            throw new AccessDeniedException('Limited access !!!');
        }
    }
}
