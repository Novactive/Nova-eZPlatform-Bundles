<?php

/**
 * NovaeZ2FABundle.
 *
 * @package   NovaeZ2FABundle
 *
 * @author    Maxim Strukov <maxim.strukov@almaviacx.com>
 * @copyright 2021 AlmaviaCX
 * @license   https://github.com/Novactive/NovaeZ2FA/blob/main/LICENSE
 */

namespace Novactive\Bundle\eZ2FABundle\Controller\Admin;

use Ibexa\Contracts\AdminUi\Controller\Controller;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Core\MVC\Symfony\Routing\Generator\UrlAliasGenerator;
use Ibexa\Core\MVC\Symfony\Security\User;
use Novactive\Bundle\eZ2FABundle\Core\SiteAccessAwareAuthenticatorResolver;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class TwoFactorAuthAdminController extends Controller
{
    public function resetForUserAction(
        int $userId,
        SiteAccessAwareAuthenticatorResolver $saAuthenticatorResolver,
        UserService $userService,
        RouterInterface $router,
        PermissionResolver $permissionResolver
    ): RedirectResponse {
        if (!$permissionResolver->hasAccess('2fa_management', 'all_functions')) {
            throw new AccessDeniedException('Limited access !!!');
        }

        $apiUser = $userService->loadUser($userId);
        $saAuthenticatorResolver->deleteUserAuthSecretAndEmail(new User($apiUser));

        return new RedirectResponse(
            $router->generate(
                UrlAliasGenerator::INTERNAL_CONTENT_VIEW_ROUTE,
                [
                    'contentId' => $apiUser->contentInfo->id,
                    'locationId' => $apiUser->contentInfo->mainLocationId,
                ]
            ).
            '#ez-tab-location-view-reset-for-user#tab'
        );
    }
}
