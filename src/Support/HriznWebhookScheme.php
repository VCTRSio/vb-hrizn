<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbHrizn\Support;

/**
 * How HRIZN signs its webhooks, as core WebhookEndpoint attributes.
 *
 * Source: https://api-docs.hrizn.io/webhooks ("Verifying Signatures"):
 * `X-Webhook-Signature: sha256=<hex HMAC-SHA256 of the raw request body>`. HRIZN documents
 * no timestamp or delivery-id header, so core's default verifier (`hmac-sha256`, which signs
 * "{timestamp}.{deliveryId}.{body}") rejects every delivery.
 *
 * Both header names stay null on purpose. They would be unsigned here, and core dedupes on the
 * delivery-id header when one is named, so a captured request could be replayed under a made-up
 * id. With null, core dedupes on a hash of the body, which is signed and carries HRIZN's own
 * event `id` and `timestamp`: every event is distinct and a replay is always a duplicate.
 *
 * The repair migration repeats these values as literals: an update runs migrations while the
 * previous version's classes are still the ones loaded.
 */
final class HriznWebhookScheme
{
    /** @var array<string, string|null> */
    public const ENDPOINT = [
        'verifier' => 'hmac-sha256-body',
        'signature_header' => 'X-Webhook-Signature',
        'timestamp_header' => null,
        'delivery_id_header' => null,
    ];
}
