<?php

namespace App\Service\Http;

use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Thrown by UntrustedHttpClient when a response exceeds the maximum size.
 * The HTTP client wraps it in another TransportException, so use isCauseOf() to detect it.
 */
class ResponseTooLargeException extends TransportException
{
    public static function isCauseOf(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof self) {
                return true;
            }
        }
        return false;
    }
}
