<?php

declare(strict_types=1);

namespace NolvikoExt\Menu;

use RuntimeException;
use Throwable;

/**
 * The menu editor's settings (2026-11-26) in the extension's private storage directory: `menu.json` (order, labels,
 * hidden items and custom links) and `known.json` (every item id the menu has shown, with its label, so the admin
 * page can list items that core or other extensions add). Both are small and read without the database.
 */
final class MenuConfig
{
    public const AUDIENCES = ['all', 'guests', 'members'];

    /** Items that can be renamed and moved but never hidden. */
    public const LOCKED = ['admin'];

    public const MAX_ITEMS = 40;

    /** @var array{items: list<array{id: string, label: string, hidden: bool, custom: bool, url: string,
     *     parent: string, audience: string}>} */
    public array $data;

    private function __construct(private readonly string $directory, array $data)
    {
        $this->data = self::clean($data);
    }

    public static function load(string $directory): self
    {
        return new self($directory, self::read($directory . '/menu.json'));
    }

    public function save(array $data): void
    {
        $this->data = self::clean($data);
        self::write($this->directory . '/menu.json', $this->data);
    }

    /** @return array<string, array{label: string, parent: string}> Item id => last seen label and dropdown. */
    public function known(): array
    {
        $known = [];
        foreach (self::read($this->directory . '/known.json') as $id => $item) {
            if (is_string($id) && is_array($item) && is_string($item['label'] ?? null)) {
                $known[$id] = ['label' => $item['label'], 'parent' => is_string($item['parent'] ?? null)
                    ? $item['parent'] : ''];
            }
        }

        return $known;
    }

    /**
     * Remembers item ids the menu showed, also links inside dropdowns (written only when a new id appears, so not
     * on every page).
     *
     * @param list<array{id: string, label: string, children: list<array>}> $items
     */
    public function remember(array $items): void
    {
        $known = $this->known();
        $changed = false;
        $all = [];
        foreach ($items as $item) {
            $all[] = [$item, ''];
            foreach ($item['children'] as $child) {
                $all[] = [$child, $item['id']];
            }
        }
        foreach ($all as [$item, $parent]) {
            if (!str_starts_with($item['id'], 'custom:') && !isset($known[$item['id']]) && count($known) < 100) {
                $known[$item['id']] = ['label' => $item['label'], 'parent' => $parent];
                $changed = true;
            }
        }
        if ($changed) {
            try {
                self::write($this->directory . '/known.json', $known);
            } catch (Throwable) {
                // Only the admin list misses the item until the next page view.
            }
        }
    }

    private static function clean(array $data): array
    {
        $items = [];
        $seen = [];
        foreach (is_array($data['items'] ?? null) ? array_slice($data['items'], 0, self::MAX_ITEMS) : [] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null)) {
                continue;
            }
            $custom = ($item['custom'] ?? false) === true;
            $id = $item['id'];
            if (
                isset($seen[$id]) || preg_match('/^[a-z0-9_.:-]{1,80}$/D', $id) !== 1
                || ($custom && !str_starts_with($id, 'custom:'))
            ) {
                continue;
            }
            $url = is_string($item['url'] ?? null) ? trim($item['url']) : '';
            // A custom item without an address is a dropdown group for other custom links.
            if ($custom && $url !== '' && preg_match('~^(https?://[^\s"<>]+|/[^\s"<>]*)$~iD', $url) !== 1) {
                continue;
            }
            $label = is_string($item['label'] ?? null) ? mb_substr(trim($item['label']), 0, 80) : '';
            if ($custom && $label === '') {
                continue;
            }
            $seen[$id] = true;
            $items[] = [
                'id' => $id,
                'label' => $label,
                'hidden' => ($item['hidden'] ?? false) === true && !in_array($id, self::LOCKED, true),
                'custom' => $custom,
                'url' => $custom ? $url : '',
                'parent' => is_string($item['parent'] ?? null) && $custom ? $item['parent'] : '',
                'audience' => in_array($item['audience'] ?? null, self::AUDIENCES, true) ? $item['audience'] : 'all',
                // A link inside another extension's dropdown, moved to the top level.
                'promote' => !$custom && ($item['promote'] ?? false) === true,
            ];
        }

        return ['items' => $items];
    }

    private static function read(string $file): array
    {
        try {
            $raw = is_file($file) ? file_get_contents($file) : false;
            $data = is_string($raw) ? json_decode($raw, true, 6) : [];
        } catch (Throwable) {
            $data = [];
        }

        return is_array($data) ? $data : [];
    }

    private static function write(string $file, array $data): void
    {
        $temporary = dirname($file) . '/.' . bin2hex(random_bytes(6)) . '.json';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new RuntimeException('nolviko_menu_unwritable');
        }
    }
}
