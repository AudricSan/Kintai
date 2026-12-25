<?php

declare(strict_types=1);

namespace kintai\Core\Exceptions;

final class ServiceUnavailableException extends HttpException
{
    public function __construct(string $message = 'Service Unavailable', array $headers = [])
    {
        parent::__construct(503, $message, $headers);
    }
}
