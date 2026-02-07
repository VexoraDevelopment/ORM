<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class OneToMany {
    public function __construct(
        public string $target,
        public string $mappedBy,
        public bool $cascadePersist = false,
        public bool $cascadeRemove = false,
        public bool $lazy = true
    ) {
    }
}
