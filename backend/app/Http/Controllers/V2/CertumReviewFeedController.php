<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2;

use App\Models\ApiToken;
use App\Services\Order\Document\ReviewFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CertumReviewFeedController
{
    public function __invoke(Request $request, ReviewFeed $feed): JsonResponse
    {
        $token = $request->attributes->get('authenticated_api_token');
        if (! $token instanceof ApiToken) {
            return response()->json(['code' => 0, 'msg' => 'Unauthorized'], 401);
        }

        return $feed->response($request, $token->user_id);
    }
}
