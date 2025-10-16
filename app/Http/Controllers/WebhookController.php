<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use App\Jobs\ProcessBitrixWebhook;

class WebhookController extends Controller
{
    public function handle(Request $request): Response
    {
        // Minimal validation placeholder: extend with signature verification.
        $payload = $request->all();

        Log::info('Bitrix24 webhook received', [
            'headers' => $request->headers->all(),
            'payload' => $payload,
        ]);

        ProcessBitrixWebhook::dispatch($payload)->onQueue('etl');

        return response()->noContent(BaseResponse::HTTP_ACCEPTED);
    }
}


