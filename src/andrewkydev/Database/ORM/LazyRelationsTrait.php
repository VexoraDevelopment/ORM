<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

use andrewkydev\Database\DatabaseProvider;

trait LazyRelationsTrait {
    public function __get(string $name): mixed {
        $orm = DatabaseProvider::get()->orm();
        $meta = $orm->metaFor(static::class);
        foreach ($meta->relations as $relation) {
            if ($relation->property->getName() !== $name) {
                continue;
            }
            if (!$relation->lazy) {
                break;
            }
            $orm->loadRelation($this, $name);
            return $relation->property->getValue($this);
        }
        throw new \RuntimeException('Undefined property: ' . static::class . '::$' . $name);
    }
}
