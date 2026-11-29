<?php

declare(strict_types=1);

namespace Keel\Http;

use Keel\Http\Attribute\FromBody;
use Keel\Http\Attribute\FromCookie;
use Keel\Http\Attribute\FromFile;
use Keel\Http\Attribute\FromHeader;
use Keel\Http\Attribute\FromQuery;
use Keel\Http\Exception\BadRequestException;
use Keel\Routing\Route;
use Keel\Routing\RouteMatch;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Resolves the arguments of a route handler, in this order per parameter:
 * the request / RouteMatch / Route / Input by type, #[FromQuery], #[FromBody], #[FromHeader],
 * #[FromCookie], #[FromFile], a path placeholder
 * with the parameter's name (type-cast), a request attribute keyed by the parameter's class
 * (what SessionMiddleware and auth middleware leave behind), a service from the container
 * (never for a RequestScoped type), the default value.
 */
final class ArgumentResolver
{
    private const int REQUEST = 0;

    private const int MATCH = 1;

    private const int ROUTE = 2;

    private const int QUERY = 3;

    private const int BODY = 4;

    private const int DYNAMIC = 5;

    private const int INPUT = 6;

    private const int HEADER = 7;

    private const int COOKIE = 8;

    private const int FILE = 9;

    /** @var array<string, list<array{0: int, 1: \ReflectionParameter, 2: string|null}>> per handler: source, parameter, class */
    private array $plans = [];

    /** Created on first use, so GET-only workers never load the body parser. */
    private ?Hydrator $hydrator = null;

    private ?BodyParser $bodies = null;

    public function __construct(private readonly ContainerInterface $container) {}

    private function hydrator(): Hydrator
    {
        return $this->hydrator ??= new Hydrator();
    }

    private function bodies(): BodyParser
    {
        return $this->bodies ??= new BodyParser();
    }

    /**
     * @return list<mixed>
     */
    public function resolve(\ReflectionFunctionAbstract $handler, ServerRequestInterface $request, RouteMatch $match): array
    {
        $key = self::describe($handler);
        $plan = $this->plans[$key] ??= self::plan($handler);

        $arguments = [];
        foreach ($plan as [$source, $parameter, $class]) {
            $arguments[] = match ($source) {
                self::REQUEST => $request,
                self::MATCH => $match,
                self::ROUTE => $match->route,
                self::QUERY => $this->fromQuery($parameter, $class, $request),
                self::BODY => $this->fromBody($parameter, $class, $request),
                self::INPUT => new Input($request, $match, $this->bodies(), $this->hydrator()),
                self::HEADER => $this->fromHeader($parameter, $request),
                self::COOKIE => $this->fromCookie($parameter, $request),
                self::FILE => $this->fromFile($parameter, $request),
                default => $this->argument($parameter, $class, $request, $match, $handler),
            };
        }

        return $arguments;
    }

    /**
     * Decides once per handler where each parameter comes from; attributes are not re-read per request.
     *
     * @return list<array{0: int, 1: \ReflectionParameter, 2: string|null}>
     */
    private static function plan(\ReflectionFunctionAbstract $handler): array
    {
        $plan = [];
        foreach ($handler->getParameters() as $parameter) {
            $type = $parameter->getType();
            $class = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;

            $source = self::DYNAMIC;
            if ($class !== null && is_a(ServerRequestInterface::class, $class, true)) {
                $source = self::REQUEST;
            } elseif ($class === RouteMatch::class) {
                $source = self::MATCH;
            } elseif ($class === Route::class) {
                $source = self::ROUTE;
            } elseif ($class === Input::class) {
                $source = self::INPUT;
            } elseif ($parameter->getAttributes(FromHeader::class) !== []) {
                $source = self::HEADER;
            } elseif ($parameter->getAttributes(FromCookie::class) !== []) {
                $source = self::COOKIE;
            } elseif ($parameter->getAttributes(FromFile::class) !== []) {
                $source = self::FILE;
            } elseif ($parameter->getAttributes(FromQuery::class) !== []) {
                $source = self::QUERY;
            } elseif ($parameter->getAttributes(FromBody::class) !== []) {
                if ($type instanceof \ReflectionNamedType && $type->isBuiltin() && !in_array($type->getName(), ['array', 'iterable', 'mixed'], true)) {
                    throw new \LogicException(sprintf(
                        'Parameter $%s of %s: #[FromBody] needs a DTO class or an array, %s cannot hold a request body',
                        $parameter->getName(),
                        self::describe($handler),
                        $type->getName(),
                    ));
                }
                $source = self::BODY;
            }

            $plan[] = [$source, $parameter, $class];
        }

        return $plan;
    }

