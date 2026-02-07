<?php

declare(strict_types=1);

namespace andrewkydev\Database\Migration;

use andrewkydev\Database\Query\QueryRunner;
use andrewkydev\Database\Schema\SchemaManager;

interface Migration {
    public function version(): int;

    public function up(SchemaManager $schema, QueryRunner $query): void;
}
