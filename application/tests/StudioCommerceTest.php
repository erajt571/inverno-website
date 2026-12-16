<?php

declare(strict_types=1);

namespace Tests;

use App\Orders\Lifecycle;
use App\Orders\Zone;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final class StudioCommerceTest extends OrderTestCase
{
    public function refreshApplication(): void
    {
        parent::refreshApplication();
        if (isset($this->copy)) {
            config(['commerce.key' => 'base64:'.base64_encode($this->copy)]);
        }
    }

    /** @param array<string,mixed> $data
     * @return TestResponse<Response> */
    private function desk(string $task, array $data, ?string $key = null): TestResponse
    {
        $key ??= bin2hex(random_bytes(32));

        return $this->visit('/desk/'.$task, json_encode(compact('data', 'key') + ['zone' => 'inside'], JSON_THROW_ON_ERROR));
    }

    public function test_offer_preview_signed_publication_and_epoch_replay(): void
    {
        $this->visit('/offers')->assertUnauthorized();
        $this->loginWith($this->device);
        $draft = $this->desk('offer', ['action' => 'draft', 'rule' => ['type' => 'percent', 'value' => 1500, 'name' => 'Fixture',
            'coupon' => 'SYNTHETIC-15', 'products' => [$this->product]]])->assertOk()->json();
        $input = ['items' => $this->items, 'zone' => 'inside'] + $draft;
        $review = $this->desk('sample', $input)->assertOk()->assertJsonPath('sample.0.total', 109100)->assertDontSee('SYNTHETIC-15');
        $publish = ['action' => 'publish', 'reviewed' => true, 'fingerprint' => $review->json('fingerprint')] + $input;
        $this->desk('offer', ['zone' => 'outside'] + $publish)->assertConflict();
        $key = bin2hex(random_bytes(32));
        $this->desk('offer', $publish, $key)->assertOk()->assertJsonPath('version', 2);
        $this->desk('offer', $publish, $key)->assertOk()->assertJsonPath('version', 2);
        $this->desk('read', ['screen' => 'offers'])->assertJsonPath('offers.0.coupon', true)->assertDontSee('SYNTHETIC-15');
        $this->desk('quote', ['items' => $this->items, 'coupon' => 'synthetic-15', 'contact' => json_decode($this->body(
            $this->orders->quote($this->web, $this->items)), true, flags: JSON_THROW_ON_ERROR)['contact']])
            ->assertOk()->assertJsonPath('terms.total_max', 109100)->assertDontSee('synthetic-15');
        DB::table('users')->where('id', 1)->increment('epoch');
        $this->desk('offer', $publish, $key)->assertUnauthorized();
    }

    public function test_p4f_insights_settings_alerts_and_export_are_owner_only(): void
    {
        $this->visit('/insights')->assertUnauthorized();
        $this->desk('export', ['period' => '7d'])->assertStatus(419); // no session, no CSRF token
        $this->loginWith($this->device);
        $this->visit('/insights')->assertOk();
        $this->visit('/settings')->assertOk();
        $this->desk('read', ['screen' => 'insights', 'period' => '7d'])->assertOk()->assertJsonStructure(['insights' => ['sales', 'cash', 'ranking', 'cohort']]);
        $this->desk('read', ['screen' => 'insights', 'period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-01'])->assertStatus(422);
        $csv = $this->desk('export', ['period' => '30d', 'source' => 'website'])->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        self::assertTrue($csv->headers->hasCacheControlDirective('no-store') && $csv->headers->hasCacheControlDirective('private'));
        self::assertStringStartsWith('attachment; filename="inverno-insights-', (string) $csv->headers->get('Content-Disposition'));
        $settings = $this->desk('read', ['screen' => 'settings'])->assertOk()->json('settings');
        $change = ['version' => $settings['version'], 'pending_hours' => 24, 'confirmed_hours' => 48, 'low_stock' => 2];
        $key = bin2hex(random_bytes(32));
        $this->desk('settings', $change, $key)->assertOk()->assertJsonPath('settings.version', $settings['version'] + 1);
        $this->desk('settings', $change, $key)->assertOk()->assertJsonPath('settings.version', $settings['version'] + 1);
        $this->desk('settings', $change)->assertConflict();
        $this->desk('alert', ['alert' => 'pending', 'fingerprint' => 'x'])->assertStatus(422);
        $this->desk('alert', ['alert' => 'pending', 'fingerprint' => str_repeat('a', 64)])->assertConflict();
        $rates = ['version' => 1, 'inside' => 9000, 'outside' => 12500];
        $this->desk('rates', $rates, $key)->assertOk()->assertJsonPath('version', 2);
        $this->desk('rates', $rates, $key)->assertOk()->assertJsonPath('version', 2);
        $this->desk('rates', $rates)->assertConflict();
        $this->desk('read', ['screen' => 'settings'])->assertJsonPath('rates.inside', 9000);
        $business = $this->desk('business', ['period' => '30d'])->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        self::assertTrue($business->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('"order_id","Stable internal order ID"', (string) $business->getContent());
        foreach (DB::table('orders')->pluck('reference') as $reference) {
            self::assertStringNotContainsString($reference, (string) $business->getContent());
        }
        $this->travel(301)->seconds();
        $this->desk('business', ['period' => '30d'])->assertForbidden();
        $this->desk('read', ['screen' => 'insights'])->assertOk()->assertJsonPath('insights.views.enabled', false);
        DB::table('users')->where('id', 1)->increment('epoch');
        $this->desk('rates', $rates, $key)->assertUnauthorized();
        $this->desk('settings', ['version' => $settings['version'] + 1] + $change)->assertStatus(419);
    }

    public function test_private_lookup_confirmation_shortage_and_stale_owner(): void
    {
        $body = $this->body($this->orders->quote($this->web, $this->items, Zone::Inside));
        $receipt = $this->orders->submit($this->web, random_bytes(32), $body, Zone::Inside);
        $ref = $receipt->reference;
        $id = DB::table('orders')->where('reference', $ref)->value('id');
        $this->visit('/orders')->assertUnauthorized();
        $this->loginWith($this->device);
        $this->visit('/desk/read', '{}', 'https://shop.inverno.test')->assertForbidden();
        $saved = $this->csrf;
        $this->csrf = 'wrong';
        $this->desk('read', ['screen' => 'home'])->assertStatus(419);
        $this->csrf = $saved;
        $this->visit('/order/'.$id)->assertOk()->assertDontSee('Fixture Guest');
        foreach (['fixture guest', 'Guest', '01700-000 000', '+8801700000000', $ref, '#'.substr($ref, 0, 8)] as $search) {
            $this->desk('read', ['screen' => 'orders', 'source' => 'website', 'state' => 'pending', 'search' => $search])
                ->assertOk()->assertJsonPath('rows.0.reference', $ref)->assertDontSee('Test Lane')->assertDontSee('1700000000');
        }
        $this->desk('read', ['screen' => 'order', 'id' => $id])->assertOk()->assertJsonPath('order.contact.phone', '+8801700000000')
            ->assertDontSee($receipt->privateToken())->assertDontSee('verifier');
        $key = bin2hex(random_bytes(32));
        $data = ['action' => 'confirm', 'reference' => $ref, 'revision' => 1, 'version' => 1];
        $this->desk('change', $data)->assertStatus(422);
        $data['agreed'] = true;
        $this->desk('change', $data, $key)->assertOk();
        $this->desk('change', $data, $key)->assertOk();
        $this->desk('change', $data)->assertConflict();
        DB::table('verified_stock')->where('sku_id', $this->sku)->update(['independent' => false]);
        self::assertContains(['sku' => $this->sku, 'shortage' => null, 'reference' => $ref, 'quantity' => 1], (new Lifecycle)->shortages($this->manual));
        $this->desk('read', ['screen' => 'item', 'id' => $this->sku])->assertOk()->assertJsonPath('item.blocked', true)
            ->assertJsonPath('item.issue', true)->assertJsonPath('item.commitments.0.id', $id)->assertDontSee('pool');
        DB::table('users')->where('id', 1)->increment('epoch');
        $this->desk('change', $data, $key)->assertUnauthorized();
    }

    public function test_owner_only_payment_replay_and_refund_queue(): void
    {
        $body = $this->body($this->orders->quote($this->web, $this->items, Zone::Inside));
        $ref = $this->orders->submit($this->web, random_bytes(32), $body, Zone::Inside)->reference;
        $id = DB::table('orders')->where('reference', $ref)->value('id');
        $header = ['reference' => $ref, 'version' => 1, 'revision' => 1];
        $data = $header + ['action' => 'receipt', 'finance' => 0, 'amount' => 127001, 'verified' => true, 'method' => 'bank', 'proof' => 'TEST-BANK'];
        $key = bin2hex(random_bytes(32));
        $this->visit('/payments')->assertUnauthorized();
        $this->loginWith($this->device);
        $this->desk('change', $data, $key)->assertOk()->assertJsonPath('refund', 1)->assertDontSee('TEST-BANK');
        $this->desk('change', $data, $key)->assertOk()->assertJsonPath('entry', 2);
        $this->desk('change', $data)->assertConflict();
        $this->desk('change', ['amount' => 123] + $data, $key)->assertConflict();
        $this->desk('change', $header + ['action' => 'cancel'])->assertConflict();
        $this->desk('read', ['screen' => 'order', 'id' => $id])->assertJsonPath('order.balance.history.0.proof', 'TEST-BANK');
        self::assertNotSame('TEST-BANK', DB::table('financial_events')->where('order_id', $id)->where('entry', 2)->sole()->proof);
        $this->desk('read', ['screen' => 'payments'])->assertJsonFragment(['id' => $id, 'refund_due' => 1])
            ->assertDontSee('TEST-BANK')->assertDontSee('Fixture Guest');
        DB::table('users')->where('id', 1)->increment('epoch');
        $this->desk('change', $data, $key)->assertUnauthorized();
    }

    public function test_verified_count_and_batch_final_checks(): void
    {
        $this->loginWith($this->device);
        $sku = $this->piece(99000, null);
        $product = DB::table('skus')->find($sku)->product_id;
        $count = ['sku' => $sku, 'product' => $product, 'product_revision' => DB::table('products')->find($product)->revision, 'revision' => 0,
            'quantity' => 2, 'verified' => true, 'action' => 'initialize'];
        $this->desk('count', $count)->assertStatus(422);
        $count['independent'] = true;
        $this->desk('count', $count + ['pool' => 'owner'])->assertStatus(422);
        $this->desk('count', $count)->assertOk()->assertJsonPath('balance.available', 2)->assertDontSee('pool');
        $this->desk('count', $count)->assertConflict();
        $body = $this->body($this->orders->quote($this->manual, $this->items, Zone::Inside));
        $ref = $this->orders->createConfirmed($this->manual, random_bytes(32), $body, Zone::Inside)->reference;
        $command = ['action' => 'pack', 'reference' => $ref, 'revision' => 1, 'version' => 2, 'checked' => true];
        $row = ['key' => bin2hex(random_bytes(32)), 'command' => $command];
        $this->desk('batch', ['action' => 'pack', 'rows' => [$row, $row]])->assertJsonPath('rows.1.ok', true);
        $row['command'] = ['action' => 'dispatch', 'version' => 3] + $command;
        unset($row['command']['checked']);
        $this->desk('check', ['action' => 'dispatch', 'rows' => [$row]])->assertJsonPath('rows.0.ok', true);
        $row['command']['tracking'] = 'ID-TEST';
        $this->desk('check', ['action' => 'dispatch', 'rows' => [$row]])->assertJsonPath('rows.0.ok', false);
        $row['command']['handed_over'] = true;
        $this->desk('check', ['action' => 'dispatch', 'rows' => [$row]])->assertJsonPath('rows.0.ok', true);
        self::assertSame('packed', DB::table('orders')->where('reference', $ref)->value('status'));
    }

    public function test_manual_orders_return_only_identity_and_survive_link_revocation(): void
    {
        $this->loginWith($this->device);
        $input = json_decode($this->body($this->orders->quote($this->manual, $this->items, Zone::Inside)), true, flags: JSON_THROW_ON_ERROR);
        $this->desk('quote', ['items' => $this->items, 'contact' => $input['contact']])->assertJsonPath('fingerprint', $input['fingerprint']);
        $key = bin2hex(random_bytes(32));
        $id = $this->desk('direct', $input, $key)->assertOk()->json('id');
        $order = DB::table('orders')->find($id);
        self::assertSame('confirmed', $order->status);
        $this->desk('link', ['action' => 'revoke', 'reference' => $order->reference, 'epoch' => 1, 'revision' => 1, 'verified' => false])->assertOk();
        $this->desk('direct', $input, $key)->assertExactJson(['id' => $id]);
        $this->desk('pending', $input, $key)->assertConflict();
        $pending = $this->desk('pending', $input)->assertOk()->json('id');
        self::assertSame('pending', DB::table('orders')->find($pending)->status);
        self::assertSame(1, (int) DB::table('reservations')->where('sku_id', $this->sku)->sum('quantity'));
    }

    public function test_contact_decision_is_audited_once_under_current_epoch(): void
    {
        $this->loginWith($this->device);
        $body = $this->body($this->orders->quote($this->web, $this->items));
        $ref = $this->orders->submit($this->web, random_bytes(32), $body)->reference;
        $id = DB::table('orders')->where('reference', $ref)->value('id');
        $key = bin2hex(random_bytes(32));
        $input = ['action' => 'revoke', 'reference' => $ref, 'epoch' => 1, 'revision' => 1, 'verified' => false];
        $this->travel(301)->seconds();
        $this->desk('link', $input)->assertForbidden();
        $this->travelBack();
        $this->loginWith($this->device);
        $this->desk('link', ['action' => 'copy'] + $input)->assertForbidden();
        $this->desk('link', $input, $key)->assertOk()->assertJsonPath('link', null);
        $this->desk('link', $input, $key)->assertOk();
        $events = DB::table('link_events')->where('order_id', $id);
        self::assertSame(1, $events->count());
        self::assertSame(0, $events->value('contact_verified'));
    }
}
