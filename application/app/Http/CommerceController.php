<?php

declare(strict_types=1);

namespace App\Http;

use App\Finance\Settlement;
use App\Identity\GuestSecret;
use App\Integrity\Keys;
use App\Inventory\Inventory;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\Checkout;
use App\Orders\DeliveryRates;
use App\Orders\GuestAccess;
use App\Orders\Insights;
use App\Orders\Lifecycle;
use App\Orders\OrderPolicy;
use App\Orders\PendingOrders;
use App\Orders\Requote;
use App\Orders\StudioRead;
use App\Orders\StudioSettings;
use App\Orders\Zone;
use App\Pricing\Offers;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CommerceController
{
    private function key(mixed $value): string
    {
        abort_unless(is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value), 422);

        return hex2bin($value);
    }

    public function handle(Request $request, Lifecycle $workflow, string $task): JsonResponse|Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $owner = Channel::instagram($user, $request->session()->get('epoch'));
        $input = $request->json('data');
        abort_unless(is_array($input), 422);
        try {
            if ($task === 'read') {
                return response()->json(DB::transaction(function () use ($owner, $input) {
                    $owner->authorize();

                    return (new StudioRead)->page($input);
                }, 3));
            }
            if ($task === 'export') {
                // Aggregate figures only: no contacts, proofs or guest links.
                $report = DB::transaction(function () use ($owner, $input) {
                    $owner->authorize();

                    return Insights::report($input);
                }, 3);

                return response(Insights::csv($report), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="inverno-insights-'.$report['from'].'-'.$report['to'].'.csv"',
                    'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
            }
            if ($task === 'alert') {
                DB::transaction(function () use ($owner, $input) {
                    $owner->authorize();
                    StudioRead::markRead($input['alert'] ?? null, $input['fingerprint'] ?? null);
                }, 3);

                return response()->json(['read' => true]);
            }
            if ($task === 'offer' || $task === 'sample' || $task === 'compatibility') {
                abort_unless(app()->environment('testing') && DB::connection()->getDatabaseName() === 'inverno_testing'
                    && config('database.connections.mariadb.host') === 'sql', 403);
                if ($task === 'sample') {
                    return response()->json(Offers::preview($owner, $input));
                }
                if ($task === 'compatibility') {
                    abort_unless(Offers::advancedEnabled(), 403, 'Advanced promotions unavailable');
                    abort_unless(is_array($input['pairs'] ?? null), 422, 'Compatibility pairs must be a list.');

                    return response()->json(Offers::setCompatibility($owner, $this->key($request->json('key')), $input['pairs']));
                }

                return response()->json(Offers::advancedEnabled()
                    ? Offers::changeAdvanced($owner, $this->key($request->json('key')), $input)
                    : Offers::change($owner, $this->key($request->json('key')), $input));
            }
            if ($task === 'preview') {
                return response()->json($workflow->preview($owner, $input));
            }
            if (in_array($task, ['batch', 'check'], true)) {
                $rows = $input['rows'] ?? null;
                $action = $input['action'] ?? null;
                abort_unless(is_array($rows) && is_string($action) && count($rows) <= 20, 422);
                foreach ($rows as $i => $row) {
                    abort_unless(is_array($row), 422);
                    $rows[$i]['key'] = $this->key($row['key'] ?? null);
                }

                return response()->json(['rows' => $workflow->batch($owner, $action, $rows, $task === 'check')]);
            }
            $key = $this->key($request->json('key'));
            if ($task === 'rates') {
                return response()->json(['version' => DeliveryRates::change($owner, $key, $input)]);
            }
            if ($task === 'policy') {
                return response()->json(['version' => OrderPolicy::change($owner, $key, $input)]);
            }
            if ($task === 'settings') {
                return response()->json(['settings' => StudioSettings::change($owner, $key, $input)]);
            }
            if ($task === 'settle') {
                return response()->json(Settlement::record($owner, $key, $input));
            }
            if ($task === 'change') {
                if (($input['action'] ?? null) === 'confirm') {
                    abort_unless(($input['agreed'] ?? null) === true, 422);
                    unset($input['agreed']);
                }

                return response()->json($workflow->perform($owner, $key, $input));
            }
            if ($task === 'count') {
                abort_if(array_key_exists('pool', $input), 422);
                if (($input['action'] ?? null) === 'initialize') {
                    abort_unless(is_int($input['sku'] ?? null), 422);
                    // Identity only. The owner must separately attest physical independence.
                    $input['pool'] = hash_hmac('sha256', 'stock:'.$input['sku'], config('app.key'));
                }

                return response()->json(['balance' => (new Inventory)->record($user, $owner->ownerEpoch(), $key, $input)]);
            }
            $copy = Checkout::key() ?? abort(503);
            $zone = $request->json('zone');
            abort_unless(is_string($zone) && Zone::tryFrom($zone), 422);
            $orders = new PendingOrders($copy);
            if ($task === 'quote') {
                abort_unless(is_array($input['items'] ?? null) && is_array($input['contact'] ?? null), 422);
                PendingOrders::contact($input['contact']);
                if (array_key_exists('override', $input)) {
                    abort_unless(Offers::overrideEnabled(), 403, 'Promotional overrides unavailable');
                }

                return response()->json($orders->studioQuote(
                    $owner,
                    $input['items'],
                    Zone::from($zone),
                    $input['coupon'] ?? '',
                    array_key_exists('override', $input) ? $input['override'] : null,
                ));
            }
            $bytes = json_encode($input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            abort_unless(in_array($task, ['direct', 'pending'], true), 404);
            $reference = $orders->studio($owner, $key, $bytes, Zone::from($zone), $task === 'direct');

            return response()->json(['id' => DB::table('orders')->where('reference', $reference)->value('id')]);
        } catch (Requote $e) {
            $body = ['reason' => 'Review changed terms'];
            if (Offers::overrideEnabled()) {
                $body['quote'] = $e->current->studioPayload(null);
            }

            return response()->json($body, 409);
        } catch (DomainException) {
            return response()->json(['reason' => 'Retry key conflict'], 409);
        } catch (HttpException $e) {
            if (! in_array($e->getStatusCode(), [409, 422], true)) {
                throw $e;
            }

            return response()->json(['reason' => $e->getMessage()], $e->getStatusCode());
        }
    }

    // Requires a passkey assertion within five minutes (OwnerOnly:fresh).
    public function business(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $owner = Channel::instagram($user, $request->session()->get('epoch'));
        $input = $request->json('data');
        abort_unless(is_array($input), 422);
        $csv = DB::transaction(function () use ($owner, $input) {
            $owner->authorize();

            return Insights::business($input);
        }, 3);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="inverno-business-export.csv"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function link(Request $request): JsonResponse
    {
        $input = $request->json('data');
        abort_unless(is_array($input) && is_string($input['action'] ?? null) && is_string($input['reference'] ?? null)
            && is_int($input['epoch'] ?? null) && is_int($input['revision'] ?? null) && is_bool($input['verified'] ?? null), 422);
        $service = new GuestAccess(new GuestSecret(Checkout::key() ?? abort(503), Keys::guestPrevious()));
        try {
            $code = $service->manage($request, $this->key($request->json('key')), $input['reference'], $input['epoch'],
                $input['action'], $input['verified'], $input['revision']);
        } catch (DomainException) {
            abort(409);
        }

        return response()->json(['link' => $code === null ? null : config('app.url').'/order#'.$code]);
    }
}
