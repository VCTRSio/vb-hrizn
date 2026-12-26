<?php

declare(strict_types=1);

use App\Support\Webhook\WebhookVerifierRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Repair the webhook endpoints that versions before 1.2.2 set up with core's default verifier,
 * which rejects every HRIZN delivery (400). HRIZN signs the raw body only; see
 * src/Support/HriznWebhookScheme.php. Its values are repeated here as literals because an update
 * runs this file while the previous version's classes are still the ones loaded.
 *
 * Only this plugin's rows, and only the scheme columns: each tenant keeps its URL (slug) and its
 * signing secret, so nothing has to be registered again with HRIZN.
 *
 * webhook_endpoints is FORCE RLS and no tenant is bound here, so an owner role that is not a
 * superuser would update zero rows without an error. The policy's own bypass setting is switched
 * on for this one statement, local to the transaction, and off again right after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The manifest cannot say this: every host release reports itself as 1.0.0 to `engines`.
        // Older hosts verify the raw body under the default name, so 1.2.1 works there; stop the
        // update rather than break it.
        if (! app(WebhookVerifierRegistry::class)->has('hmac-sha256-body')) {
            throw new RuntimeException('HRIZN needs VCTRbase 1.2.0 or later. Update VCTRbase first, then HRIZN.');
        }

        DB::transaction(function (): void {
            DB::statement("select set_config('app.bypass_rls', '1', true)");

            DB::table('webhook_endpoints')->where('routing_key', 'vb-hrizn')->update([
                'verifier' => 'hmac-sha256-body',
                'signature_header' => 'X-Webhook-Signature',
                'timestamp_header' => null,
                'delivery_id_header' => null,
                'updated_at' => now(),
            ]);

            DB::statement("select set_config('app.bypass_rls', '', true)");
        });
    }

    public function down(): void
    {
        // Nothing to restore: the previous values never worked.
    }
};
