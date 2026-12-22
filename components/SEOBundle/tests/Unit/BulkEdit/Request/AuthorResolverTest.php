<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Request;

use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Repository\Values\User\User;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\AuthorResolver;
use PHPUnit\Framework\TestCase;

class AuthorResolverTest extends TestCase
{
    private bool $inSudo = false;

    private function resolver(): AuthorResolver
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('sudo')->willReturnCallback(
            function (callable $callback) use ($repository) {
                $this->inSudo = true;
                try {
                    return $callback($repository);
                } finally {
                    $this->inSudo = false;
                }
            }
        );
        $userService = $this->createStub(UserService::class);
        $userService->method('loadUser')->willReturnCallback(
            function (int $userId): User {
                self::assertTrue($this->inSudo, 'users are loaded in sudo mode');
                if (14 !== $userId) {
                    throw new NotFoundException('user', $userId);
                }

                return new User(['login' => 'jdoe']);
            }
        );

        return new AuthorResolver($repository, $userService);
    }

    public function testExistingAuthor(): void
    {
        $resolver = $this->resolver();

        self::assertSame('jdoe', $resolver->load(14)?->login);
        self::assertSame('jdoe', $resolver->login(14));
    }

    public function testDeletedAuthor(): void
    {
        $resolver = $this->resolver();

        self::assertNull($resolver->load(99));
        self::assertNull($resolver->login(99));
    }
}