    private function argument(
        \ReflectionParameter $parameter,
        ?string $class,
        ServerRequestInterface $request,
        RouteMatch $match,
        \ReflectionFunctionAbstract $handler,
    ): mixed {
        $name = $parameter->getName();
        $type = $parameter->getType();

        if (array_key_exists($name, $match->params)) {
            return $this->hydrator()->cast($match->params[$name], $parameter, $name);
        }

        // Objects a middleware stored under their class name (Session, auth identity, ...).
        if ($class !== null) {
            $attribute = $request->getAttribute($class);
            if ($attribute instanceof $class) {
                return $attribute;
            }
        }

        if ($class !== null && !is_a($class, RequestScoped::class, true) && $this->container->has($class)) {
            return $this->container->get($class);
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($type !== null && $type->allowsNull()) {
            return null;
        }

        throw new \LogicException(sprintf(
            'Cannot resolve parameter $%s of %s: not a placeholder, not a service, no default',
            $name,
            self::describe($handler),
        ));
    }

    private function fromQuery(\ReflectionParameter $parameter, ?string $class, ServerRequestInterface $request): mixed
    {
        /** @var array<string, mixed> $query */
        $query = $request->getQueryParams();

        if ($class !== null && class_exists($class) && !enum_exists($class)) {
            return $this->hydrator()->hydrate($class, $query);
        }

        $name = $parameter->getName();
        if (array_key_exists($name, $query)) {
            return $this->hydrator()->cast($query[$name], $parameter, $name);
        }
        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }
        if ($parameter->allowsNull()) {
            return null;
        }

        throw new BadRequestException(sprintf('Missing query parameter "%s"', $name));
    }

    private function fromHeader(\ReflectionParameter $parameter, ServerRequestInterface $request): mixed
    {
        $name = $parameter->getAttributes(FromHeader::class)[0]->newInstance()->name;

        return $this->scalarOrDefault($parameter, $request->hasHeader($name) ? $request->getHeaderLine($name) : null, $name, 'header');
    }

    private function fromCookie(\ReflectionParameter $parameter, ServerRequestInterface $request): mixed
    {
        $name = $parameter->getAttributes(FromCookie::class)[0]->newInstance()->name ?? $parameter->getName();
        $value = $request->getCookieParams()[$name] ?? null;

        return $this->scalarOrDefault($parameter, is_string($value) ? $value : null, $name, 'cookie');
    }

    /**
     * One uploaded file (or, for an array parameter, every file of the field), validated by the
     * parameter's rules; a failed upload is 400.
     */
    private function fromFile(\ReflectionParameter $parameter, ServerRequestInterface $request): mixed
    {
        $name = $parameter->getAttributes(FromFile::class)[0]->newInstance()->name ?? $parameter->getName();
        $type = $parameter->getType();
        $wantsList = $type instanceof \ReflectionNamedType && in_array($type->getName(), ['array', 'iterable'], true);
        $field = $request->getUploadedFiles()[$name] ?? null;

        $files = [];
        foreach (is_array($field) ? $field : [$field] as $file) {
            if ($file instanceof UploadedFileInterface) {
                if ($file->getError() !== \UPLOAD_ERR_OK) {
                    throw new BadRequestException('Invalid request data', [], [sprintf('%s: upload failed (error %d)', $name, $file->getError())]);
                }
                $this->hydrator()->check($file, $parameter, $name);
                $files[] = $file;
            }
        }

        if ($wantsList) {
            return $files;
        }
        if ($files !== []) {
            return $files[0];
        }
        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }
        if ($parameter->allowsNull()) {
            return null;
        }

        throw new BadRequestException(sprintf('Missing file "%s"', $name));
    }

    /**
     * A header or cookie value cast to the parameter type; absent: the default, null when nullable, else 400.
     */
    private function scalarOrDefault(\ReflectionParameter $parameter, ?string $value, string $name, string $kind): mixed
    {
        if ($value !== null) {
            return $this->hydrator()->cast($value, $parameter, $name);
        }
        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }
        if ($parameter->allowsNull()) {
            return null;
        }

        throw new BadRequestException(sprintf('Missing %s "%s"', $kind, $name));
    }

    private function fromBody(\ReflectionParameter $parameter, ?string $class, ServerRequestInterface $request): mixed
    {
        $body = $this->bodies()->parse($request);

        if ($class !== null && class_exists($class)) {
            return $this->hydrator()->hydrate($class, $body);
        }

        return $body;
    }

    private static function describe(\ReflectionFunctionAbstract $handler): string
    {
        return $handler instanceof \ReflectionMethod
            ? $handler->getDeclaringClass()->getName() . '::' . $handler->getName()
            : $handler->getName();
    }
}
