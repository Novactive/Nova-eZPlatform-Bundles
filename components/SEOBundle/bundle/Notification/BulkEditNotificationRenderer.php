<?php

/**
 * NovaeZSEOBundle BulkEditNotificationRenderer.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Notification;

use Ibexa\Contracts\Core\Repository\Values\Notification\Notification;
use Ibexa\Core\Notification\Renderer\NotificationRenderer;
use Ibexa\Core\Notification\Renderer\TypedNotificationRendererInterface;
use Novactive\Bundle\eZSEOBundle\Controller\Admin\BulkEditController;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestNotifier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Renders the bulk edit notifications (browser request context).
 *
 * One service is registered per notification type, so that each type gets its own label in the type filter of the
 * notifications page (Ibexa builds that filter from one label per type).
 */
class BulkEditNotificationRenderer implements NotificationRenderer, TypedNotificationRendererInterface
{
    private const MESSAGES = [
        RequestNotifier::TYPE_CONFIRM => ['bulk_edit.notification.confirm', 'about-info'],
        RequestNotifier::TYPE_DONE => ['bulk_edit.notification.done', 'checkmark'],
        RequestNotifier::TYPE_FAILED => ['bulk_edit.notification.failed', 'warning'],
    ];

    private const TYPE_LABELS = [
        RequestNotifier::TYPE_CONFIRM => 'bulk_edit.notification.type_label.confirm',
        RequestNotifier::TYPE_DONE => 'bulk_edit.notification.type_label.done',
        RequestNotifier::TYPE_FAILED => 'bulk_edit.notification.type_label.failed',
    ];

    public function __construct(
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
        private RequestStack $requestStack,
        private TranslatorInterface $translator,
        private string $type = RequestNotifier::TYPE_DONE
    ) {
    }

    public function render(Notification $notification): string
    {
        [$key, $icon] = self::MESSAGES[$notification->type] ?? self::MESSAGES[RequestNotifier::TYPE_DONE];

        $baseTemplate = '@ibexadesign/account/notifications/list_item.html.twig';
        if ($this->requestStack->getCurrentRequest()?->attributes->getBoolean('render_all')) {
            $baseTemplate = '@ibexadesign/account/notifications/list_item_all.html.twig';
        }

        return $this->twig->render(
            '@NovaeZSEO/platform_admin/bulk_edit/notification.html.twig',
            [
                'notification' => $notification,
                'icon' => $icon,
                'content' => $this->translator->trans(
                    $key,
                    ['%id%' => $notification->data['requestId'] ?? ''],
                    RowReason::TRANSLATION_DOMAIN
                ),
                'created_at' => $notification->created,
                'template_to_extend' => $baseTemplate,
            ]
        );
    }

    public function generateUrl(Notification $notification): ?string
    {
        if (!isset($notification->data['requestId'])) {
            return null;
        }

        return $this->urlGenerator->generate(
            BulkEditController::ROUTE_SHOW,
            ['id' => $notification->data['requestId']]
        );
    }

    public function getTypeLabel(): string
    {
        return $this->translator->trans(
            self::TYPE_LABELS[$this->type] ?? self::TYPE_LABELS[RequestNotifier::TYPE_DONE],
            [],
            RowReason::TRANSLATION_DOMAIN
        );
    }
}
