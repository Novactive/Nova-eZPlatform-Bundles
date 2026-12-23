<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Request;

use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\User\UserReference;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestAccessChecker;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class RequestAccessCheckerTest extends TestCase
{
    /** @var array<string, bool> */
    private array $policies = [];

    private function checker(): RequestAccessChecker
    {
        $permissions = $this->createStub(PermissionResolver::class);
        $permissions->method('hasAccess')->willReturnCallback(
            fn (string $module, string $function) => 'novaseobundle.bulk_edit' === $module &&
                ($this->policies[$function] ?? false)
        );
        $permissions->method('getCurrentUserReference')->willReturn(
            $this->createConfiguredStub(UserReference::class, ['getUserId' => 14])
        );

        return new RequestAccessChecker($permissions);
    }

    public function testPolicies(): void
    {
        $this->policies = ['create' => true];
        $checker = $this->checker();

        self::assertTrue($checker->canCreate());
        self::assertFalse($checker->canViewAll());
        self::assertSame(14, $checker->getCurrentUserId());
        $checker->assertCanCreate();
        $checker->assertCanAccessModule();
    }

    public function testModuleNeedsCreateOrViewAll(): void
    {
        $this->policies = ['view_all' => true];
        $this->checker()->assertCanAccessModule();

        $this->policies = [];
        $this->expectException(AccessDeniedException::class);
        $this->checker()->assertCanAccessModule();
    }

    public function testCreateIsRequired(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->checker()->assertCanCreate();
    }

    public function testViewOwnOrAllRequests(): void
    {
        $checker = $this->checker();
        self::assertTrue($checker->isOwner(new BulkEditRequest(14, 'f.xlsx')));
        self::assertTrue($checker->canView(new BulkEditRequest(14, 'f.xlsx')));
        self::assertFalse($checker->canView(new BulkEditRequest(99, 'f.xlsx')));

        $this->policies = ['view_all' => true];
        $this->checker()->assertCanView(new BulkEditRequest(99, 'f.xlsx'));

        $this->policies = [];
        $this->expectException(AccessDeniedException::class);
        $this->checker()->assertCanView(new BulkEditRequest(99, 'f.xlsx'));
    }

    public function testOnlyTheAuthorDecides(): void
    {
        $this->checker()->assertCanDecide(new BulkEditRequest(14, 'f.xlsx'), false);

        $this->policies = ['create' => true, 'view_all' => true];
        $this->expectException(AccessDeniedException::class);
        $this->checker()->assertCanDecide(new BulkEditRequest(99, 'f.xlsx'), true);
    }

    public function testDecideMayRequireCreate(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->checker()->assertCanDecide(new BulkEditRequest(14, 'f.xlsx'), true);
    }
}
