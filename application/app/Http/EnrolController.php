<?php

namespace App\Http;

use App\Identity\Ceremony;
use App\Identity\FirstOwner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Webauthn\PublicKeyCredentialCreationOptions;

final class EnrolController
{
    public function options(Request $request, Ceremony $ceremony, FirstOwner $first): JsonResponse
    {
        $grant = $request->json('grant');
        abort_unless(is_string($grant) && strlen($grant) === 43, 400);
        $session = $request->session();
        $session->migrate(true);

        return response()->json($ceremony->start($first->claim($grant, $session->getId())));
    }

    public function finish(Request $request, Ceremony $ceremony, FirstOwner $first): Response
    {
        [$credential, $options] = $ceremony->consume(PublicKeyCredentialCreationOptions::class);
        $first->bootstrap($request->session()->getId(), $credential, $options);
        $request->session()->invalidate();

        return response()->noContent();
    }
}
