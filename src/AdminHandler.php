<?php

declare(strict_types=1);

namespace NolvikoExt\Menu;

use Closure;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminNavigation;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `/ext/nolviko/menu/admin` (2026-11-26): one table with every menu item — core's, other extensions' and custom
 * links — with position, label, hide, and for links inside a dropdown "move to the top level"; a row to add a link
 * or a dropdown group. No JavaScript needed: positions are numbers. Administrators only, with a password
 * confirmation from the last 15 minutes; every save is audited.
 */
final class AdminHandler implements RouteHandler
{
    public const ROUTE = 'nolviko.menu.admin';

    private const FLASH = '_nolviko_menu_notice';

    /** @param Closure(): MenuConfig $config */
    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly RequestSubject $subjects,
        private readonly AdminSession $admin,
        private readonly CsrfTokens $csrf,
        private readonly Router $router,
        private readonly Session $session,
        private readonly DbalAdminAudit $audit,
        private readonly ErrorResponder $errors,
        private readonly Closure $config,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $subject = $this->subjects->of($request);
        if ($subject->userId === null || !$subject->allows('admin.access')) {
            return $subject->userId === null
                ? InstallerPage::redirect($this->router->generate(CoreRoutes::LOGIN)) : $this->errors->denied();
        }

        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->admin->isFresh()) {
                $error = $this->text('reauth');
            } else {
                try {
                    $rows = $request->request->all()['items'] ?? [];
                    ($this->config)()->save(['items' => self::items(is_array($rows) ? $rows : [])]);
                    $this->audit->record((int) $subject->userId, 'nolviko.menu.saved');
                    $this->session->set(self::FLASH, $this->text('saved'));

                    return InstallerPage::redirect($this->router->generate(self::ROUTE));
                } catch (Throwable) {
                    $error = $this->text('error_failed');
                }
            }
        }

        $notice = $this->session->get(self::FLASH);
        $this->session->remove(self::FLASH);
        $body = (is_string($notice) ? '<p role="status">' . $this->e($notice) . '</p>' : '')
            . ($error === null ? '' : '<p role="alert">' . $this->e($error) . '</p>')
            . ($this->admin->isFresh() ? '' : '<p>' . $this->e($this->text('reauth_hint')) . ' <a href="'
                . $this->e($this->router->generate(CoreRoutes::ADMIN_REAUTH)) . '">'
                . $this->e($this->translator->translate('admin.reauth.title')) . '</a></p>')
            . $this->form();
        $html = $this->views->render('extensions/admin_page.twig', [
            'title' => $this->text('title'),
            'nav' => AdminNavigation::items($this->router, $this->translator, CoreRoutes::ADMIN_EXTENSIONS),
            'body' => new SafeHtml($body),
        ]);

        return new Response($html, $error === null ? 200 : 422, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * The submitted rows, without deleted ones, sorted by position; a new link gets its id here.
     *
     * @return list<array<string, mixed>>
     */
    public static function items(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['delete'] ?? '') === '1') {
                continue;
            }
            $custom = ($row['custom'] ?? '') === '1';
            $id = is_string($row['id'] ?? null) ? $row['id'] : '';
            if ($id === 'new') {
                if (trim((string) ($row['label'] ?? '')) === '') {
                    continue;
                }
                $id = 'custom:' . bin2hex(random_bytes(4));
            }
            $items[] = [
                'order' => is_numeric($row['order'] ?? null) ? (float) $row['order'] : 1000.0,
                'id' => $id,
                'label' => is_string($row['label'] ?? null) ? $row['label'] : '',
                'hidden' => ($row['hidden'] ?? '') === '1',
                'promote' => ($row['promote'] ?? '') === '1',
                'custom' => $custom,
                'url' => is_string($row['url'] ?? null) ? $row['url'] : '',
                'parent' => is_string($row['parent'] ?? null) ? $row['parent'] : '',
                'audience' => is_string($row['audience'] ?? null) ? $row['audience'] : 'all',
            ];
        }
        usort($items, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(static function (array $item): array {
            unset($item['order']);

            return $item;
        }, $items);
    }

    private function form(): string
    {
        $config = ($this->config)();
        $known = $config->known();
        $rows = [];
        foreach ($config->data['items'] as $item) {
            $rows[] = $item + ['default' => $known[$item['id']]['label'] ?? '', 'in' => $known[$item['id']]['parent']
                ?? ''];
        }
        $saved = array_column($config->data['items'], 'id');
        foreach ($known as $id => $item) {
            if (!in_array($id, $saved, true)) {
                $rows[] = ['id' => $id, 'label' => '', 'hidden' => false, 'promote' => false, 'custom' => false,
                    'url' => '', 'parent' => '', 'audience' => 'all', 'default' => $item['label'],
                    'in' => $item['parent']];
            }
        }
        $groups = [];
        foreach ($rows as $row) {
            if (($row['in'] ?? '') === '' && $row['parent'] === '') {
                $groups[$row['id']] = $row['label'] !== '' ? $row['label'] : $row['default'];
            }
        }

        $html = '<form method="post" action="' . $this->e($this->router->generate(self::ROUTE)) . '" class="stack">'
            . '<input type="hidden" name="' . $this->e(CsrfTokens::FIELD) . '" value="'
            . $this->e($this->csrf->token()) . '"><p class="meta">' . $this->e($this->text('help')) . '</p>'
            . '<div class="panel"><table class="tbl"><thead><tr><th>' . $this->e($this->text('position')) . '</th><th>'
            . $this->e($this->text('label')) . '</th><th>' . $this->e($this->text('link')) . '</th><th>'
            . $this->e($this->text('options')) . '</th></tr></thead><tbody>';
        foreach ($rows as $index => $row) {
            $html .= $this->row((string) $index, ($index + 1) * 10, $row, $groups);
        }
        $html .= $this->row('new', (count($rows) + 1) * 10, ['id' => 'new', 'label' => '', 'hidden' => false,
            'promote' => false, 'custom' => true, 'url' => '', 'parent' => '', 'audience' => 'all',
            'default' => $this->text('new_placeholder'), 'in' => ''], $groups);

        return $html . '</tbody></table></div><p><button type="submit"' . ($this->admin->isFresh() ? '' : ' disabled')
            . '>' . $this->e($this->text('save')) . '</button></p></form>';
    }

    /** @param array<string, string> $groups */
    private function row(string $index, int $order, array $row, array $groups): string
    {
        $name = static fn(string $field): string => 'items[' . $index . '][' . $field . ']';
        $html = '<tr><td><input type="hidden" name="' . $name('id') . '" value="' . $this->e($row['id']) . '">'
            . '<input type="hidden" name="' . $name('custom') . '" value="' . ($row['custom'] ? '1' : '0') . '">'
            . '<input name="' . $name('order') . '" type="number" step="1" value="' . $order . '" aria-label="'
            . $this->e($this->text('position')) . '" class="input-xs"></td><td><input name="' . $name('label')
            . '" type="text" maxlength="80" value="' . $this->e($row['label']) . '" placeholder="'
            . $this->e($row['default']) . '" aria-label="' . $this->e($this->text('label')) . '">'
            . (($row['in'] ?? '') !== '' ? '<span class="hint">' . $this->e($this->text('inside') . ' '
                . ($groups[$row['in']] ?? $row['in'])) . '</span>' : '')
            . '</td><td>';
        if ($row['custom']) {
            $html .= '<input name="' . $name('url') . '" type="text" maxlength="2000" value="' . $this->e($row['url'])
                . '" placeholder="https:// · /forums/2" aria-label="' . $this->e($this->text('link')) . '">'
                . '<select name="' . $name('parent') . '" aria-label="' . $this->e($this->text('parent')) . '">'
                . '<option value="">' . $this->e($this->text('top_level')) . '</option>';
            foreach ($groups as $id => $label) {
                if ($id !== $row['id']) {
                    $html .= '<option value="' . $this->e($id) . '"' . ($row['parent'] === $id ? ' selected' : '')
                        . '>' . $this->e($this->text('inside') . ' ' . $label) . '</option>';
                }
            }
            $html .= '</select><select name="' . $name('audience') . '" aria-label="'
                . $this->e($this->text('audience')) . '">';
            foreach (MenuConfig::AUDIENCES as $audience) {
                $html .= '<option value="' . $audience . '"' . ($row['audience'] === $audience ? ' selected' : '')
                    . '>' . $this->e($this->text('audience_' . $audience)) . '</option>';
            }
            $html .= '</select>';
        } else {
            $html .= '<span class="meta">' . $this->e($this->text('built_in')) . '</span>';
        }
        $html .= '</td><td>';
        if (!in_array($row['id'], MenuConfig::LOCKED, true) && $row['id'] !== 'new') {
            $html .= '<label><input type="checkbox" name="' . $name('hidden') . '" value="1"'
                . ($row['hidden'] ? ' checked' : '') . '> ' . $this->e($this->text('hide')) . '</label> ';
        }
        if (($row['in'] ?? '') !== '') {
            $html .= '<label><input type="checkbox" name="' . $name('promote') . '" value="1"'
                . ($row['promote'] ? ' checked' : '') . '> ' . $this->e($this->text('promote')) . '</label> ';
        }
        if ($row['custom'] && $row['id'] !== 'new') {
            $html .= '<label><input type="checkbox" name="' . $name('delete') . '" value="1"> '
                . $this->e($this->text('delete')) . '</label>';
        }

        return $html . '</td></tr>';
    }

    private function text(string $key): string
    {
        return $this->translator->translate('nolviko.menu.' . $key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
