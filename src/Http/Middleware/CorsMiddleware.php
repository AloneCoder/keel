<?php

declare(strict_types=1);

namespace Keel\Http\Middleware;

use Keel\Http\ErrorResponseHooks;
use Keel\Http\Vary;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Cross-origin resource sharing. Preflight requests (OPTIONS + Access-Control-Request-Method)
 * are answered here with 204 and never reach the router; other cross-origin requests get the
 * CORS headers added to the response. Every variant identifies its request headers for caches.
 */
final class CorsMiddleware implements MiddlewareInterface
{
    private readonly CorsConfig $config;

    public function __construct(private readonly ResponseFactoryInterface $responses, ?CorsConfig $config = null)
    {
        $this->config = $config ?? new CorsConfig();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');
        $allowed = $origin !== '' && $this->config->allowsOrigin($origin);
        $options = $request->getMethod() === 'OPTIONS';
        $preflight = $options && $origin !== '' && $request->hasHeader('Access-Control-Request-Method');
        $apply = function (ResponseInterface $response) use ($allowed, $origin, $options, $preflight): ResponseInterface {
            $response = $this->vary($response, $options);
            if (!$allowed) {
                return $response;
            }
            if (!$preflight && $this->config->exposedHeaders !== []) {
                $response = $response->withHeader('Access-Control-Expose-Headers', implode(', ', $this->config->exposedHeaders));
            }

            return $this->decorate($response, $origin);
        };

        if ($preflight) {
            return $apply($allowed ? $this->preflight($request) : $this->responses->createResponse(403));
        }
        ErrorResponseHooks::of($request)?->add($apply);

        return $apply($handler->handle($request));
    }

    private function vary(ResponseInterface $response, bool $options): ResponseInterface
    {
        $fields = ['Origin'];
        if ($options) {
            $fields[] = 'Access-Control-Request-Method';
            if (in_array('*', $this->config->allowedHeaders, true)) {
                $fields[] = 'Access-Control-Request-Headers';
            }
        }
        return Vary::add($response, ...$fields);
    }

    private function preflight(ServerRequestInterface $request): ResponseInterface
    {
        $headers = in_array('*', $this->config->allowedHeaders, true)
            ? $request->getHeaderLine('Access-Control-Request-Headers')
            : implode(', ', $this->config->allowedHeaders);

        $response = $this->responses->createResponse(204)
            ->withHeader('Access-Control-Allow-Methods', implode(', ', $this->config->allowedMethods))
            ->withHeader('Access-Control-Max-Age', (string) $this->config->maxAge);

        return $headers === '' ? $response : $response->withHeader('Access-Control-Allow-Headers', $headers);
    }

    private function decorate(ResponseInterface $response, string $origin): ResponseInterface
    {
        $anyOrigin = in_array('*', $this->config->allowedOrigins, true) && !$this->config->allowCredentials;
        $response = $response->withHeader('Access-Control-Allow-Origin', $anyOrigin ? '*' : $origin);

        return $this->config->allowCredentials ? $response->withHeader('Access-Control-Allow-Credentials', 'true') : $response;
    }
}
