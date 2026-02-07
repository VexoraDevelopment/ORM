<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class ManyToMany {
    public function __construct(
        public string $target,
        public string $joinTable,
        public string $joinColumn,
        public string $inverseJoinColumn,
        public bool $cascadePersist = false,
        public bool $cascadeRemove = false,
        public bool $lazy = true
    ) {
    }
}
