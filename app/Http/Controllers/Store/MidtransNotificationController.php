<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Services\MidtransService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MidtransNotificationController extends Controller
{
    public function __construct(
        private MidtransService $midtransService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $result = $this->midtransService->handleNotification($request->all());

        return response()->json(['message' => $result['message']], $result['status']);
    }
}
