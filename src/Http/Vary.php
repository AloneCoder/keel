<?php

declare(strict_types=1);

namespace Keel\Http;

use Psr\Http\Message\ResponseInterface;

/** @internal Merges the request header names used to select a response. */
final class Vary
{
    public static function add(ResponseInterface $response, string ...$fields): ResponseInterface
    {
        $known = array_fill_keys(array_map(trim(...), explode(',', strtolower($response->getHeaderLine('Vary')))), true);
        if (isset($known['*'])) {
            return $response;
        }
        foreach ($fields as $field) {
            $name = strtolower($field);
            if (!isset($known[$name])) {
                $response = $response->withAddedHeader('Vary', $field);
                $known[$name] = true;
            }
        }

        return $response;
    }
}
