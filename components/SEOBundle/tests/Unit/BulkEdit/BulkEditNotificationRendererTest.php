<?php

/**
 * NovaeZSEOBundle BulkEditNotificationRendererTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use DateTime;
use Ibexa\Contracts\Core\Repository\Values\Notification\Notification;
use Novactive\Bundle\eZSEOBundle\Notification\BulkEditNotificationRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

class BulkEditNotificationRendererTest extends TestCase
{
    private function notification(string $type, array $data = ['requestId' => 7]): Notification
    {
        return new Notification(['type' => $type, 'data' => $data, 'created' => new DateTime()]);
    }

    public function testGenerateUrl(): void
    {
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->expects(self::once())->method('generate')
            ->with('novaseo_bulk_edit_show', ['id' => 7])->willReturn('/bulk/7');
        $renderer = new BulkEditNotificationRenderer(
            $this->createMock(Environment::class),
            $router,
            new RequestStack(),
            $this->createMock(TranslatorInterface::class)
        );

        self::assertSame('/bulk/7', $renderer->generateUrl($this->notification('novaseo_bulk_done')));
        $router2 = $this->createMock(UrlGeneratorInterface::class);
        $router2->expects(self::never())->method('generate');
        $renderer2 = new BulkEditNotificationRenderer(
            $this->createMock(Environment::class),
            $router2,
            new RequestStack(),
            $this->createMock(TranslatorInterface::class)
        );
        self::assertNull($renderer2->generateUrl($this->notification('novaseo_bulk_done', [])));
    }

    #[DataProvider('provideTypes')]
    public function testRender(string $type, string $key): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::once())->method('trans')
            ->with($key, ['%id%' => 7], 'bulk_edit')->willReturn('text');
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->with(
            '@NovaeZSEO/platform_admin/bulk_edit/notification.html.twig',
            self::callback(static fn (array $ctx): bool => 'text' === $ctx['content'] &&
                '@ibexadesign/account/notifications/list_item.html.twig' === $ctx['template_to_extend'])
        )->willReturn('<html>');

        $renderer = new BulkEditNotificationRenderer(
            $twig,
            $this->createMock(UrlGeneratorInterface::class),
            new RequestStack(),
            $translator
        );

        self::assertSame('<html>', $renderer->render($this->notification($type)));
    }

    #[DataProvider('provideRenderAll')]
    public function testRenderChoosesBaseTemplate(?bool $renderAll, string $expected): void
    {
        $requestStack = new RequestStack();
        if (null !== $renderAll) {
            $requestStack->push(new Request([], [], ['render_all' => $renderAll]));
        }
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->with(
            self::anything(),
            self::callback(static fn (array $ctx): bool => $expected === $ctx['template_to_extend'])
        )->willReturn('<html>');

        $renderer = new BulkEditNotificationRenderer(
            $twig,
            $this->createMock(UrlGeneratorInterface::class),
            $requestStack,
            $this->createMock(TranslatorInterface::class)
        );

        self::assertSame('<html>', $renderer->render($this->notification('novaseo_bulk_done')));
    }

    public static function provideRenderAll(): array
    {
        return [
            'no request' => [null, '@ibexadesign/account/notifications/list_item.html.twig'],
            'dropdown' => [false, '@ibexadesign/account/notifications/list_item.html.twig'],
            'full page' => [true, '@ibexadesign/account/notifications/list_item_all.html.twig'],
        ];
    }

    #[DataProvider('provideTypeLabels')]
    public function testGetTypeLabel(?string $type, string $key): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::once())->method('trans')
            ->with($key, [], 'bulk_edit')->willReturn('Label');
        $arguments = [
            $this->createMock(Environment::class),
            $this->createMock(UrlGeneratorInterface::class),
            new RequestStack(),
            $translator,
        ];
        if (null !== $type) {
            $arguments[] = $type;
        }
        $renderer = new BulkEditNotificationRenderer(...$arguments);

        self::assertSame('Label', $renderer->getTypeLabel());
    }

    public static function provideTypeLabels(): array
    {
        return [
            'default' => [null, 'bulk_edit.notification.type_label.done'],
            'confirm' => ['novaseo_bulk_confirm', 'bulk_edit.notification.type_label.confirm'],
            'done' => ['novaseo_bulk_done', 'bulk_edit.notification.type_label.done'],
            'failed' => ['novaseo_bulk_failed', 'bulk_edit.notification.type_label.failed'],
            'unknown' => ['other', 'bulk_edit.notification.type_label.done'],
        ];
    }

    public static function provideTypes(): array
    {
        return [
            ['novaseo_bulk_confirm', 'bulk_edit.notification.confirm'],
            ['novaseo_bulk_done', 'bulk_edit.notification.done'],
            ['novaseo_bulk_failed', 'bulk_edit.notification.failed'],
        ];
    }
}
