<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

class ResourceLimitException extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(413, $message);
    }
}
