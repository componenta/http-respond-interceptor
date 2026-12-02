<?php

declare(strict_types=1);

namespace Componenta\Interceptor\Http;

use Closure;
use Componenta\DI\CallableInvokerInterface;
use Componenta\Http\Responder;
use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ContextHandlerInterface;
use Componenta\Interceptor\InterceptorInterface;
use Componenta\Interceptor\Scope;
use Componenta\Scope\ScopedInterface;
use Componenta\Scope\Scopes;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use UnexpectedValueException;

final readonly class RespondInterceptor implements InterceptorInterface, ScopedInterface
{
    public Scopes $scopes;

    /**
     * @param array<string, string|string[]> $headers
     * @param Closure|null $factory Receives a configured respond closure and the handler result first; trailing parameters are resolved by DI.
     */
    public function __construct(
        private Responder $responder,
        private CallableInvokerInterface $invoker,
        private int $status = 200,
        private ?string $contentType = null,
        private array $headers = [],
        private ?Closure $factory = null,
    ) {
        $this->scopes = Scopes::of(Scope::HTTP);
    }

    public function intercept(
        CallableContextInterface $context,
        ContextHandlerInterface $handler,
    ): ResponseInterface {
        $result = $handler->handle($context);

        if ($this->factory === null) {
            return self::buildResponse($this->responder, $this->status, $result, $this->contentType, $this->headers);
        }

        $responder = $this->responder;

        $status = $this->status;
        $headers = $this->headers;
        $contentType = $this->contentType;

        $respond = static function (mixed ...$arguments) use ($result, $responder, $status, $headers, $contentType): ResponseInterface {
            if (count($arguments) > 1) {
                throw new InvalidArgumentException(
                    'Configured respond closure accepts zero or one result argument.',
                );
            }

            $content = $arguments === [] ? $result : array_first($arguments);
            return self::buildResponse($responder, $status, $content, $contentType, $headers);
        };

        $parameters = [$respond, $result];
        $request = $context->getAttribute(ServerRequestInterface::class);
        if ($request instanceof ServerRequestInterface) {
            $parameters[ServerRequestInterface::class] = $request;
        }

        $response = $this->invoker->call($this->factory, $parameters);

        if (!$response instanceof ResponseInterface) {
            throw new UnexpectedValueException(sprintf(
                'Response factory must return %s, %s returned.',
                ResponseInterface::class,
                get_debug_type($response),
            ));
        }

        return $response;
    }

    /** @param array<string, string|string[]> $headers */
    private static function buildResponse(
        Responder $responder,
        int $status,
        mixed $content,
        ?string $contentType,
        array $headers,
    ): ResponseInterface {
        $response = $responder->respond($status, $content, $contentType);
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
