<?php

declare(strict_types=1);

namespace NolvikoExt\Menu\Tests;

use NolvikoExt\Menu\AdminHandler;
use NolvikoExt\Menu\MenuConfig;
use NolvikoExt\Menu\MenuFilter;
use PHPUnit\Framework\TestCase;

/**
 * Run from the workspace root (not part of the ZIP):
 *   php dev/vendor/bin/phpunit --bootstrap dev/vendor/autoload.php extensions-src/nolviko/menu/tests
 */
final class MenuTest extends TestCase
{
    private string $directory;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/src/MenuConfig.php';
        require_once dirname(__DIR__) . '/src/MenuFilter.php';
        require_once dirname(__DIR__) . '/src/AdminHandler.php';
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nolviko-menu-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testOrderLabelsHiddenAndNewItemsKept(): void
    {
        $menu = $this->menu([
            ['id' => 'members', 'label' => 'People', 'order' => 1],
            ['id' => 'forums', 'order' => 2],
            ['id' => 'gallery', 'hidden' => '1', 'order' => 3],
            ['id' => 'admin', 'hidden' => '1', 'order' => 4],
        ], true);

        self::assertSame(['members', 'forums', 'admin', 'pages'], array_column($menu, 'id'));
        self::assertSame('People', $menu[0]['label']);
    }

    public function testCustomLinksGroupsAudienceAndPromotedChildren(): void
    {
        $rows = [
            ['id' => 'forums', 'order' => 1],
            ['id' => 'new', 'custom' => '1', 'label' => 'Shop', 'url' => 'https://shop.test/', 'order' => 2],
            ['id' => 'pages:rules', 'promote' => '1', 'label' => 'Rules', 'order' => 3],
            ['id' => 'pages:about', 'hidden' => '1', 'order' => 4],
            ['id' => 'new', 'custom' => '1', 'label' => 'Discord', 'url' => 'https://discord.test/',
                'parent' => 'pages', 'audience' => 'members', 'order' => 5],
        ];

        $member = $this->menu($rows, true);
        self::assertSame(
            ['forums', 'Shop', 'pages:rules', 'members', 'gallery', 'admin', 'pages'],
            array_map(
                static fn(array $item): string => str_starts_with($item['id'], 'custom:') ? $item['label']
                : $item['id'],
                $member
            )
        );
        $pages = $member[6];
        self::assertSame(['pages:faq', 'Discord'], array_map(static fn(array $item): string
            => str_starts_with($item['id'], 'custom:') ? $item['label'] : $item['id'], $pages['children']));
        $guest = $this->menu($rows, false);
        self::assertSame(['pages:faq'], array_column(end($guest)['children'], 'id'));
    }

    public function testUnsafeCustomLinksAreDroppedAndAdminStays(): void
    {
        $menu = $this->menu([
            ['id' => 'new', 'custom' => '1', 'label' => 'X', 'url' => 'javascript:alert(1)', 'order' => 1],
            ['id' => 'new', 'custom' => '1', 'label' => 'Empty group', 'url' => '', 'order' => 2],
            ['id' => 'admin', 'hidden' => '1', 'order' => 3],
        ], true);

        self::assertNotContains('X', array_column($menu, 'label'));
        self::assertNotContains('Empty group', array_column($menu, 'label'));
        self::assertContains('admin', array_column($menu, 'id'));
    }

    /** @param list<array<string, mixed>> $rows Admin form rows. */
    private function menu(array $rows, bool $member): array
    {
        $config = MenuConfig::load($this->directory);
        $config->save(['items' => AdminHandler::items($rows)]);
        $items = [
            ['id' => 'forums', 'label' => 'Forums', 'url' => '/', 'children' => []],
            ['id' => 'members', 'label' => 'Members', 'url' => '/members', 'children' => []],
            ['id' => 'gallery', 'label' => 'Gallery', 'url' => '/gallery', 'children' => []],
            ['id' => 'admin', 'label' => 'Admin', 'url' => '/admin', 'children' => []],
            ['id' => 'pages', 'label' => 'Pages', 'url' => '', 'children' => [
                ['id' => 'pages:rules', 'label' => 'Rules', 'url' => '/p/rules', 'children' => []],
                ['id' => 'pages:about', 'label' => 'About', 'url' => '/p/about', 'children' => []],
                ['id' => 'pages:faq', 'label' => 'FAQ', 'url' => '/p/faq', 'children' => []],
            ]],
        ];
        $loaded = MenuConfig::load($this->directory);
        $loaded->remember($items);

        return MenuFilter::apply($loaded->data, $items, $member);
    }
}
