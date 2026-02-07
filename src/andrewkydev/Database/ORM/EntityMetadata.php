<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

use andrewkydev\Database\ORM\Attributes\Column;
use andrewkydev\Database\ORM\Attributes\CacheKey;
use andrewkydev\Database\ORM\Attributes\Entity;
use andrewkydev\Database\ORM\Attributes\Id;
use andrewkydev\Database\ORM\Attributes\Json;
use andrewkydev\Database\ORM\Attributes\ManyToMany;
use andrewkydev\Database\ORM\Attributes\ManyToOne;
use andrewkydev\Database\ORM\Attributes\OneToMany;
use andrewkydev\Database\ORM\Attributes\OneToOne;
use andrewkydev\Database\ORM\Attributes\Transient;

final class EntityMetadata {
    /** @var FieldMapping[] */
    public array $fields;
    public ?FieldMapping $idField;
    /** @var string[] */
    public array $cacheKeyColumns;
    /** @var RelationMapping[] */
    public array $relations;

    private function __construct(
        public string $table,
        array $fields,
        ?FieldMapping $idField,
        array $cacheKeyColumns,
        array $relations
    ) {
        $this->fields = $fields;
        $this->idField = $idField;
        $this->cacheKeyColumns = $cacheKeyColumns;
        $this->relations = $relations;
    }

    public static function fromClass(string $className): self {
        $ref = new \ReflectionClass($className);
        $table = self::resolveTable($ref);
        $fields = [];
        $idField = null;
        $cacheKeyColumns = [];
        $relations = [];

        foreach ($ref->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            if ($property->getAttributes(Transient::class) !== []) {
                continue;
            }
            $columnAttr = self::firstAttribute($property, Column::class);
            $idAttr = self::firstAttribute($property, Id::class);
            $jsonAttr = self::firstAttribute($property, Json::class);
            $cacheKeyAttr = self::firstAttribute($property, CacheKey::class);
            $oneToOne = self::firstAttribute($property, OneToOne::class);
            $manyToOne = self::firstAttribute($property, ManyToOne::class);
            $oneToMany = self::firstAttribute($property, OneToMany::class);
            $manyToMany = self::firstAttribute($property, ManyToMany::class);

            if ($oneToOne !== null || $manyToOne !== null || $oneToMany !== null || $manyToMany !== null) {
                if ($oneToOne !== null) {
                    /** @var OneToOne $oneToOne */
                    $relations[] = new RelationMapping(
                        $property,
                        'oneToOne',
                        $oneToOne->target,
                        $oneToOne->mappedBy,
                        $oneToOne->joinColumn,
                        $oneToOne->referencedColumn,
                        '',
                        '',
                        $oneToOne->cascadePersist,
                        $oneToOne->cascadeRemove,
                        $oneToOne->lazy
                    );
                } elseif ($manyToOne !== null) {
                    /** @var ManyToOne $manyToOne */
                    $relations[] = new RelationMapping(
                        $property,
                        'manyToOne',
                        $manyToOne->target,
                        '',
                        $manyToOne->joinColumn,
                        $manyToOne->referencedColumn,
                        '',
                        '',
                        $manyToOne->cascadePersist,
                        $manyToOne->cascadeRemove,
                        $manyToOne->lazy
                    );
                } elseif ($oneToMany !== null) {
                    /** @var OneToMany $oneToMany */
                    $relations[] = new RelationMapping(
                        $property,
                        'oneToMany',
                        $oneToMany->target,
                        $oneToMany->mappedBy,
                        '',
                        'id',
                        '',
                        '',
                        $oneToMany->cascadePersist,
                        $oneToMany->cascadeRemove,
                        $oneToMany->lazy
                    );
                } elseif ($manyToMany !== null) {
                    /** @var ManyToMany $manyToMany */
                    $relations[] = new RelationMapping(
                        $property,
                        'manyToMany',
                        $manyToMany->target,
                        '',
                        $manyToMany->joinColumn,
                        'id',
                        $manyToMany->joinTable,
                        $manyToMany->inverseJoinColumn,
                        $manyToMany->cascadePersist,
                        $manyToMany->cascadeRemove,
                        $manyToMany->lazy
                    );
                }
                continue;
            }

            $columnName = ($columnAttr !== null && $columnAttr->name !== '')
                ? $columnAttr->name
                : self::toSnakeCase($property->getName());
            $nullable = $columnAttr?->nullable ?? true;
            $length = $columnAttr?->length ?? 255;
            $unique = $columnAttr?->unique ?? false;
            $typeOverride = $columnAttr?->type ?? '';
            $autoIncrement = $idAttr?->autoIncrement ?? false;
            $isId = $idAttr !== null;
            $isJson = $jsonAttr !== null;

            $mapping = new FieldMapping(
                $property,
                $columnName,
                $nullable,
                $length,
                $unique,
                $typeOverride,
                $isId,
                $autoIncrement,
                $isJson,
                $cacheKeyAttr !== null
            );
            $fields[] = $mapping;

            if ($isId) {
                if ($idField !== null) {
                    throw new \RuntimeException('Multiple Id fields in ' . $className);
                }
                $idField = $mapping;
            }
            if ($cacheKeyAttr !== null) {
                $cacheKeyColumns[] = $columnName;
            }
        }

        if ($fields === []) {
            throw new \RuntimeException('No mappable fields in ' . $className);
        }

        return new self($table, $fields, $idField, $cacheKeyColumns, $relations);
    }

    private static function resolveTable(\ReflectionClass $ref): string {
        $attr = $ref->getAttributes(Entity::class);
        if ($attr !== []) {
            /** @var Entity $entity */
            $entity = $attr[0]->newInstance();
            if ($entity->table !== '') {
                return $entity->table;
            }
        }
        return self::toSnakeCase($ref->getShortName());
    }

    private static function toSnakeCase(string $value): string {
        $out = '';
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if (ctype_upper($c)) {
                if ($i > 0) {
                    $out .= '_';
                }
                $out .= strtolower($c);
            } else {
                $out .= $c;
            }
        }
        return $out;
    }

    private static function firstAttribute(\ReflectionProperty $property, string $className): ?object {
        $attrs = $property->getAttributes($className);
        if ($attrs === []) {
            return null;
        }
        return $attrs[0]->newInstance();
    }
}
