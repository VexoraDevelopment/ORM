<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

interface TypeAdapter {
    public function toDatabase(mixed $value): mixed;

    public function fromDatabase(mixed $value): mixed;
}
