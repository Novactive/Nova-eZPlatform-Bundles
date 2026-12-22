<?php

/**
 * NovaeZSEOBundle BulkEditMenu.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <novaseobundle@novactive.com>
 * @copyright 2019 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Listener;

use Ibexa\AdminUi\Menu\Event\ConfigureMenuEvent;
use Novactive\Bundle\eZSEOBundle\Controller\Admin\BulkEditController;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestAccessChecker;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;

class BulkEditMenu
{
    public function __construct(protected RequestAccessChecker $accessChecker)
    {
    }

    public function onMenuConfigure(ConfigureMenuEvent $event): void
    {
        if (!$this->accessChecker->canCreate() && !$this->accessChecker->canViewAll()) {
            return;
        }

        $metadataMenu = AdminTopMenu::getSeoMenu($event->getMenu())
            ->addChild('nova_seo_metadata')
            ->setLabel('bulk_edit.menu.group')
            ->setExtra('translation_domain', RowReason::TRANSLATION_DOMAIN);

        $metadataMenu
            ->addChild('nova_bulk_edit_list', ['route' => BulkEditController::ROUTE_LIST])
            ->setLabel('bulk_edit.menu.label')
            ->setExtra('translation_domain', RowReason::TRANSLATION_DOMAIN);
    }
}
