<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

final class Condition {
    /**
     * @param array<int, mixed> $params
     */
    public function __construct(
        public string $sql,
        public array $params = []
    ) {
    }

    public function and(Condition $other): Condition {
        return $this->combine('AND', $other);
    }

    public function or(Condition $other): Condition {
        return $this->combine('OR', $other);
    }

    private function combine(string $op, Condition $other): Condition {
        return new Condition(
            '(' . $this->sql . ' ' . $op . ' ' . $other->sql . ')',
            array_merge($this->params, $other->params)
        );
    }
}
