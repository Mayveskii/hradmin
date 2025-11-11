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
        // IP Whitelist check
        if (!$this->isIpAllowed($request->ip())) {
            Log::warning('Bitrix24 webhook from unauthorized IP', [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
            
            return response()->json([
                'error' => 'Unauthorized',
                'message' => 'IP not whitelisted',
            ], BaseResponse::HTTP_FORBIDDEN);
        }

        $payload = $request->all();

        // Signature verification (if enabled)
        if (config('bitrix.webhook_verify_signature', false)) {
            $signature = $request->header('X-Bitrix-Signature');
            
            if (!$this->verifySignature($payload, $signature)) {
                Log::warning('Bitrix24 webhook with invalid signature', [
                    'ip' => $request->ip(),
                    'signature' => $signature,
                ]);
                
                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Invalid signature',
                ], BaseResponse::HTTP_FORBIDDEN);
            }
        }

        Log::info('Bitrix24 webhook received', [
            'event' => $payload['event'] ?? 'unknown',
            'ip' => $request->ip(),
        ]);

        ProcessBitrixWebhook::dispatch($payload)->onQueue('etl');

        return response()->noContent(BaseResponse::HTTP_ACCEPTED);
    }

    private function isIpAllowed(string $ip): bool
    {
        $whitelist = config('bitrix.webhook_ip_whitelist', []);
        
        if (empty($whitelist)) {
            // If no whitelist configured, allow all (dev mode)
            return true;
        }

        foreach ($whitelist as $allowedRange) {
            if ($this->ipInRange($ip, $allowedRange)) {
                return true;
            }
        }

        return false;
    }

    private function ipInRange(string $ip, string $range): bool
    {
        // Handle single IP
        if (!str_contains($range, '/')) {
            return $ip === $range;
        }

        // Handle CIDR notation
        [$subnet, $mask] = explode('/', $range);
        
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        $maskLong = -1 << (32 - (int) $mask);
        
        return ($ipLong & $maskLong) === ($subnetLong & $maskLong);
    }

    private function verifySignature(array $payload, ?string $signature): bool
    {
        if (empty($signature)) {
            return false;
        }

        $secret = config('bitrix.webhook_secret');
        
        if (empty($secret)) {
            Log::warning('Webhook signature verification enabled but secret not configured');
            return false;
        }

        $expectedSignature = hash_hmac('sha256', json_encode($payload), $secret);
        
        return hash_equals($expectedSignature, $signature);
    }
}


