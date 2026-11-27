<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ApiErrorCode;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CertumReviewFeedStatus
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken()) {
            return response()->json(['code' => 0, 'msg' => 'Unauthorized'], 401);
        }
        $response = $next($request);
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $body = $response->getData(true);
        if (($body['code'] ?? null) !== 0) {
            return $response;
        }
        if (($body['errors']['error_code'] ?? null) === ApiErrorCode::RATE_LIMITED) {
            return $response->setStatusCode(429)->header('Retry-After', (string) $body['errors']['retry_after']);
        }
        $status = match ($body['msg'] ?? null) {
            'Unauthorized' => 401,
            'Api token is disabled', 'Account is disabled', 'IP is not allowed' => 403,
            default => 200,
        };

        return $response->setStatusCode($status);
    }
}
