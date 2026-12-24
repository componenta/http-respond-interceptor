# Componenta HTTP Respond Interceptor

HTTP interceptor for `componenta/interceptor` that turns a route handler result into a PSR-7 response through `Componenta\Http\Responder`.

**[Русская документация](README.ru.md)**

## Requirements

The current stack uses PHP 8.5.13+, Interceptor 4, DI 6 and Responder 3.
For a callback in an attribute, use a capture-free static function or a first-class callable.

## Boundary

This package contains:

- `RespondInterceptor`
- `#[Respond]`
- `#[Created]` as a shortcut for status `201`

It does not create the HTTP application, router, or PSR-17 factories. Those parts are provided by `componenta/app-http`, `componenta/router-app`, `componenta/http-psr-*`, and `componenta/http-responder`.

## Installation

```bash
composer require componenta/http-respond-interceptor
```

## Quick Start

```php
use Componenta\Interceptor\Http\Attribute\Respond;

final class HealthController
{
    #[Respond(200, 'application/json')]
    public function __invoke(): array
    {
        return ['status' => 'ok'];
    }
}
```

`#[Respond]` extends `Componenta\Interceptor\Attribute\Intercept`. `AttributeInterceptor` creates `RespondInterceptor` through the container, and `RespondInterceptor` calls `Responder::respond($status, $result, $contentType)`.

## Response Factory

The last argument of `#[Respond]` is an optional response factory. It receives a configured `Closure $respond` as its first argument and the result returned by the downstream handler/interceptor chain as its second `mixed` argument. Any parameters after those two are resolved through Componenta DI's normal callable-invocation pipeline. The factory must return a `ResponseInterface`.

The `$respond` closure is bound to the attribute's status, content type and headers. Calling `$respond()` uses the original downstream result. Both `$respond($replacement)` and `$respond(result: $replacement)` use the supplied value. Passing `null` explicitly uses a null response body. The closure applies configured headers before returning, so the factory can replace them afterwards.

PHP 8.5 allows a static closure directly in an attribute:

```php
use Closure;
use Psr\Http\Message\ResponseInterface;

#[Respond(
    200,
    'application/json',
    factory: static function (Closure $respond, mixed $result): ResponseInterface {
        return $respond()
            ->withStatus(202)
            ->withHeader('X-Response-Source', 'factory');
    },
)]
public function show(): array {}
```

First-class callables are supported as well:

```php
final class UserController
{
    #[Respond(200, factory: self::decorate(...))]
    public function show(): array
    {
        return [];
    }

    private static function decorate(Closure $respond, mixed $result): ResponseInterface
    {
        return $respond()->withHeader('Cache-Control', 'no-store');
    }
}
```

`#[Created]` supports the same final factory argument.

Additional services can be injected after the first two reserved arguments. For example, when the application binds Symfony's `SerializerInterface`, it can be requested directly by type:

```php
use Closure;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Serializer\SerializerInterface;

#[Respond(
    200,
    factory: static function (
        Closure $respond,
        mixed $result,
        SerializerInterface $serializer,
    ): ResponseInterface {
        return $respond($serializer->serialize($result, 'json'))
            ->withHeader('X-Response-Source', 'serialized-factory');
    },
)]
public function show(): object {}
```

The third and later parameters are not limited to serializers; any service resolvable by Componenta DI can be requested there. The first two positions always remain the configured respond closure and downstream result. This lets a factory serialize or project an unsupported DTO first and then hand the transformed value back to the normal Responder without injecting Responder itself.


If a factory returns anything other than `ResponseInterface`, `RespondInterceptor` throws `UnexpectedValueException`.

## Status Codes

```php
use Componenta\Interceptor\Http\Attribute\Created;
use Componenta\Interceptor\Http\Attribute\Respond;

#[Created]
public function create(): array {}

#[Respond(204)]
public function delete(): null {}
```

`#[Respond(204)]` returns an empty response because this behavior belongs to `Componenta\Http\Responder`.

## HTTP Headers

Pass response headers through `#[Respond]` or `#[Created]` with the `headers` argument. Header values may be a string or an array of strings.

```php
#[Respond(
    200,
    'application/json',
    headers: [
        'Cache-Control' => 'no-store',
        'Vary' => ['Accept', 'Authorization'],
    ],
)]
public function show(): array {}

#[Created(headers: ['Location' => '/users/42'])]
public function create(): array {}
```

The interceptor applies configured headers after `Responder::respond()`. They are therefore also applied when the handler already returns a `ResponseInterface`, and a configured header replaces an existing header with the same name. The configured `$respond` closure applies these headers to every response it builds. A factory receives the original downstream result separately and can call `$respond()` or `$respond($replacement)`; after the closure returns, the factory remains free to override those headers.

The interceptor can be configured directly in the same way. Direct construction also requires a DI-aware `CallableInvokerInterface`; normal attribute-based construction receives it from the container automatically:

```php
new RespondInterceptor(
    $responder,
    $invoker,
    status: 200,
    contentType: 'application/json',
    headers: ['Cache-Control' => 'no-store'],
    factory: static function (Closure $respond, mixed $result): ResponseInterface {
        return $respond()->withHeader('X-Response-Source', 'factory');
    },
);
```

Pass `factory` by name to keep the default status and headers of `#[Created]`.

```php
use Componenta\Interceptor\Http\Attribute\Created;
use Psr\Http\Message\ResponseInterface;

#[Created(factory: static function (Closure $respond, array $result): ResponseInterface {
    return $respond()->withHeader('Location', '/users/' . $result['id']);
})]
function createUser(): array
{
    return ['id' => 42];
}
```

## Ordering With Serialization

A factory that needs the original DTO should normally serialize inside the factory instead of placing `#[Serialize]` below `#[Respond]`:

```php
#[Respond(200, 'application/json', factory: UserResponseFactory::create(...))]
public function show(): User {}
```

The factory then receives the original `User`, may inject `SerializerInterface`, and can call `$respond($serializer->serialize($result, 'json'))`. If `#[Serialize]` is still placed below `#[Respond]`, the factory's second argument is the serialized inner-chain result rather than the original DTO.

## Scope

`RespondInterceptor` and `#[Respond]` declare `Scope::HTTP`. Router App sets that scope on `CallableContextInterface` when invoking a route handler. Attribute interception applies scope filtering when the context declares a scope.

## License

MIT
