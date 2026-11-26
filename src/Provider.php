<?php

declare(strict_types=1);

/*
 * Nolviko Menu editor extension (2026-11-26, PLG-08): rename, hide and reorder the main menu, add links and
 * dropdowns, from the admin panel. Core keeps no menu storage; this is a menu filter (extension API 1.4.0).
 */

use Doctrine\DBAL\Connection;
use Nolviko\Core\Container\Lazy;
use Nolviko\Core\Extensions\ExtensionContext;
use Nolviko\Core\Extensions\ExtensionProvider;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\ThemeRequest;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\RouteDefinition;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Permissions\Domain\PermissionDefinition;
use Nolviko\Modules\Permissions\Domain\PermissionType;
use Nolviko\Modules\Users\Http\RequestSubject;
use NolvikoExt\Menu\AdminHandler;
use NolvikoExt\Menu\MenuConfig;
use NolvikoExt\Menu\MenuFilter;

require_once __DIR__ . '/MenuConfig.php';
require_once __DIR__ . '/MenuFilter.php';
require_once __DIR__ . '/AdminHandler.php';

return new class implements ExtensionProvider {
    public function register(ExtensionContext $context): void
    {
        $directory = $context->storage();
        $context->service(
            'nolviko.menu.viewer',
            static fn(ThemeRequest $request, Closure $subjects): Closure => static fn(): bool
                => $request->request !== null && $subjects()->of($request->request)->userId !== null,
            [ThemeRequest::class, new Lazy(RequestSubject::class)],
        );
        $member = $context->lazy('nolviko.menu.viewer');
        // Order 100: after every other extension's menu items, so they can be moved and renamed too.
        $context->menu(static function (array $items) use ($directory, $member): array {
            $config = MenuConfig::load($directory);
            $config->remember($items);

            return MenuFilter::apply($config->data, $items, $member()());
        }, 100);

        $context->permission(new PermissionDefinition('nolviko.menu.manage', PermissionType::Bool, default: true));
        $context->route(
            new RouteDefinition(
                AdminHandler::ROUTE,
                '/ext/nolviko/menu/admin',
                ['GET', 'POST'],
                requiresHttps: true,
            ),
            'nolviko.menu.manage',
            static fn(
                MessageTranslator $translator,
                TemplateRenderer $views,
                RequestSubject $subjects,
                AdminSession $admin,
                CsrfTokens $csrf,
                Router $router,
                Session $session,
                Connection $db,
                ErrorResponder $errors,
            ): AdminHandler => new AdminHandler(
                $translator,
                $views,
                $subjects,
                $admin,
                $csrf,
                $router,
                $session,
                new DbalAdminAudit($db),
                $errors,
                static fn(): MenuConfig => MenuConfig::load($directory),
            ),
            [
                MessageTranslator::class, TemplateRenderer::class, RequestSubject::class, AdminSession::class,
                CsrfTokens::class, Router::class, Session::class, Connection::class, ErrorResponder::class,
            ],
        );
        $context->adminPage(AdminHandler::ROUTE);
    }
};
