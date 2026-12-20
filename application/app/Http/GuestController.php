<?php

declare(strict_types=1);

namespace App\Http;

use App\Catalogue\Shop;
use App\Catalogue\Site;
use App\Identity\GuestSecret;
use App\Integrity\Keys;
use App\Integrity\Operation;
use App\Orders\Checkout;
use App\Orders\GuestAccess;
use App\Orders\PendingOrders;
use App\Orders\Quote;
use App\Orders\Requote;
use App\Pricing\Agreement;
use App\Pricing\Offers;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GuestController
{
    /** @param array<string,mixed> $data */
    private function page(Request $request, string $screen, array $data = [], int $status = 200): Response
    {
        return response()->view('guest', $data + ['instagram' => Site::read()['instagram'], 'screen' => $screen, 'csrf' => $request->attributes->get('csrf'),
            'assets' => app(Storefront::class)->assets()], $status);
    }

    public function bag(Shop $shop, Request $request): JsonResponse
    {
        $pieces = [];
        foreach ($shop->pieces() as $piece) {
            $photos = [];
            foreach ($piece['gallery'] as $photo) {
                $photos[$photo['colour'] ?? ''] ??= $photo['base'].'320.webp';
            }
            $variants = [];
            foreach ($piece['variants'] as $variant) {
                $variants[] = [
                    'sku' => $variant['id'], 'colour' => $variant['colour'] ?? '', 'size' => $variant['size'] ?? '',
                    'status' => $variant['status'],
                    'photo' => $photos[$variant['colour'] ?? ''] ?? $photos[''] ?? null,
                ];
            }
            $pieces[] = ['name' => $piece['name'], 'url' => $piece['url'], 'price' => $piece['price'], 'variants' => $variants];
        }
        $policy = DB::table('order_policy')->where('id', 1)->first(['inside', 'outside']);

        return response()->json(['pieces' => $pieces, 'csrf' => $request->attributes->get('csrf'), 'open' => Checkout::open(),
            'fees' => [$policy->inside ?? 8000, $policy->outside ?? 12000]]);
    }

    private function committed(Request $request): bool
    {
        $id = Operation::identity($request->attributes->get('channel')->actor(), 'order.pending', $request->attributes->get('operation'));

        return DB::table('operations')->where('id', $id)->whereNotNull('result')->exists();
    }

    public function checkout(Request $request): Response
    {
        // No new attempt on reload, even if the old link has been revoked or the shop is closed.
        if ($this->committed($request)) {
            try {
                $access = new GuestAccess(new GuestSecret(Checkout::key() ?? abort(403), Keys::guestPrevious()));
                $receipt = $access->receipt($request->attributes->get('channel'), $request->attributes->get('operation')) ?? abort(403);

                return $this->page($request, 'receipt', compact('receipt'));
            } catch (DecryptException|DomainException) {
                return $this->page($request, 'withdrawn', status: 403);
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 403) {
                    throw $e;
                }

                return $this->page($request, 'withdrawn', status: 403);
            }
        }
        if ($request->routeIs('guest.receipt')) {
            return $this->page($request, 'missing', status: 404);
        }
        if ($request->attributes->get('expires') <= now()->timestamp + 300) {
            return $this->page($request, 'expiring', status: 419);
        }
        if (! Checkout::open()) {
            return $this->page($request, 'closed');
        }
        if ($request->query->has('sku')) {
            $items = [['sku' => $request->integer('sku'), 'quantity' => $request->integer('quantity')]];

            return $this->review($request, $items);
        }

        return $this->page($request, 'checkout');
    }

    public function restart(Request $request): Response
    {
        abort_unless($this->committed($request), 409);

        return ($request->isJson() ? response()->noContent() : redirect('/checkout', 303))->withCookie(GuestRequest::restart());
    }

    /** @param array<mixed> $items
     * @param array<mixed> $contact */
    private function review(Request $request, array $items, array $contact = [], string $notice = '', #[\SensitiveParameter] string $coupon = ''): Response
    {
        abort_unless(Checkout::open(), 503);
        try {
            $delivery = array_intersect_key($contact, ['district' => true, 'area' => true]);
            $quote = (new PendingOrders(Checkout::key() ?? abort(503)))->quote($request->attributes->get('channel'), $items, $delivery, $coupon);
        } catch (HttpException $e) {
            return $this->page($request, 'unavailable', status: $e->getStatusCode());
        }

        $displayPrice = Agreement::displayPrice($quote->price, studio: false);
        $priceList = is_array($displayPrice) ? $displayPrice : $displayPrice->jsonSerialize();
        $guidance = Offers::basketGuidance($quote->lines, $quote->price);
        if ($coupon !== '') {
            $notice .= in_array(true, array_column($priceList, 'coupon'), true)
                ? ' Coupon applied where it saves the most.' : ' Coupon not applied.';
        }

        return $this->page($request, 'checkout', compact('quote', 'items', 'contact', 'notice', 'priceList', 'guidance'));
    }

    /** @return array<string,mixed> */
    private function customerQuotePayload(Quote $quote): array
    {
        $displayPrice = Agreement::displayPrice($quote->price, studio: false);

        return [
            'lines' => $quote->lines,
            'terms' => $quote->terms,
            'fingerprint' => $quote->fingerprint,
            'price' => is_array($displayPrice) ? $displayPrice : $displayPrice->jsonSerialize(),
            'guidance' => Offers::basketGuidance($quote->lines, $quote->price),
        ];
    }

    public function check(Request $request): Response
    {
        abort_unless($request->isJson(), 422);
        if ($this->committed($request)) {
            return response()->json(['committed' => true], 409);
        }
        if ($request->attributes->get('expires') <= now()->timestamp + 300) {
            return response()->json(['expiring' => true], 419);
        }

        return Checkout::open() ? response()->noContent() : response()->json(['paused' => true], 503);
    }

    public function quote(Request $request): JsonResponse
    {
        if (! Checkout::open()) {
            return response()->json(['paused' => true], 503);
        }
        $items = $request->json('items');
        abort_unless($request->isJson() && is_array($items), 422);
        $delivery = $request->only(['district', 'area']);
        $quote = (new PendingOrders(Checkout::key() ?? abort(503)))->quote($request->attributes->get('channel'), $items, $delivery, $request->json('coupon') ?? '');

        return response()->json($this->customerQuotePayload($quote));
    }

    public function place(Request $request): Response
    {
        $json = $request->isJson();
        $items = [];
        if ($json) {
            $bytes = $request->getContent();
            $contact = $request->json('contact');
        } else {
            $input = $request->request->all();
            $contact = $input['contact'] ?? [];
            $items = [['sku' => $request->integer('sku'), 'quantity' => $request->integer('quantity')]];
            $bytes = json_encode(['contact' => $contact, 'items' => $items, 'fingerprint' => $input['fingerprint'] ?? '',
                'agreed' => ($input['agree'] ?? '') === 'yes'] + (isset($input['coupon']) ? ['coupon' => $input['coupon']] : []), JSON_THROW_ON_ERROR);
        }
        abort_unless(is_array($contact), 422);
        try {
            $copy = Checkout::key();
            if ($copy === null && $this->committed($request)) {
                return $this->withdrawn($request);
            }
            (new PendingOrders($copy ?? abort(503)))->submit($request->attributes->get('channel'),
                $request->attributes->get('operation'), $bytes, null, function () use ($request) {
                    // Only invoked after the operation lock, never for a committed replay.
                    abort_unless(Checkout::open(lock: true), 503, 'Checkout paused');
                    abort_if($request->attributes->get('expires') <= now()->timestamp + 300, 419, 'Proof expiring');
                });
        } catch (Requote $e) {
            return $json ? response()->json(['quote' => $this->customerQuotePayload($e->current)], 409) :
                $this->review($request, $items, $contact, 'The quotation changed. Review and agree again. If using a coupon, re-enter it for privacy.', (string) ($input['coupon'] ?? ''));
        } catch (DecryptException) {
            if ($this->committed($request)) {
                return $this->withdrawn($request);
            }
            abort(503);
        } catch (DomainException) {
            return $json ? response()->json(['conflict' => true], 409) : redirect('/receipt', 303);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 403 && $this->committed($request)) {
                return $this->withdrawn($request);
            }
            if ($e->getMessage() === 'Checkout paused') {
                return $json ? response()->json(['paused' => true], 503) : $this->page($request, 'closed', status: 503);
            }
            if ($e->getMessage() === 'Proof expiring') {
                return $json ? response()->json(['expiring' => true], 419) : $this->page($request, 'expiring', status: 419);
            }
            if ($e->getStatusCode() === 409) {
                return $json ? response()->json(['unavailable' => true], 409) : $this->page($request, 'unavailable', status: 409);
            }
            if (! $json && $e->getStatusCode() === 422) {
                return $this->review($request, $items, $contact, 'Check your delivery details and Bangladesh mobile number.');
            }
            if ($json && $e->getStatusCode() === 422) {
                return response()->json(['invalid' => true], 422);
            }
            throw $e;
        }

        return $json ? response()->noContent() : redirect('/receipt', 303);
    }

    private function withdrawn(Request $request): Response
    {
        return $request->isJson() ? response()->json(['withdrawn' => true], 403) : $this->page($request, 'withdrawn', status: 403);
    }

    public function entry(Request $request): Response
    {
        return $this->page($request, 'entry');
    }

    public function redeem(Request $request): Response
    {
        $code = $request->input('code');
        abort_unless(is_string($code) && strlen($code) <= 512, 422);
        $code = trim($code);
        $prefix = config('app.url').'/order#';
        if (str_starts_with($code, $prefix)) {
            $code = substr($code, strlen($prefix));
        }
        try {
            $grant = (new GuestAccess(new GuestSecret(Checkout::key() ?? abort(503), Keys::guestPrevious())))->redeem($code);
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 403) {
                throw $e;
            }

            return $this->page($request, 'entry', ['invalid' => true], 403);
        }
        $response = $request->isJson() ? response()->noContent() : redirect('/order/status', 303);

        return $response->withCookie(GuestRequest::cookie(GuestRequest::STATUS, $grant, 15));
    }

    public function status(Request $request): Response
    {
        try {
            $data = GuestAccess::status((string) $request->cookie(GuestRequest::STATUS));
        } catch (DecryptException) {
            return $this->page($request, 'entry', ['invalid' => true], 403);
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 403) {
                throw $e;
            }

            return $this->page($request, 'entry', ['invalid' => true], 403);
        }

        return $this->page($request, 'status', $data);
    }
}
