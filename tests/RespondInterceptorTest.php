<?php

declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\CallableInvokerInterface;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;
use Componenta\Http\Responder;
use Componenta\Interceptor\CallableContext;
use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ContextHandlerInterface;
use Componenta\Interceptor\Http\Attribute\Created;
use Componenta\Interceptor\Http\Attribute\Respond;
use Componenta\Interceptor\Http\RespondInterceptor;
use Componenta\Interceptor\Scope;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;

interface RespondInjectedDependencyInterface
{
    public function value(): string;
}

final readonly class RespondInjectedDependency implements RespondInjectedDependencyInterface
{
    public function __construct(private string $value)
    {
    }

    public function value(): string
    {
        return $this->value;
    }
}

function respondContainer(): Container
{
    static $container = null;

    if ($container instanceof Container) {
        return $container;
    }

    $value = (new ContainerFactory())->create(
        new Config([], new Environment([])),
        new DependencyDefinitions([]),
    );

    if (!$value->container instanceof Container) {
        throw new RuntimeException('Expected Componenta DI container.');
    }

    return $container = $value->container;
}

function respondInvoker(): CallableInvokerInterface
{
    $invoker = respondContainer()->get(CallableInvokerInterface::class);

    return $invoker instanceof CallableInvokerInterface
        ? $invoker
        : throw new RuntimeException('Expected a DI-aware callable invoker.');
}

final readonly class RespondFixedResultHandler implements ContextHandlerInterface
{
    public function __construct(private mixed $result)
    {
    }

    public function handle(CallableContextInterface $context): mixed
    {
        return $this->result;
    }
}

final class RespondAttributeFactoryFixture
{
    #[Respond(
        202,
        factory: static function (Closure $respond, mixed $result): ResponseInterface {
            return $respond()
                ->withHeader('X-Factory', 'closure')
                ->withHeader('X-Factory-Result', is_array($result) ? 'array' : get_debug_type($result));
        },
    )]
    public function closure(): array
    {
        return [];
    }

    #[Respond(203, factory: self::modify(...))]
    public function firstClassCallable(): array
    {
        return [];
    }

    private static function modify(Closure $respond, mixed $result): ResponseInterface
    {
        return $respond()
            ->withHeader('X-Factory', 'first-class')
            ->withHeader('X-Factory-Result', is_array($result) ? 'array' : get_debug_type($result));
    }
}

it('wraps handler result into a response', function () {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $interceptor = new RespondInterceptor($responder, respondInvoker(), status: 201, contentType: 'application/json');
    $context = new CallableContext(static fn () => null);

    $response = $interceptor->intercept($context, new RespondFixedResultHandler(['id' => 1]));

    expect($response->getStatusCode())->toBe(201)
        ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and((string) $response->getBody())->toBe('{"id":1}');
});

it('applies configured headers to a wrapped response', function () {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $interceptor = new RespondInterceptor(
        $responder,
        respondInvoker(),
        headers: [
            'Cache-Control' => 'no-store',
            'Vary' => ['Accept', 'Authorization'],
        ],
    );
    $context = new CallableContext(static fn () => null);

    $response = $interceptor->intercept($context, new RespondFixedResultHandler(['id' => 1]));

    expect($response->getHeaderLine('Cache-Control'))->toBe('no-store')
        ->and($response->getHeader('Vary'))->toBe(['Accept', 'Authorization']);
});

it('applies configured headers when the handler already returns a response', function () {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $interceptor = new RespondInterceptor(
        $responder,
        respondInvoker(),
        status: 201,
        contentType: 'application/json',
        headers: [
            'Cache-Control' => 'no-store',
            'X-Request-Id' => 'request-1',
        ],
    );
    $context = new CallableContext(static fn () => null);
    $result = $factory->createResponse(202)
        ->withHeader('Cache-Control', 'private')
        ->withHeader('X-Origin', 'handler');

    $response = $interceptor->intercept($context, new RespondFixedResultHandler($result));

    expect($response->getStatusCode())->toBe(202)
        ->and($response->getHeaderLine('Cache-Control'))->toBe('no-store')
        ->and($response->getHeaderLine('X-Request-Id'))->toBe('request-1')
        ->and($response->getHeaderLine('X-Origin'))->toBe('handler');
});

