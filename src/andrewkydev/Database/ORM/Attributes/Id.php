<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final class Id {
    public function __construct(public bool $autoIncrement = true) {
    }
}
