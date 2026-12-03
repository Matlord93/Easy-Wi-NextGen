<?php

declare(strict_types=1);

namespace App\Tests\Module\Core\Application;

use App\Module\Core\Application\ApiErrorResponseFactory;
use App\Module\Core\Application\TraceContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Translation\IdentityTranslator;

final class ApiErrorResponseFactoryTest extends TestCase
{
    public function testMapsHttpExceptionToDocumentedEnvelope(): void
    {
        $correlationId = 'c66566f3-641d-45d0-b17f-12886b9ae033';
        $request = Request::create('/api/v1/item', server: ['HTTP_X_CORRELATION_ID' => $correlationId]);
        $response = $this->factory()->create($request, new NotFoundHttpException('Item not found.'));
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('NOT_FOUND', $data['error']['code']);
        self::assertSame('Item not found.', $data['error']['message']);
        self::assertSame($data['error']['request_id'], $response->headers->get('X-Request-ID'));
        self::assertSame($correlationId, $data['error']['correlation_id']);
        self::assertSame($correlationId, $response->headers->get('X-Correlation-ID'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testHidesInternalExceptionMessage(): void
    {
        $response = $this->factory()->create(Request::create('/api/v1/item'), new \RuntimeException('database password leaked'));
        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('password', (string) $response->getContent());
    }

    public function testHidesRoutingDiagnosticsAndPreservesProtocolHeaders(): void
    {
        $request = Request::create('/api/v1/item');
        $notFound = $this->factory()->create($request, new NotFoundHttpException('No route found for internal route', new ResourceNotFoundException()));
        self::assertStringNotContainsString('internal route', (string) $notFound->getContent());
        self::assertStringContainsString('api_problem_not_found', (string) $notFound->getContent());

        $notAllowed = $this->factory()->create($request, new MethodNotAllowedHttpException(['GET', 'HEAD'], 'internal controller'));
        self::assertSame('GET, HEAD', $notAllowed->headers->get('Allow'));
        self::assertStringNotContainsString('internal controller', (string) $notAllowed->getContent());

        $rateLimited = $this->factory()->create($request, new TooManyRequestsHttpException(20));
        self::assertSame('20', $rateLimited->headers->get('Retry-After'));
    }

    public function testBearerAndCsrfHaveDistinctStatusesAndHeaders(): void
    {
        $request = Request::create('/api/v1/item');
        $unauthorized = $this->factory()->create($request, new UnauthorizedHttpException('Bearer', 'Invalid token.'));
        self::assertSame(401, $unauthorized->getStatusCode());
        self::assertSame('Bearer', $unauthorized->headers->get('WWW-Authenticate'));
        self::assertStringContainsString('api_problem_bearer_required', (string) $unauthorized->getContent());
        self::assertStringNotContainsString('FORM_EXPIRED', (string) $unauthorized->getContent());

        $expired = $this->factory()->create($request, new UnauthorizedHttpException('csrf', 'Invalid CSRF token.'));
        self::assertSame(403, $expired->getStatusCode());
        self::assertFalse($expired->headers->has('WWW-Authenticate'));
        self::assertSame('form_expired', $expired->headers->get('X-EasyWi-Problem'));
    }

    public function testMapsBadJsonAndUnprocessableInputToValidationErrors(): void
    {
        $request = Request::create('/api/v1/item');
        $malformed = $this->factory()->create($request, new BadRequestHttpException('Malformed input', new \JsonException('Syntax error')));
        self::assertSame(400, $malformed->getStatusCode());
        self::assertStringContainsString('error_invalid_json_payload', (string) $malformed->getContent());

        $unprocessable = $this->factory()->create($request, new UnprocessableEntityHttpException());
        self::assertSame(422, $unprocessable->getStatusCode());
        self::assertStringContainsString('VALIDATION_FAILED', (string) $unprocessable->getContent());
    }

    private function factory(): ApiErrorResponseFactory
    {
        return new ApiErrorResponseFactory(new TraceContext(), new IdentityTranslator());
    }
}
