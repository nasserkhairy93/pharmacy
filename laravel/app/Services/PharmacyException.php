<?php

namespace App\Services;

/** A rule the pharmacy refuses to break. The API turns it into {"error": message} with $status. */
class PharmacyException extends \RuntimeException
{
    public function __construct(string $message, public int $status = 400)
    {
        parent::__construct($message);
    }
}
