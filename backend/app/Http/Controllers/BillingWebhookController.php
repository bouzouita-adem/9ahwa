<?php

namespace App\Http\Controllers;

use App\Support\Billing\BillingWebhookInbox;
use App\Support\Billing\BillingWebhookProviderRegistry;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class BillingWebhookController extends Controller
{
    public function receive(
        Request $request,
        string $provider,
        BillingWebhookProviderRegistry $providers,
        BillingWebhookInbox $inbox,
    ): Response {
        $adapter = $providers->find($provider);
        abort_unless($adapter, 404);

        $contentLength = $request->header('Content-Length');
        abort_if(is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > 65536, 413);
        $rawBody = $request->getContent();
        abort_if(strlen($rawBody) > 65536, 413);
        $signature = $request->header('X-Billing-Signature');
        abort_if(is_string($signature) && strlen($signature) > 2048, 413);

        try {
            $event = $adapter->verifyAndNormalize($rawBody, $signature);
        } catch (InvalidArgumentException) {
            abort(400, 'The billing webhook event is invalid.');
        }
        abort_unless(hash_equals($provider, $event->providerId), 400);
        $receipt = $inbox->record($event);

        return response()->json($receipt, 202);
    }
}
