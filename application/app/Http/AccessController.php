<?php

namespace App\Http;

use App\Identity\Ceremony;
use App\Identity\OwnerAccess;
use App\Models\User;
use App\Operations\Pause;
use App\Operations\SecurityTally;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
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
        // A copy whose restore stopped part way never signs anyone in.
        abort_if(Pause::unfinished(), 503, 'Restore did not finish');
        try {
            [$user, $keyId] = $this->verify($ceremony);
        } catch (HttpException $e) {
            // Counted after the transaction has rolled back, without any request detail.
            SecurityTally::record('sign-in-failed');
            throw $e;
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

        return response()->noContent()->header('X-CSRF-TOKEN', $session->token());
    }

    /** @return array{User,mixed} */
    private function verify(Ceremony $ceremony): array
    {
        [$credential, $options] = $ceremony->consume(PublicKeyCredentialRequestOptions::class);

        return DB::transaction(function () use ($credential, $options): array {
            $query = User::query();
            $query->lockForUpdate();
            $user = $query->find(1);
            abort_unless($user instanceof User, 403);
            try {
                $key = (new VerifyPasskey)($credential, $options, $user);
            } catch (InvalidPasskeyException) {
                abort(403);
            }
            OwnerAccess::record('assertion-verified', (int) $key->getKey());

            return [$user, $key->getKey()];
        });
    }

    public function backupOptions(Request $request, Ceremony $ceremony): JsonResponse
    {
        return response()->json($ceremony->start((new GenerateRegistrationOptions)($request->user())));
    }

    public function backup(Request $request, Ceremony $ceremony, OwnerAccess $access): Response
    {
        [$credential, $options] = $ceremony->consume(PublicKeyCredentialCreationOptions::class);
        DB::transaction(function () use ($request, $access, $credential, $options): void {
            $owner = $access->lockOwner($request->session()->get('epoch'));
            $access->register($owner, 'Backup', $credential, $options);
        });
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
