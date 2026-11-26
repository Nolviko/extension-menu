<?php

declare(strict_types=1);

namespace NolvikoExt\Menu;

/**
 * Applies the saved menu to the items core and other extensions built (2026-11-26, extension API 1.4.0 menu
 * filter, order 100 so it runs last). Saved items come first in their saved order with their labels; hidden ones
 * are left out; custom links are added for their audience, at the top level or inside a dropdown. Items the menu
 * editor has not seen yet (a new extension, a link core shows only to some members) keep their place at the end,
 * so nothing disappears by surprise.
 */
final class MenuFilter
{
    /**
     * @param array{items: list<array<string, mixed>>} $config MenuConfig::$data
     * @param list<array{id: string, label: string, url: string, children: list<array>}> $items
     * @param bool $member Whether the viewer is signed in.
     * @return list<array{id: string, label: string, url: string, children: list<array>}>
     */
    public static function apply(array $config, array $items, bool $member): array
    {
        $incoming = [];
        $children = [];
        foreach ($items as $item) {
            $incoming[$item['id']] = $item;
            foreach ($item['children'] as $child) {
                $children[$child['id']] = [$item['id'], $child];
            }
        }
        // Links taken out of another dropdown to the top level (e.g. one page of the pages extension).
        // Links inside dropdowns can also be renamed or hidden in place.
        foreach ($config['items'] as $saved) {
            if ($saved['custom'] || !isset($children[$saved['id']]) || isset($incoming[$saved['id']])) {
                continue;
            }
            [$parent, $child] = $children[$saved['id']];
            $child['label'] = $saved['label'] !== '' ? $saved['label'] : $child['label'];
            $kept = [];
            foreach ($incoming[$parent]['children'] as $sibling) {
                if ($sibling['id'] !== $saved['id']) {
                    $kept[] = $sibling;
                } elseif (!$saved['hidden'] && !($saved['promote'] ?? false)) {
                    $kept[] = $child;
                }
            }
            $incoming[$parent]['children'] = $kept;
            if (!$saved['hidden'] && ($saved['promote'] ?? false)) {
                $incoming[$saved['id']] = $child + ['children' => []];
            }
        }
        $result = [];
        $placed = [];
        foreach ($config['items'] as $saved) {
            $placed[$saved['id']] = true;
            if ($saved['custom'] || $saved['hidden'] || !isset($incoming[$saved['id']])) {
                continue;
            }
            $item = $incoming[$saved['id']];
            if ($saved['label'] !== '') {
                $item['label'] = $saved['label'];
            }
            $result[$saved['id']] = $item;
        }
        foreach ($incoming as $id => $item) {
            if (!isset($placed[$id])) {
                $result[$id] = $item;
            }
        }

        // Custom links: in saved order, after the item that precedes them, or inside their dropdown.
        // Top-level links first, then links inside dropdowns (a group may be saved after its links).
        $order = array_column($config['items'], 'id');
        foreach ([false, true] as $nested) {
            foreach ($config['items'] as $saved) {
                if (
                    !$saved['custom'] || $saved['hidden'] || ($saved['parent'] !== '') !== $nested
                    || ($saved['audience'] === 'guests' && $member) || ($saved['audience'] === 'members' && !$member)
                ) {
                    continue;
                }
                $link = ['id' => $saved['id'], 'label' => $saved['label'], 'url' => $saved['url'], 'children' => []];
                if ($nested) {
                    if (isset($result[$saved['parent']]) && $saved['url'] !== '') {
                        $result[$saved['parent']]['children'][] = $link;
                    }
                    continue;
                }
                $result = self::insertAfter($result, $link, self::previous($order, $saved['id'], $result));
            }
        }

        // A group without links (or a link-less item that lost its children) is not shown.
        return array_values(array_filter(
            $result,
            static fn(array $item): bool => $item['url'] !== '' || $item['children'] !== [],
        ));
    }

    /** The nearest saved item before `$id` that is in the menu, or null for the start. */
    private static function previous(array $order, string $id, array $result): ?string
    {
        $index = array_search($id, $order, true);
        for ($i = (int) $index - 1; $i >= 0; --$i) {
            if (isset($result[$order[$i]])) {
                return $order[$i];
            }
        }

        return null;
    }

    private static function insertAfter(array $result, array $link, ?string $after): array
    {
        if ($after === null) {
            return [$link['id'] => $link] + $result;
        }
        $output = [];
        foreach ($result as $id => $item) {
            $output[$id] = $item;
            if ($id === $after) {
                $output[$link['id']] = $link;
            }
        }

        return $output;
    }
}
