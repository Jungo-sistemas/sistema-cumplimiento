<?php

namespace App\Services\Clara;

use RuntimeException;

/** Error al hablar con la API de Clara. El mensaje es apto para mostrarse (nunca trae secretos). */
class ClaraApiException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
