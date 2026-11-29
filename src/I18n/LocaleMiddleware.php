<?php

declare(strict_types=1);

namespace Keel\I18n;

use Keel\Http\Vary;
use Keel\Session\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Picks the locale of the request from the sources I18nConfig enables (path prefix, query
 * parameter, session, cookie, Accept-Language), stores it as the Locale request attribute, tells
 * a LocaleAware translator, and adds Content-Language and the headers consulted for negotiation in Vary to the response.
 */
final class LocaleMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly I18nConfig $config, private readonly ?Translator $translator = null) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        [$locale, $vary] = $this->resolve($request);
        if ($this->translator instanceof LocaleAware) {
            $this->translator->setLocale($locale);
        }

        $response = $handler->handle($request->withAttribute(Locale::class, new Locale($locale)));
        if (!$response->hasHeader('Content-Language')) {
            $response = $response->withHeader('Content-Language', $locale);
        }

        return Vary::add($response, ...$vary);
    }

    /**
     * @return array{string, list<string>} the locale and the request headers consulted
     */
    private function resolve(ServerRequestInterface $request): array
    {
        if ($this->config->fromPath) {
            $segment = explode('/', ltrim($request->getUri()->getPath(), '/'), 2)[0];
            $locale = $segment === '' ? null : $this->config->match($segment);
            if ($locale !== null) {
                return [$locale, []];
            }
        }

        if ($this->config->queryParam !== null) {
            $value = $request->getQueryParams()[$this->config->queryParam] ?? null;
            $locale = is_string($value) ? $this->config->match($value) : null;
            if ($locale !== null) {
                return [$locale, []];
            }
        }

        $vary = [];
        $session = $request->getAttribute(Session::class);
        if ($this->config->sessionKey !== null && $session instanceof Session) {
            $vary[] = 'Cookie';
            $value = $session->get($this->config->sessionKey);
            $locale = is_string($value) ? $this->config->match($value) : null;
            if ($locale !== null) {
                return [$locale, $vary];
            }
        }

        if ($this->config->cookie !== null) {
            $vary = ['Cookie'];
            $value = $request->getCookieParams()[$this->config->cookie] ?? null;
            $locale = is_string($value) ? $this->config->match($value) : null;
            if ($locale !== null) {
                return [$locale, $vary];
            }
        }

        if ($this->config->acceptLanguage) {
            $vary[] = 'Accept-Language';
            $locale = $this->negotiate($request->getHeaderLine('Accept-Language'));
            if ($locale !== null) {
                return [$locale, $vary];
            }
        }

        return [$this->config->defaultLocale, $vary];
    }

    /**
     * The best supported locale of an Accept-Language header, by q and then by order.
     */
    public function negotiate(string $header): ?string
    {
        $preferences = [];
        foreach (explode(',', $header) as $position => $entry) {
            if (preg_match('/^\s*([^\s;,]+)\s*(?:;\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?|\.\d{1,3}))?\s*$/iD', $entry, $parts) !== 1) {
                continue;
            }
            $tag = $parts[1] === '*' ? '*' : I18nConfig::normalize($parts[1]);
            if ($tag === null) {
                continue;
            }
            $quality = isset($parts[2]) ? (float) $parts[2] : 1.0;
            $fallback = $tag === '*' ? null : $this->config->match($tag);
            foreach ($this->config->locales as $locale) {
                // An explicit range (including q=0) takes precedence over a wildcard.
                $specificity = match (true) {
                    $tag === '*' => 0,
                    $tag === $locale, str_starts_with($locale, $tag . '-') => strlen($tag),
                    $locale === $fallback => 1,
                    default => -1,
                };
                $preference = [$specificity, $quality, -$position];
                if ($specificity >= 0 && (!isset($preferences[$locale]) || $preference > $preferences[$locale])) {
                    $preferences[$locale] = $preference;
                }
            }
        }

        $best = null;
        $bestRank = null;
        foreach ($this->config->locales as $locale) {
            if (!isset($preferences[$locale]) || $preferences[$locale][1] === 0.0) {
                continue;
            }
            [$specificity, $quality, $position] = $preferences[$locale];
            $rank = [$quality, $position, $specificity === 0 && $locale === $this->config->defaultLocale];
            if ($bestRank === null || $rank > $bestRank) {
                $best = $locale;
                $bestRank = $rank;
            }
        }

        return $best;
    }
}
