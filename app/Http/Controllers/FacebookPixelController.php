<?php

namespace App\Http\Controllers;

use App\Services\FacebookConversionsApiService;
use Illuminate\Http\JsonResponse;

class FacebookPixelController extends Controller
{
    public function publicConfig(FacebookConversionsApiService $facebook): JsonResponse
    {
        $pixelId = (string) config('services.facebook.pixel_id');

        return response()->json([
            'configured' => $pixelId !== '',
            'pixelId' => $pixelId,
            'contentIdField' => $facebook->contentIdField(),
        ]);
    }
}
