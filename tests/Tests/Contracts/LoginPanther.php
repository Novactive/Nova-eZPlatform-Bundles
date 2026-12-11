<?php

/**
 * eZ Platform Bundles Mono Repo Project.
 *
 * @author    Novactive - Sébastien Morel <s.morel@novactive.com> aka Plopix <morel.seb@gmail.com>
 * @copyright 2020 Novactive
 * @license   MIT
 */

declare(strict_types=1);

namespace Novactive\eZPlatform\Bundles\Tests\Contracts;

use Novactive\eZPlatform\Bundles\Tests\BrowserHelper;
use Symfony\Component\DomCrawler\Crawler as BaseCrawler;

trait LoginPanther
{
    public function logAdmin(BrowserHelper $helper): BaseCrawler
    {
        $crawler = $helper->get('/admin/login');

        $this->assertStringContainsString('ibexa-login-view', $helper->client()->getPageSource());

        $form = $crawler->filter('.ibexa-login-view form');
        $form->form(
            [
                '_username' => 'admin',
                '_password' => 'publish',
            ]
        );
        $form->submit();

        $tab = '.ibexa-main-menu';
        return $helper->waitFor($tab);
    }
}
