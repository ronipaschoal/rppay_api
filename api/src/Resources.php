<?php

declare(strict_types=1);

namespace RpPay;

/**
 * Itens da barra inferior do app. O formato público é o mesmo que o app já
 * lia da API simulada: `{type, label, icon, route?, url?}`.
 */
final class NavigationMenus extends Resource
{
    public const TYPES = ['page', 'webview', 'drawer'];

    protected function table(): string
    {
        return 'navigation_menus';
    }

    protected function columns(): array
    {
        return ['type', 'label', 'icon', 'route', 'url'];
    }

    protected function validate(array $data): array
    {
        $v = new Validator($data);
        $type = $v->enum('type', self::TYPES);
        $columns = [
            'type' => $type,
            'label' => $v->text('label', 40),
            'icon' => $v->identifier('icon', 40),
            // Só o campo do tipo escolhido é gravado; o outro fica NULL.
            'route' => $type === 'page' ? $v->identifier('route', 60) : null,
            'url' => $type === 'webview' ? $v->webviewUrl('url') : null,
        ];
        $v->check();
        return $columns;
    }

    protected function toPublic(array $row): array
    {
        return [
            'type' => $row['type'],
            'label' => $row['label'],
            'icon' => $row['icon'],
            ...($row['route'] !== null ? ['route' => $row['route']] : []),
            ...($row['url'] !== null ? ['url' => $row['url']] : []),
        ];
    }
}

/**
 * Itens do menu lateral: `item` (clicável), `section` (título de grupo) ou
 * `divider` (linha). Formato público:
 * `{kind, label?, icon?, color?, action?, actionValue?}`.
 */
final class DrawerItems extends Resource
{
    public const KINDS = ['item', 'section', 'divider'];
    public const ACTIONS = ['tab', 'webview', 'external_link', 'snackbar', 'logout'];

    protected function table(): string
    {
        return 'drawer_items';
    }

    protected function columns(): array
    {
        return ['kind', 'label', 'icon', 'color', 'action', 'action_value'];
    }

    protected function validate(array $data): array
    {
        $v = new Validator($data);
        $kind = $v->enum('kind', self::KINDS);
        $columns = [
            'kind' => $kind,
            'label' => null,
            'icon' => null,
            'color' => null,
            'action' => null,
            'action_value' => null,
        ];

        if ($kind === 'section') {
            $columns['label'] = $v->text('label', 60);
            $columns['color'] = $v->color('color');
        } elseif ($kind === 'item') {
            $columns['label'] = $v->text('label', 60);
            $columns['icon'] = $v->identifier('icon', 40);
            $columns['color'] = $v->color('color');
            $action = $columns['action'] = $v->enum('action', self::ACTIONS);
            $columns['action_value'] = match ($action) {
                'tab' => $v->identifier('actionValue', 60),
                'webview' => $v->webviewUrl('actionValue'),
                'external_link' => $v->url('actionValue'),
                'snackbar' => $v->text('actionValue', 200),
                default => null,
            };
        }

        $v->check();
        return $columns;
    }

    protected function toPublic(array $row): array
    {
        $fields = [
            'label' => $row['label'],
            'icon' => $row['icon'],
            'color' => $row['color'],
            'action' => $row['action'],
            'actionValue' => $row['action_value'],
        ];
        return ['kind' => $row['kind'], ...array_filter($fields, fn ($value) => $value !== null)];
    }
}
