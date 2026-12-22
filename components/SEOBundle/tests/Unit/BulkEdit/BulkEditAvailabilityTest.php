<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Novactive\Bundle\eZSEOBundle\DependencyInjection\BulkEditAvailability;
use PHPUnit\Framework\TestCase;

class BulkEditAvailabilityTest extends TestCase
{
    private const MESSENGER = ['IbexaMessengerBundle' => 'Ibexa\\Bundle\\Messenger\\IbexaMessengerBundle'];

    public function testEnabledWhenMessengerAndLibraryPresent(): void
    {
        self::assertTrue(BulkEditAvailability::isEnabled(self::MESSENGER, static fn (): bool => true));
    }

    public function testDisabledWithoutMessenger(): void
    {
        $always = static fn (): bool => true;
        self::assertFalse(BulkEditAvailability::isEnabled(['FooBundle' => 'Foo\\FooBundle'], $always));
        self::assertFalse(BulkEditAvailability::isEnabled([], $always));
    }

    public function testDisabledWithoutLibrary(): void
    {
        $asked = [];
        $result = BulkEditAvailability::isEnabled(self::MESSENGER, static function (string $class) use (&$asked): bool {
            $asked[] = $class;

            return false;
        });
        self::assertFalse($result);
        self::assertSame([BulkEditAvailability::SPREADSHEET_CLASS], $asked);
    }

    public function testDefaultClassExistsCheck(): void
    {
        self::assertSame(
            class_exists(BulkEditAvailability::SPREADSHEET_CLASS),
            BulkEditAvailability::isEnabled(self::MESSENGER)
        );
    }
}
