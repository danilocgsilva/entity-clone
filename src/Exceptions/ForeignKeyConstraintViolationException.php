<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityClone\Exceptions;

use PDOException;
use RuntimeException;

class ForeignKeyConstraintViolationException extends RuntimeException
{
    public function __construct(PDOException $previous)
    {
        parent::__construct($previous->getMessage(), 0, $previous);
    }
}