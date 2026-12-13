<?php

namespace App\Http;

use App\Identity\Ceremony;
use App\Identity\OwnerAccess;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Symfony\Component\HttpFoundation\Response;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

final class AccessController
{
    public function options(Ceremony $ceremony): JsonResponse
    {
        return response()->json($ceremony->start((new GenerateVerificationOptions)()));
    }

    public function login(Request $request, Ceremony $ceremony): Response
    {
        try {
            [$credential, $options] = $ceremony->consume(PublicKeyCredentialRequestOptions::class);
            [$user, $keyId] = DB::transaction(function () use ($credential, $options): array {
                $query = User::query();
                $query->lockForUpdate();
                $user = $query->findOrFail(1);
                $key = (new VerifyPasskey)($credential, $options, $user);
                OwnerAccess::record('assertion-verified', (int) $key->getKey());

                return [$user, $key->getKey()];
            });
        } catch (\Throwable $error) {
            report($error);
            abort(403);
        }

        $session = $request->session();
        $session->invalidate();
        Auth::login($user, false);
        $session->regenerateToken();
        $now = now()->timestamp;
        $session->put([
            'issued' => $now, 'active' => $now, 'verified' => $now,
            'epoch' => $user->getAttribute('epoch'), 'credential' => $keyId,
        ]);

        return response()->noContent();
    }

    public function backupOptions(Request $request, Ceremony $ceremony): JsonResponse
    {
        return response()->json($ceremony->start((new GenerateRegistrationOptions)($request->user())));
    }

    public function backup(Request $request, Ceremony $ceremony, OwnerAccess $access): Response
    {
        try {
            [$credential, $options] = $ceremony->consume(PublicKeyCredentialCreationOptions::class);
            DB::transaction(function () use ($request, $access, $credential, $options): void {
                $owner = $access->lockOwner($request->session()->get('epoch'));
                $key = (new StorePasskey)($owner, 'Backup', $credential, $options);
                OwnerAccess::record('backup-added', (int) $key->getKey());
            });
        } catch (\Throwable $error) {
            report($error);
            abort(403);
        }
        $request->session()->regenerate(true);

        return response()->noContent();
    }

    public function recover(Request $request, OwnerAccess $access): Response
    {
        $session = $request->session();
        $access->revokeOthers($session->get('epoch'), $session->get('credential'));

        return $this->logout($request);
    }

    public function logout(Request $request): Response
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
