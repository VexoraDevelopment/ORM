<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class Column {
    public function __construct(
        public string $name = '',
        public bool $nullable = true,
        public int $length = 255,
        public bool $unique = false,
        public string $type = ''
    ) {
    }
}
