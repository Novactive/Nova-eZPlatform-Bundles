<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\DependencyInjection;

/**
 * Single source of truth telling whether the optional bulk metadata edit feature is available.
 * It requires the Ibexa Messenger bundle and PhpSpreadsheet.
 */
final class BulkEditAvailability
{
    public const SPREADSHEET_CLASS = 'PhpOffice\\PhpSpreadsheet\\IOFactory';

    /**
     * @param array<string, string> $kernelBundles value of the "kernel.bundles" parameter (name => FQCN)
     * @param callable|null         $classExists   seam replacing class_exists() (receives the class name)
     */
    public static function isEnabled(array $kernelBundles, ?callable $classExists = null): bool
    {
        $classExists ??= static fn (string $class): bool => class_exists($class);

        return \in_array('Ibexa\\Bundle\\Messenger\\IbexaMessengerBundle', $kernelBundles, true) &&
            (bool) $classExists(self::SPREADSHEET_CLASS);
    }
}
