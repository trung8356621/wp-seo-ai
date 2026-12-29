<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Scope strings are "<resource>:<operation>"; there are no wildcards.
 * read covers list/get; create and update are separate; every action has its own scope.
 */
final class Scopes
{
    public const PATTERN = '/^[a-z][a-z0-9_]{1,47}:[a-z][a-z0-9_]{1,47}$/D';

    /**
     * @param  array<mixed>  $scopes
     * @return list<string>
     */
    public static function normalize(array $scopes): array
    {
        $clean = [];
        foreach ($scopes as $scope) {
            if (is_string($scope) && preg_match(self::PATTERN, $scope) === 1) {
                $clean[$scope] = true;
            }
        }
        $clean = array_keys($clean);
        sort($clean, SORT_STRING);

        return $clean;
    }

    public static function for_operation(string $resource, string $operation): string
    {
        return $resource.':'.(in_array($operation, ['list', 'get'], true) ? 'read' : $operation);
    }

    /**
     * @param  list<string>  $granted
     */
    public static function allows(array $granted, string $resource, string $operation): bool
    {
        return in_array(self::for_operation($resource, $operation), $granted, true);
    }

    /**
     * @param  list<string>  $granted
     */
    public static function touches_resource(array $granted, string $resource): bool
    {
        foreach ($granted as $scope) {
            if (str_starts_with($scope, $resource.':')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scopes that are grantable right now, derived from registered resources.
     *
     * @return array<string, array{resource: string, operation: string, label: string}>
     */
    public static function available(Resource_Registry $registry): array
    {
        $available = [];
        foreach ($registry->all() as $id => $resource) {
            if (isset($resource['operations']['list']) || isset($resource['operations']['get'])) {
                $available[$id.':read'] = ['resource' => $id, 'operation' => 'read', 'label' => 'Đọc'];
            }
            foreach (['create' => 'Tạo', 'update' => 'Cập nhật'] as $op => $label) {
                if (isset($resource['operations'][$op])) {
                    $available[$id.':'.$op] = ['resource' => $id, 'operation' => $op, 'label' => $label];
                }
            }
            foreach ($resource['actions'] as $name => $action) {
                $available[$id.':'.$name] = ['resource' => $id, 'operation' => $name, 'label' => (string) $action['label']];
            }
        }

        return $available;
    }
}
