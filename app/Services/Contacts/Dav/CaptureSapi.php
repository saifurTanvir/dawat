<?php

namespace App\Services\Contacts\Dav;

use Sabre\HTTP\Request;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;

/** Lets sabre/dav run inside Laravel: it hands us the response instead of echoing it. */
class CaptureSapi extends Sapi
{
    public static ?ResponseInterface $response = null;

    public static function getRequest(): Request
    {
        return new Request('GET', '/');
    }

    public static function sendResponse(ResponseInterface $response): void
    {
        static::$response = $response;
    }
}
