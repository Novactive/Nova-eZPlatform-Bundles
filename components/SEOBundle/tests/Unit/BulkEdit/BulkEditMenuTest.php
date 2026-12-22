<?php

/**
 * NovaeZSEOBundle BulkEditMenuTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Ibexa\AdminUi\Menu\Event\ConfigureMenuEvent;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Knp\Menu\MenuFactory;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestAccessChecker;
use Novactive\Bundle\eZSEOBundle\Listener\AdminTopMenu;
use Novactive\Bundle\eZSEOBundle\Listener\BulkEditMenu;
use PHPUnit\Framework\TestCase;

class BulkEditMenuTest extends TestCase
{
    /**
     * @param array<string, bool|array<mixed>> $grants
     */
    private function buildMenu(array $grants): \Knp\Menu\ItemInterface
    {
        $resolver = $this->createMock(PermissionResolver::class);
        $resolver->method('hasAccess')->willReturnCallback(
            static fn (string $module, string $function) => $grants[$function] ?? false
        );
        $factory = new MenuFactory();
        $menu = $factory->createItem('root');
        $checker = new RequestAccessChecker($resolver);
        (new BulkEditMenu($checker))->onMenuConfigure(new ConfigureMenuEvent($factory, $menu));

        return $menu;
    }

    public function testNoAccessLeavesMenuUnchanged(): void
    {
        self::assertCount(0, $this->buildMenu([])->getChildren());
    }

    public function testCreateAccessAddsEntry(): void
    {
        $menu = $this->buildMenu(['create' => true]);
        // The plain MenuFactory has no routing extension, so only the child's presence is checked.
        self::assertNotNull($menu['nova_create_redirect']['nova_seo_metadata']->getChild('nova_bulk_edit_list'));
    }

    public function testViewAllWithLimitationArrayAddsEntry(): void
    {
        self::assertNotNull(
            $this->buildMenu(['view_all' => [['limitation' => 'x']]])->getChild('nova_create_redirect')
        );
    }

    public function testEntryJoinsAnExistingSeoFolder(): void
    {
        $factory = new MenuFactory();
        $menu = $factory->createItem('root');
        $resolver = $this->createConfiguredStub(PermissionResolver::class, ['hasAccess' => true]);
        $event = new ConfigureMenuEvent($factory, $menu);
        (new AdminTopMenu($resolver))->onMenuConfigure($event);
        (new BulkEditMenu(new RequestAccessChecker($resolver)))->onMenuConfigure($event);

        self::assertCount(1, $menu->getChildren());
        $seo = $menu['nova_create_redirect'];
        self::assertSame(['nova_seo_redirect', 'nova_seo_metadata'], array_keys($seo->getChildren()));
        self::assertSame(
            ['nova_create_redirect_list', 'nova_import_redirect_url', 'nova_history_import_redirect_url'],
            array_keys($seo['nova_seo_redirect']->getChildren())
        );
        self::assertSame(['nova_bulk_edit_list'], array_keys($seo['nova_seo_metadata']->getChildren()));
    }
}
