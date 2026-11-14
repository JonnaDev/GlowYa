<?php

declare(strict_types=1);

namespace App\Modules\Shopify\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifica que el webhook viene de Shopify usando HMAC-SHA256.
 *
 * Los webhooks creados desde Settings → Notifications → Webhooks
 * se firman con el webhook signing secret de la tienda (no el API secret de la app).
 */
class VerifyShopifyWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $hmacHeader = $request->header('X-Shopify-Hmac-Sha256', '');

        // Prioriza SHOPIFY_WEBHOOK_SECRET; fallback al API secret de la app.
        $secret = config('services.shopify.webhook_secret')
            ?? config('services.shopify.api_secret');

        $payload = $request->getContent();

        $computed = base64_encode(
            hash_hmac('sha256', $payload, $secret, binary: true)
        );

        if (! hash_equals($computed, $hmacHeader)) {
            // Sin este registro un 401 es invisible: el webhook "no llega" y no
            // hay forma de distinguirlo de que Shopify nunca lo haya enviado.
            Log::channel('single')->warning('[Shopify Webhook] Firma inválida', [
                'topic' => $request->header('X-Shopify-Topic'),
                'shop' => $request->header('X-Shopify-Shop-Domain'),
                'webhook_id' => $request->header('X-Shopify-Webhook-Id'),
                'signature_present' => $hmacHeader !== '',
                'secret_source' => config('services.shopify.webhook_secret') !== null
                    ? 'SHOPIFY_WEBHOOK_SECRET'
                    : 'SHOPIFY_API_SECRET',
            ]);

            abort(401, 'Invalid webhook signature.');
        }

        return $next($request);
    }
}
