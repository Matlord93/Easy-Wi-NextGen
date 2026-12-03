<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Infrastructure\Config\ScalarValue;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ApiErrorResponseFactory
{
    public function __construct(private TraceContext $traceContext, private TranslatorInterface $translator)
    {
    }

    public function create(Request $request, \Throwable $exception): JsonResponse
    {
        $status = $exception instanceof HttpExceptionInterface
            ? $exception->getStatusCode()
            : ($exception instanceof \InvalidArgumentException ? 400 : 500);
        $exceptionHeaders = $exception instanceof HttpExceptionInterface ? array_change_key_case($exception->getHeaders()) : [];
        $challenge = ScalarValue::text($exceptionHeaders['www-authenticate'] ?? null);
        $csrf = in_array($status, [401, 403], true)
            && ('csrf' === $challenge || str_contains(strtolower($exception->getMessage()), 'csrf'));
        if ($csrf) {
            $status = 403;
        }
        $code = match ($status) {
            400, 422 => 'VALIDATION_FAILED',
            401 => 'UNAUTHORIZED',
            403 => $csrf ? 'FORM_EXPIRED' : 'FORBIDDEN',
            404 => 'NOT_FOUND',
            405 => 'METHOD_NOT_ALLOWED',
            409 => 'CONFLICT',
            429 => 'RATE_LIMITED',
            default => $status >= 500 ? 'INTERNAL_ERROR' : 'REQUEST_FAILED',
        };
        $publicHttpMessage = $exception instanceof HttpExceptionInterface ? trim($exception->getMessage()) : '';
        $messageKey = match (true) {
            $csrf => 'portal_problem_form_expired_message',
            401 === $status && str_starts_with(strtolower($challenge), 'bearer') => 'api_problem_bearer_required',
            401 === $status => 'portal_problem_login_required_message',
            403 === $status && '' === $publicHttpMessage => 'portal_problem_forbidden_message',
            404 === $status && ($exception->getPrevious() instanceof ResourceNotFoundException || '' === $publicHttpMessage) => 'api_problem_not_found',
            405 === $status => 'api_problem_method_not_allowed',
            429 === $status => 'portal_problem_rate_limited_message',
            $status >= 500 => 'portal_problem_unavailable_message',
            400 === $status && $exception->getPrevious() instanceof \JsonException => 'error_invalid_json_payload',
            '' === $publicHttpMessage => match ($status) {
                400, 422 => 'api_problem_validation_failed',
                409 => 'api_problem_conflict',
                default => 'api_problem_request_failed',
            },
            default => null,
        };
        $message = null === $messageKey
            ? $this->translator->trans($publicHttpMessage)
            : $this->translator->trans($messageKey, [], 'portal');
        $requestId = $this->traceContext->requestId($request);
        $correlationId = $this->traceContext->correlationId($request);
        $headers = [
            TraceContext::REQUEST_HEADER => $requestId,
            TraceContext::CORRELATION_HEADER => $correlationId,
            'Cache-Control' => 'private, no-store',
        ];
        foreach (['Allow', 'Retry-After', 'WWW-Authenticate'] as $header) {
            $value = ScalarValue::text($exceptionHeaders[strtolower($header)] ?? null);
            if ('' !== $value && !($csrf && 'WWW-Authenticate' === $header)) {
                $headers[$header] = $value;
            }
        }
        if ($csrf) {
            $headers['X-EasyWi-Problem'] = 'form_expired';
        }

        return new JsonResponse(['error' => [
            'code' => $code,
            'message' => $message,
            'request_id' => $requestId,
            'correlation_id' => $correlationId,
            'details' => (object) [],
        ]], $status, $headers);
    }
}
