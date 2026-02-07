<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

use andrewkydev\Database\Schema\ColumnSpec;
use andrewkydev\Database\Schema\IndexSpec;
use andrewkydev\Database\Schema\SqlDialect;
use andrewkydev\Database\Schema\TableSpec;

final class OrmSchema {
    public static function fromEntity(string $className, string $dialect): TableSpec {
        $meta = EntityMetadata::fromClass($className);
        $columns = [];
        $primary = [];
        $indexes = [];

        foreach ($meta->fields as $field) {
            $type = $field->typeOverride !== '' ? $field->typeOverride : self::resolveType($field, $dialect);
            $columns[] = new ColumnSpec(
                $field->column,
                $type,
                $field->nullable,
                null,
                $field->autoIncrement,
                $field->isId
            );
            if ($field->isId) {
                $primary[] = $field->column;
            }
            if ($field->unique) {
                $indexes[] = new IndexSpec($meta->table . '_' . $field->column . '_uk', [$field->column], true);
            }
        }

        return new TableSpec($meta->table, $columns, $primary, $indexes);
    }

    private static function resolveType(FieldMapping $field, string $dialect): string {
        if ($field->json) {
            return $dialect === SqlDialect::POSTGRES ? 'JSONB' : 'JSON';
        }
        $type = $field->property->getType();
        $name = $type instanceof \ReflectionNamedType ? $type->getName() : '';
        return match ($name) {
            'string' => 'VARCHAR(' . $field->length . ')',
            'int' => 'INT',
            'float' => 'DOUBLE',
            'bool' => $dialect === SqlDialect::POSTGRES ? 'BOOLEAN' : 'TINYINT(1)',
            default => 'TEXT',
        };
    }
}
