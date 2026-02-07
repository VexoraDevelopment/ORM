<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class OneToOne {
    public function __construct(
        public string $target,
        public string $mappedBy = '',
        public string $joinColumn = '',
        public string $referencedColumn = 'id',
        public bool $cascadePersist = false,
        public bool $cascadeRemove = false,
        public bool $lazy = true
    ) {
    }
}
