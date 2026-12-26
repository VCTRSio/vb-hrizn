<?php

declare(strict_types=1);

/**
 * Versions before 1.2.2 set up every endpoint with core's default verifier, which rejects
 * what HRIZN sends. Updating must repair those rows in every tenant, without touching the
 * URL (slug) or the secret, which only HRIZN and the endpoint hold.
 */

use App\Models\WebhookEndpoint;
use App\Support\Rls\TenantGuc;
use App\Support\Webhook\WebhookVerifierRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/hz_bootstrap.php';

const HZ_REPAIR_MIGRATION = '/database/migrations/2026_12_26_000001_use_hrizn_signing_scheme_on_webhook_endpoints.php';

function hzPostSigned($test, WebhookEndpoint $ep, string $raw, array $headers = [])
{
    return $test->call('POST', "/api/webhooks/inbound/{$ep->slug}", [], [], [], $headers + [
        'HTTP_X-Webhook-Signature' => 'sha256='.hash_hmac('sha256', $raw, $ep->secrets['signing_secret']),
        'CONTENT_TYPE' => 'application/json',
    ], $raw);
}

it('installing this version makes an existing endpoint accept HRIZN deliveries at the same URL with the same secret', function () {
    $ctx = hzBindTenant(pluginTestUser('rooftop_owner')->id);
    $ep = WebhookEndpoint::provision('rooftop', PLUGIN_TEST_TENANT, 'vb-hrizn'); // as 1.2.1 did
    $raw = json_encode(['id' => 'evt_1', 'type' => 'content.completed', 'data' => ['article_id' => 'a']]);
    hzPostSigned($this, $ep, $raw)->assertStatus(400);

    hzInstallSignedAndBoot($ctx);

    hzPostSigned($this, $ep, $raw)->assertStatus(202); // $ep still holds the original slug + secret
});

it('repairs every tenant under FORCE RLS, changes only the scheme, and leaves other plugins and the bypass alone', function () {
    // Committed on an unwrapped owner connection, so the separate app_user session sees the rows
    // (see HriznRlsIsolationTest for why).
    config(['database.connections.pgsql_ddl' => config('database.connections.pgsql')]);
    $owner = DB::connection('pgsql_ddl');
    $row = fn (string $routingKey): array => [
        'id' => (string) Str::uuid(), 'tenant_type' => 'rooftop', 'tenant_id' => (string) Str::uuid(),
        'slug' => bin2hex(random_bytes(16)), 'verifier' => 'hmac-sha256', 'signature_header' => 'X-Webhook-Signature',
        'timestamp_header' => 'X-Webhook-Timestamp', 'delivery_id_header' => 'X-Webhook-Delivery',
        'secrets' => json_encode(['signing_secret' => 'ciphertext-'.Str::random(8)]), 'tolerance_seconds' => 300,
        'routing_key' => $routingKey, 'status' => 'active',
    ];
    $rows = [$row('vb-hrizn'), $row('vb-hrizn'), $row('some-other-plugin')];
    $ids = array_column($rows, 'id');
    $priorDefault = config('database.default');

    try {
        $owner->table('webhook_endpoints')->insert($rows);
        $read = fn (): array => $owner->table('webhook_endpoints')->whereIn('id', $ids)->get()->keyBy('id')
            ->map(fn (object $r): array => (array) $r)->all();
        $before = $read();

        // app_user is subject to RLS, like an owner role that is not a superuser: with no
        // tenant bound, a plain UPDATE here would match zero rows and say nothing.
        config(['database.default' => 'pgsql_app']);
        DB::purge('pgsql_app');
        TenantGuc::clear();
        $visible = DB::transaction(function () use ($ids): int {
            if (is_file(hzSrc().HZ_REPAIR_MIGRATION)) {
                (require hzSrc().HZ_REPAIR_MIGRATION)->up();
            }

            // Same transaction, as when an update applies a batch: the bypass must be off again.
            return DB::table('webhook_endpoints')->whereIn('id', $ids)->count();
        });
        config(['database.default' => $priorDefault]);

        $scheme = ['verifier' => 'hmac-sha256-body', 'timestamp_header' => null, 'delivery_id_header' => null];
        $after = $read();
        foreach ([0, 1] as $i) {
            $got = $after[$ids[$i]];
            expect($got['updated_at'])->not->toBeNull();
            unset($got['updated_at']);
            $want = array_merge($before[$ids[$i]], $scheme);
            unset($want['updated_at']);
            expect($got)->toBe($want);
        }
        expect($after[$ids[2]])->toBe($before[$ids[2]])
            ->and($visible)->toBe(0);
    } finally {
        config(['database.default' => $priorDefault]);
        $owner->table('webhook_endpoints')->whereIn('id', $ids)->delete();
        DB::purge('pgsql_app');
        DB::purge('pgsql_ddl');
    }
});

it('refuses to run on a VCTRbase without the body-only verifier, changing nothing', function () {
    $ep = WebhookEndpoint::provision('rooftop', PLUGIN_TEST_TENANT, 'vb-hrizn');
    app()->instance(WebhookVerifierRegistry::class, new WebhookVerifierRegistry);

    expect(fn () => (require hzSrc().HZ_REPAIR_MIGRATION)->up())
        ->toThrow(RuntimeException::class, 'HRIZN needs VCTRbase 1.2.0 or later');
    expect($ep->refresh()->verifier)->toBe('hmac-sha256');
});

it('a captured delivery cannot be replayed under a made-up delivery id or timestamp', function () {
    $ctx = hzBindTenant(pluginTestUser('rooftop_owner')->id);
    $ep = WebhookEndpoint::provision('rooftop', PLUGIN_TEST_TENANT, 'vb-hrizn');
    hzInstallSignedAndBoot($ctx);
    $raw = json_encode(['id' => 'evt_2', 'type' => 'content.completed', 'data' => ['article_id' => 'a']]);

    hzPostSigned($this, $ep, $raw)->assertStatus(202);
    hzPostSigned($this, $ep, $raw, [
        'HTTP_X-Webhook-Delivery' => 'forged', 'HTTP_X-Webhook-Timestamp' => (string) time(),
    ])->assertStatus(202); // acknowledged as a duplicate

    expect(DB::table('webhook_deliveries')->where('endpoint_id', $ep->id)->count())->toBe(1);
});