it('applies the response factory after configured headers', function () {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $interceptor = new RespondInterceptor(
        $responder,
        respondInvoker(),
        status: 201,
        headers: ['X-Stage' => 'headers'],
        factory: static function (Closure $respond, mixed $result): ResponseInterface {
            $response = $respond();

            return $response
                ->withStatus(is_array($result) && $result['id'] === 1 ? 202 : 500)
                ->withHeader('X-Stage', $response->getHeaderLine('X-Stage') . ', factory');
        },
    );
    $context = new CallableContext(static fn () => null);

    $response = $interceptor->intercept($context, new RespondFixedResultHandler(['id' => 1]));

    expect($response->getStatusCode())->toBe(202)
        ->and($response->getHeaderLine('X-Stage'))->toBe('headers, factory');
});

it('lets the response factory replace the result passed to the configured responder', function () {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $interceptor = new RespondInterceptor(
        $responder,
        respondInvoker(),
        contentType: 'application/json',
        factory: static fn(Closure $respond, mixed $result): ResponseInterface =>
            $respond(['source_id' => $result['id'], 'projected' => true]),
    );
    $context = new CallableContext(static fn () => null);

    $response = $interceptor->intercept(
        $context,
        new RespondFixedResultHandler(['id' => 7]),
    );

    expect((string) $response->getBody())
        ->toBe('{"source_id":7,"projected":true}');
});

it('distinguishes an omitted response result from an explicit null override', function () {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $context = new CallableContext(static fn () => null);

    $default = new RespondInterceptor(
        $responder,
        respondInvoker(),
        factory: static fn(Closure $respond): ResponseInterface => $respond(),
    );
    $null = new RespondInterceptor(
        $responder,
        respondInvoker(),
        factory: static fn(Closure $respond): ResponseInterface => $respond(null),
    );

    $handler = new RespondFixedResultHandler(['id' => 1]);

    $defaultResponse = $default->intercept($context, $handler);
    $nullResponse = $null->intercept($context, $handler);

    expect((string) $defaultResponse->getBody())->toBe('{"id":1}')
        ->and($nullResponse->getStatusCode())->toBe(200)
        ->and((string) $nullResponse->getBody())->toBe('');
});

it('preserves a named replacement passed to the configured responder', function (): void {
    $factory = new Psr17Factory();
    $interceptor = new RespondInterceptor(
        new Responder($factory, $factory),
        respondInvoker(),
        contentType: 'application/json',
        factory: static fn (Closure $respond, array $result): ResponseInterface =>
            $respond(result: ['replacement' => $result['original']]),
    );

    $response = $interceptor->intercept(
        new CallableContext(static fn () => null),
        new RespondFixedResultHandler(['original' => true]),
    );

    expect((string) $response->getBody())->toBe('{"replacement":true}');
});

it('rejects multiple replacements passed to the configured responder', function (): void {
    $factory = new Psr17Factory();
    $interceptor = new RespondInterceptor(
        new Responder($factory, $factory),
        respondInvoker(),
        factory: static fn (Closure $respond): ResponseInterface => $respond(['one'], ['two']),
    );

    expect(
        fn () => $interceptor->intercept(new CallableContext(static fn () => null), new RespondFixedResultHandler(null)),
    )->toThrow(InvalidArgumentException::class, 'Configured respond closure accepts zero or one result argument.');
});

