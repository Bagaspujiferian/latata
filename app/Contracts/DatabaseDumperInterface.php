<?php

namespace App\Contracts;

interface DatabaseDumperInterface
{
    /**
     * Produce a consistent SQL dump snapshot of the active application database.
     */
    public function dump(): string;
}
