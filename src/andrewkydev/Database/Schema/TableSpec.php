<?php

declare(strict_types=1);

namespace andrewkydev\Database\Schema;

final class TableSpec {
    /** @var ColumnSpec[] */
    public array $columns;
    /** @var string[] */
    public array $primaryKey;
    /** @var IndexSpec[] */
    public array $indexes;

    /**
     * @param ColumnSpec[] $columns
     * @param string[] $primaryKey
     * @param IndexSpec[] $indexes
     */
    public function __construct(
        public string $name,
        array $columns,
        array $primaryKey = [],
        array $indexes = []
    ) {
        $this->columns = $columns;
        $this->primaryKey = $primaryKey;
        $this->indexes = $indexes;
    }
}
