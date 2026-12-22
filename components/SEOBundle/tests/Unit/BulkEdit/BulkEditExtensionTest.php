<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\AuthorResolver;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Twig\BulkEditExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

class BulkEditExtensionTest extends TestCase
{
    /** @var list<int> */
    private array $lookedUp = [];

    private function extension(): BulkEditExtension
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $params = [], ?string $domain = null): string => $domain.'|'.$id.'|'.
                json_encode($params)
        );

        $authors = $this->createStub(AuthorResolver::class);
        $authors->method('login')->willReturnCallback(
            function (int $userId): ?string {
                $this->lookedUp[] = $userId;

                return 14 === $userId ? 'jdoe' : null;
            }
        );

        return new BulkEditExtension($translator, $authors);
    }

    public function testEmptyReasonGivesEmptyString(): void
    {
        $extension = $this->extension();
        self::assertSame('', $extension->translateReason(null));
        self::assertSame('', $extension->translateReason(''));
    }

    public function testReasonIsTranslatedWithParams(): void
    {
        $reason = RowReason::encode('bulk_edit.error.unknown_host', ['%host%' => 'foo.test']);

        self::assertSame(
            'bulk_edit|bulk_edit.error.unknown_host|{"%host%":"foo.test"}',
            $this->extension()->translateReason($reason)
        );
    }

    public function testPlainReasonIsUsedAsKey(): void
    {
        self::assertSame('bulk_edit|some text|[]', $this->extension()->translateReason('some text'));
    }

    public function testDiff(): void
    {
        $row = new BulkEditRow(new BulkEditRequest(1, 'f.xlsx'), 2, 'https://a.test/x', [
            'title' => 'New',
            'robots' => 'noindex',
            'jsonld' => ['a' => 1],
        ]);
        $row->setOldValues(['title' => 'Old', 'jsonld' => null]);

        self::assertSame([
            ['meta' => 'title', 'old' => 'Old', 'new' => 'New'],
            ['meta' => 'robots', 'old' => '', 'new' => 'noindex'],
            ['meta' => 'jsonld', 'old' => '', 'new' => '{"a":1}'],
        ], $this->extension()->getDiff($row));
    }

    public function testAuthorNameIsLookedUpOncePerAuthor(): void
    {
        $extension = $this->extension();

        self::assertSame('jdoe', $extension->getAuthorName(14));
        self::assertSame('#99', $extension->getAuthorName(99), 'deleted user');
        self::assertSame('jdoe', $extension->getAuthorName(14));
        self::assertSame('#99', $extension->getAuthorName(99));
        self::assertSame([14, 99], $this->lookedUp);

        $extension->reset();
        $extension->getAuthorName(14);
        self::assertSame([14, 99, 14], $this->lookedUp);
    }

    public function testRegistersFilterAndFunctions(): void
    {
        $extension = $this->extension();
        self::assertSame('novaseo_bulk_reason', $extension->getFilters()[0]->getName());
        self::assertSame(
            ['novaseo_bulk_diff', 'novaseo_bulk_author'],
            array_map(static fn ($function) => $function->getName(), $extension->getFunctions())
        );
    }
}
