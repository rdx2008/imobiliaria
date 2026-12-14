<?php

namespace App\Support\WhatsApp;

use RuntimeException;

class WhatsAppException extends RuntimeException
{
    /** @param  array<string, mixed>  $detail  sem token nem dados do contato */
    public function __construct(string $message, public readonly array $detail = [])
    {
        parent::__construct($message);
    }
}