it('passes an unchanged response through after one handler call', function (): void {
    $factory = new Psr17Factory();
    $response = $factory->createResponse(202)->withBody($factory->createStream('accepted'));
    $response->getBody()->seek(2);
    $handler = new class ($response) implements ContextHandlerInterface {
        public int $calls = 0;

        public function __construct(private ResponseInterface $response) {}

        public function handle(CallableContextInterface $context): ResponseInterface
        {
            $this->calls++;
            return $this->response;
        }
    };
    $interceptor = new RespondInterceptor(new Responder($factory, $factory), respondInvoker(), status: 201);

    $result = $interceptor->intercept(new CallableContext(static fn () => null), $handler);

    expect($result)->toBe($response)
        ->and($result->getBody()->tell())->toBe(2)
        ->and($handler->calls)->toBe(1);
});

it('loads the runtime classes from this package', function (): void {
    $source = dirname(__DIR__) . '/src/';

    foreach ([
        RespondInterceptor::class => 'RespondInterceptor.php',
        Respond::class => 'Attribute/Respond.php',
        Created::class => 'Attribute/Created.php',
    ] as $class => $file) {
        expect((new ReflectionClass($class))->getFileName())->toBe(realpath($source . $file));
    }
});

it('injects additional response factory parameters through Componenta DI', function () {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $container = respondContainer();
    $container->set(
        RespondInjectedDependencyInterface::class,
        new RespondInjectedDependency('from-container'),
    );
    $interceptor = new RespondInterceptor(
        $responder,
        respondInvoker(),
        factory: static function (
            Closure $respond,
            mixed $result,
            RespondInjectedDependencyInterface $dependency,
        ): ResponseInterface {
            return $respond()
                ->withHeader('X-Injected-Service', $dependency->value())
                ->withHeader(
                    'X-Factory-Result',
                    is_array($result) ? (string) ($result['id'] ?? '') : get_debug_type($result),
                );
        },
    );
    $context = new CallableContext(static fn () => null);

    $response = $interceptor->intercept(
        $context,
        new RespondFixedResultHandler(['id' => 42]),
    );

    expect($response->getHeaderLine('X-Injected-Service'))->toBe('from-container')
        ->and($response->getHeaderLine('X-Factory-Result'))->toBe('42');
});

it('rejects a factory result that is not a response', function () {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $interceptor = new RespondInterceptor(
        $responder,
        respondInvoker(),
        factory: static function (Closure $respond, mixed $result): string {
            return 'invalid';
        },
    );
    $context = new CallableContext(static fn () => null);

    expect(
        fn () => $interceptor->intercept($context, new RespondFixedResultHandler(['id' => 1])),
    )->toThrow(
        UnexpectedValueException::class,
        'Response factory must return Psr\Http\Message\ResponseInterface, string returned.',
    );
});

it('omits handler content when the response status prohibits it', function (int $status): void {
    $factory = new Psr17Factory();
    $responder = new Responder($factory, $factory);
    $interceptor = new RespondInterceptor($responder, respondInvoker(), status: $status);
    $context = new CallableContext(static fn () => null);

    $response = $interceptor->intercept($context, new RespondFixedResultHandler(['id' => 1]));

    expect($response->getStatusCode())->toBe($status)
        ->and((string) $response->getBody())->toBe('')
        ->and($response->getHeaderLine('Content-Length'))->toBe('');
})->with([103, 204, 205, 304]);

it('declares HTTP scope through response attributes', function () {
    $respond = new Respond(204);
    $created = new Created();

    expect($respond->scopes->contains(Scope::HTTP))->toBeTrue()
        ->and($created->scopes->contains(Scope::HTTP))->toBeTrue()
        ->and($created->interceptor)->toBe(RespondInterceptor::class)
        ->and($created->params)->toBe(['status' => 201, 'contentType' => 'application/json']);
});

it('passes response headers through attributes', function () {
    $headers = [
        'Cache-Control' => 'no-store',
        'Vary' => ['Accept', 'Authorization'],
    ];
    $respond = new Respond(202, 'application/json', $headers);
    $created = new Created(headers: $headers);

    expect($respond->params)->toBe([
        'status' => 202,
        'contentType' => 'application/json',
        'headers' => $headers,
    ])->and($created->params)->toBe([
        'status' => 201,
        'contentType' => 'application/json',
        'headers' => $headers,
    ]);
});

