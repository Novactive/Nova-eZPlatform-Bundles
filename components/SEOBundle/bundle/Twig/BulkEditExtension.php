<?php

/**
 * NovaeZSEOBundle BulkEditExtension.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Twig;

use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\AuthorResolver;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig helpers of the bulk metadata edit pages.
 */
class BulkEditExtension extends AbstractExtension implements ResetInterface
{
    /** @var array<int, string> */
    private array $authorNames = [];

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly AuthorResolver $authorResolver
    ) {
    }

    public function getFilters(): array
    {
        return [new TwigFilter('novaseo_bulk_reason', [$this, 'translateReason'])];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('novaseo_bulk_diff', [$this, 'getDiff']),
            new TwigFunction('novaseo_bulk_author', [$this, 'getAuthorName']),
        ];
    }

    /**
     * Login of a request author, "#<id>" when the user no longer exists. Each author is looked up once.
     */
    public function getAuthorName(int $userId): string
    {
        return $this->authorNames[$userId] ??= $this->authorResolver->login($userId) ?? '#'.$userId;
    }

    public function reset(): void
    {
        $this->authorNames = [];
    }

    /**
     * Translates a stored row reason (see RowReason); null or empty gives an empty string.
     */
    public function translateReason(?string $reason): string
    {
        return RowReason::translate($this->translator, $reason);
    }

    /**
     * One entry per meta of the row new values, in the order of the file.
     *
     * @return list<array{meta: string, old: string, new: string}>
     */
    public function getDiff(BulkEditRow $row): array
    {
        $oldValues = $row->getOldValues();
        $diff = [];
        foreach ($row->getNewValues() as $meta => $new) {
            $diff[] = [
                'meta' => (string) $meta,
                'old' => $this->stringify($oldValues[$meta] ?? null),
                'new' => $this->stringify($new),
            ];
        }

        return $diff;
    }

    private function stringify(mixed $value): string
    {
        if (null === $value) {
            return '';
        }
        if (\is_scalar($value)) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
