<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbHrizn\Http\Controllers;

use App\Audit\AuditContext;
use App\Http\Controllers\Controller;
use App\Models\WebhookEndpoint;
use App\Plugins\PluginSettings;
use App\Support\ApiResponse;
use App\Support\OutboundUrl;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Vctrs\Plugins\VbHrizn\Services\HriznClient;
use Vctrs\Plugins\VbHrizn\Support\HriznClientFactory;
use Vctrs\Plugins\VbHrizn\Support\HriznNamespace;
use Vctrs\Plugins\VbHrizn\Support\HriznPreconditionException;
use Vctrs\Plugins\VbHrizn\Support\HriznResponse;
use Vctrs\Plugins\VbHrizn\Support\HriznWebhookScheme;

class SettingsController extends Controller
{
    public function __construct(private readonly HriznClientFactory $clients) {}

    /** GET /api/v1/hrizn/settings — masked key + cached site info (core settings.get). */
    public function get(): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $ns = HriznNamespace::get($ctx->activeTenantType(), $ctx->activeTenantId());

        $apiKey = is_string($ns['apiKey'] ?? null) ? $ns['apiKey'] : null;

        return ApiResponse::success([
            'hasApiKey' => $apiKey !== null && $apiKey !== '',
            'apiKeyPreview' => $apiKey ? 'hzk_••••••••'.substr($apiKey, -4) : null,
            'webhookId' => $ns['webhookId'] ?? null,
            'webhookRegisteredAt' => $ns['webhookRegisteredAt'] ?? null,
            'siteId' => $ns['siteId'] ?? null,
            'siteName' => $ns['siteName'] ?? null,
            'siteDomain' => $ns['siteDomain'] ?? null,
        ]);
    }

    /** POST /api/v1/hrizn/settings/api-key — validate against /site, then persist (core setApiKey). */
    public function setApiKey(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'apiKey' => ['required', 'string', 'starts_with:hzk_'],
        ]);
        $ctx = app(TenantContext::class);

        return HriznResponse::guard(function () use ($validated, $ctx) {
            $client = new HriznClient($validated['apiKey']);
            $site = $client->getSite();

            DB::transaction(function () use ($validated, $site, $ctx) {
                HriznNamespace::patch($ctx->activeTenantType(), $ctx->activeTenantId(), [
                    'apiKey' => $validated['apiKey'],
                    'siteId' => $site['id'] ?? null,
                    'siteName' => $site['name'] ?? null,
                    'siteDomain' => $site['domain'] ?? null,
                ]);
                AuditContext::tag('hrizn.settings.setApiKey');
            });

            return ApiResponse::success([
                'success' => true,
                'siteName' => $site['name'] ?? null,
                'siteDomain' => $site['domain'] ?? null,
                'city' => $site['city'] ?? null,
                'state' => $site['state'] ?? null,
            ]);
        });
    }

    /** DELETE /api/v1/hrizn/settings/api-key — wipe the secret blob (core removeApiKey). */
    public function removeApiKey(): JsonResponse
    {
        $ctx = app(TenantContext::class);
        DB::transaction(function () use ($ctx) {
            HriznNamespace::clear($ctx->activeTenantType(), $ctx->activeTenantId());
            WebhookEndpoint::query()->where('routing_key', 'vb-hrizn')->update(['status' => 'inactive']);
            AuditContext::tag('hrizn.settings.removeApiKey');
        });

        return ApiResponse::success(['success' => true]);
    }

    /** GET /api/v1/hrizn/settings/site — live /site fetch (core getSiteInfo). */
    public function getSiteInfo(): JsonResponse
    {
        $ctx = app(TenantContext::class);

        return HriznResponse::guard(fn () => ApiResponse::success(
            $this->clients->for($ctx->activeTenantType(), $ctx->activeTenantId())->getSite()
        ));
    }

    /** POST /api/v1/hrizn/settings/webhook — register the inbound webhook (core registerWebhook). */
    public function registerWebhook(Request $request): JsonResponse
    {
        $request->validate(['callbackUrl' => ['sometimes', 'string', 'url']]);
        $ctx = app(TenantContext::class);
        $tt = $ctx->activeTenantType();
        $tid = $ctx->activeTenantId();

        // Optional origin override (reverse-proxy/tunnel): scheme+host[:port] only —
        // the path + slug always come from core's inbound route so routing can't break.
        $settings = app(PluginSettings::class)->resolve('vb-hrizn');
        $settingUrl = is_string($settings['webhookCallbackUrl'] ?? null) && $settings['webhookCallbackUrl'] !== ''
            ? $settings['webhookCallbackUrl'] : ($request->input('callbackUrl') ?: null);

        return HriznResponse::guard(function () use ($tt, $tid, $settingUrl) {
            // Checked first, so a refused address leaves no endpoint behind.
            $origin = $this->callbackOrigin($settingUrl);

            // Fetch-or-provision this tenant's inbound endpoint (one, keyed by routing_key).
            $endpoint = WebhookEndpoint::query()->where('routing_key', 'vb-hrizn')->where('status', 'active')->first()
                ?? WebhookEndpoint::provision($tt, $tid, 'vb-hrizn', HriznWebhookScheme::ENDPOINT);

            $callbackUrl = $origin.route('webhooks.inbound', ['slug' => $endpoint->slug], absolute: false);

            $client = $this->clients->for($tt, $tid);
            $ns = HriznNamespace::get($tt, $tid);

            // Replace an existing SaaS webhook (best-effort).
            if (is_string($ns['webhookId'] ?? null) && $ns['webhookId'] !== '') {
                try {
                    $client->deleteWebhook($ns['webhookId']);
                } catch (\Throwable) {
                    // ignore — registering a fresh one supersedes it
                }
            }

            $webhook = $client->createWebhook([
                'url' => $callbackUrl,
                'events' => [
                    'ideacloud.completed', 'ideacloud.failed', 'content.progress',
                    'content.completed', 'content.failed', 'compliance.completed', 'content_tools.completed',
                ],
            ]);

            // The SaaS owns the signing secret — persist it ONTO the endpoint (encrypted
            // by the cast), NOT in the plugin namespace. Keep webhookId for delete/test. The
            // scheme is written too, so a reused endpoint from an older version is corrected.
            $endpoint->update([
                ...HriznWebhookScheme::ENDPOINT,
                'secrets' => ['signing_secret' => (string) ($webhook['secret'] ?? '')],
            ]);
            HriznNamespace::patch($tt, $tid, [
                'webhookId' => $webhook['id'] ?? null,
                'webhookRegisteredAt' => now()->toIso8601String(),
            ]);

            return ApiResponse::success(['success' => true, 'webhookId' => $webhook['id'] ?? null]);
        });
    }

    /**
     * The scheme://host[:port] HRIZN will call: the override when it has one, else the site address.
     *
     * @throws HriznPreconditionException when it is not a public https address
     */
    private function callbackOrigin(?string $override): string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $u = $override !== null ? parse_url($override) : false;
        if (isset($u['scheme'], $u['host'])) {
            $origin = $u['scheme'].'://'.$u['host'].(isset($u['port']) ? ':'.$u['port'] : '');
        }

        try {
            return OutboundUrl::assertSafe($origin);
        } catch (InvalidArgumentException) {
            throw new HriznPreconditionException('HRIZN can only send webhooks to a public https address. Set "Webhook Callback URL" in the HRIZN settings to one, or correct the site address.');
        }
    }

    /** POST /api/v1/hrizn/settings/webhook/test — trigger a test delivery (core testWebhook). */
    public function testWebhook(): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $ns = HriznNamespace::get($ctx->activeTenantType(), $ctx->activeTenantId());
        if (! is_string($ns['webhookId'] ?? null) || $ns['webhookId'] === '') {
            return ApiResponse::error('No webhook registered.', 412);
        }

        return HriznResponse::guard(function () use ($ctx, $ns) {
            $result = $this->clients->for($ctx->activeTenantType(), $ctx->activeTenantId())->testWebhook($ns['webhookId']);

            $status = $result['response_status'] ?? null;
            if (($result['delivered'] ?? false) !== true) {
                return ApiResponse::error('HRIZN could not deliver the test event: this site '
                    .($status !== null ? "answered {$status}." : 'did not answer.'), 502);
            }

            return ApiResponse::success(['http_status' => $status, 'success' => true]);
        });
    }
}