it('accepts a factory as the last response attribute argument', function () {
    $factory = static function (Closure $respond, mixed $result): ResponseInterface {
        return $respond()->withHeader(
            'X-Factory',
            is_array($result) && $result['id'] === 1 ? 'direct' : 'unexpected',
        );
    };
    $respond = new Respond(202, 'application/json', [], $factory);
    $created = new Created('application/json', [], $factory);

    expect($respond->params)->toBe([
        'status' => 202,
        'contentType' => 'application/json',
        'factory' => $factory,
    ])->and($created->params)->toBe([
        'status' => 201,
        'contentType' => 'application/json',
        'factory' => $factory,
    ]);
});

it('materializes PHP 8.5 closure and first-class callable attribute arguments', function () {
    $factory = new Psr17Factory();

    $closure = (new ReflectionMethod(RespondAttributeFactoryFixture::class, 'closure'))
        ->getAttributes(Respond::class)[0]
        ->newInstance();
    $firstClass = (new ReflectionMethod(RespondAttributeFactoryFixture::class, 'firstClassCallable'))
        ->getAttributes(Respond::class)[0]
        ->newInstance();

    $respond = static fn(): ResponseInterface => $factory->createResponse();

    $closureResponse = ($closure->params['factory'])($respond, ['id' => 1]);
    $firstClassResponse = ($firstClass->params['factory'])($respond, ['id' => 1]);

    expect($closure->params['status'])->toBe(202)
        ->and($closureResponse->getHeaderLine('X-Factory'))->toBe('closure')
        ->and($closureResponse->getHeaderLine('X-Factory-Result'))->toBe('array')
        ->and($firstClass->params['status'])->toBe(203)
        ->and($firstClassResponse->getHeaderLine('X-Factory'))->toBe('first-class')
        ->and($firstClassResponse->getHeaderLine('X-Factory-Result'))->toBe('array');
});

it('resolves the invocation request in a response factory without leaking it between requests', function (): void {
    $psr = new Psr17Factory();
    $interceptor = new RespondInterceptor(
        new Responder($psr, $psr),
        respondInvoker(),
        status: 201,
        contentType: 'application/json',
        headers: ['Cache-Control' => 'no-store'],
        factory: static function (
            Closure $respond,
            mixed $result,
            #[\Componenta\DI\Attribute\CurrentRequest] \Psr\Http\Message\ServerRequestInterface $request,
        ): ResponseInterface {
            return $respond()->withHeader('X-Factory-Request', $request->getHeaderLine('X-Request-ID'));
        },
    );

    foreach (['request-one', 'request-two'] as $id) {
        $request = new \Nyholm\Psr7\ServerRequest('GET', 'https://example.test/', ['X-Request-ID' => $id]);
        $context = new CallableContext(static fn() => null, [], [
            \Psr\Http\Message\ServerRequestInterface::class => $request,
        ]);
        $response = $interceptor->intercept($context, new RespondFixedResultHandler(['ok' => true]));
        expect($response->getStatusCode())->toBe(201)
            ->and($response->getHeaderLine('X-Factory-Request'))->toBe($id)
            ->and($response->getHeaderLine('Cache-Control'))->toBe('no-store')
            ->and(json_decode((string) $response->getBody(), true))->toBe(['ok' => true]);
    }
});

it('does not silently reuse a request when invocation context is missing', function (): void {
    $psr = new Psr17Factory();
    $interceptor = new RespondInterceptor(
        new Responder($psr, $psr),
        respondInvoker(),
        factory: static function (
            Closure $respond,
            mixed $result,
            #[\Componenta\DI\Attribute\CurrentRequest] \Psr\Http\Message\ServerRequestInterface $request,
        ): ResponseInterface {
            return $respond();
        },
    );

    expect(fn() => $interceptor->intercept(
        new CallableContext(static fn() => null),
        new RespondFixedResultHandler(['ok' => true]),
    ))->toThrow(\Componenta\DI\Exception\ResolutionException::class);
});
