<?php

declare(strict_types=1);

namespace Ryra\Core\Database\Query;

final class PostgresGrammar extends Grammar
{
    protected string $quote = '"';

    public function __construct()
    {
        parent::__construct('pgsql');
    }
}
