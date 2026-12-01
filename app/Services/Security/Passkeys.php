<?php

namespace App\Services\Security;

use App\Models\Passkey;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkeys (WebAuthn) for newsroom sign-in, on web-auth/webauthn-lib.
 *
 * - Relying party: the site's own host (APP_URL); only that exact origin is accepted.
 * - Registration needs a resident (discoverable) key with user verification (fingerprint, face or device PIN),
 *   attestation "none" (no device make/model is collected), algorithms ES256 and RS256.
 * - Sign-in needs user verification, so a passkey on its own is two factors (the device, and the fingerprint or PIN).
 * - Challenges live in the session for five minutes and are used once.
 */
class Passkeys
{
    private const TTL = 300;

    private ?SerializerInterface $serializer = null;

    public function rpId(): string
    {
        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
    }

    public function origin(): string
    {
        $url = parse_url((string) config('app.url'));

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? 'localhost').(isset($url['port']) ? ':'.$url['port'] : '');
    }

    /** Options for navigator.credentials.create(), as JSON; the challenge is kept in the session. */
    public function creationOptions(User $user, Session $session): string
    {
        $handle = $this->handleFor($user);
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create((string) config('app.name'), $this->rpId()),
            PublicKeyCredentialUserEntity::create($user->email, $handle, $user->name),
            random_bytes(32),
            pubKeyCredParams: [PublicKeyCredentialParameters::create('public-key', -7), PublicKeyCredentialParameters::create('public-key', -257)],
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $user->passkeys()->get()->map(fn (Passkey $p) => $this->descriptor($p))->all(),
            timeout: 120000,
        );

        return $this->remember($session, 'passkey.create', $options);
    }

    /** Verify a new passkey from navigator.credentials.create() and store it. */
    public function register(User $user, string $credentialJson, string $name, Session $session): Passkey
    {
        $options = $this->recall($session, 'passkey.create', PublicKeyCredentialCreationOptions::class);
        if ($options === null || $options->user->id !== $this->handleFor($user)) {
            $this->fail('The passkey request expired. Try again.');
        }
        try {
            $credential = $this->serializer()->deserialize($credentialJson, PublicKeyCredential::class, 'json');
            if (! $credential->response instanceof AuthenticatorAttestationResponse) {
                $this->fail('This is not a new passkey.');
            }
            $factory = $this->ceremonyFactory();
            $record = AuthenticatorAttestationResponseValidator::create($factory->creationCeremony())
                ->check($credential->response, $options, $this->rpId());
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->fail('The passkey could not be verified. Try again, or use another device.');
        }

        $rawId = $record->publicKeyCredentialId;
        if (Passkey::query()->where('credential_hash', hash('sha256', $rawId))->exists()) {
            $this->fail('This passkey is already registered.');
        }

        try {
            return $user->passkeys()->create([
                'name' => mb_substr(trim($name) !== '' ? trim($name) : 'Passkey', 0, 100),
                'credential_hash' => hash('sha256', $rawId),
                'credential_id' => Base64UrlSafe::encodeUnpadded($rawId),
                'record' => $this->serializer()->serialize($record, 'json'),
            ]);
        } catch (UniqueConstraintViolationException) {
            $this->fail('This passkey is already registered.');
        }
    }

    /**
     * Options for navigator.credentials.get(). Without a user, any of this site's passkeys may answer (sign-in with a
     * passkey); with a user, only theirs (the second step after the password).
     */
    public function requestOptions(?User $user, Session $session, string $purpose): string
    {
        $options = PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            rpId: $this->rpId(),
            allowCredentials: $user === null ? [] : $user->passkeys()->get()->map(fn (Passkey $p) => $this->descriptor($p))->all(),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: 120000,
        );

        return $this->remember($session, 'passkey.get.'.$purpose, $options);
    }

    /** Verify navigator.credentials.get(); returns the passkey used (counter and last use updated). */
    public function verify(string $credentialJson, Session $session, string $purpose, ?User $expected = null): Passkey
    {
        $options = $this->recall($session, 'passkey.get.'.$purpose, PublicKeyCredentialRequestOptions::class);
        if ($options === null) {
            $this->fail('The passkey request expired. Try again.');
        }
        try {
            $credential = $this->serializer()->deserialize($credentialJson, PublicKeyCredential::class, 'json');
        } catch (Throwable) {
            $this->fail('The passkey answer could not be read. Try again.');
        }
        if (! $credential->response instanceof AuthenticatorAssertionResponse) {
            $this->fail('The passkey answer could not be read. Try again.');
        }

        return DB::transaction(function () use ($credential, $options, $expected) {
            $passkey = Passkey::query()->where('credential_hash', hash('sha256', $credential->rawId))->lockForUpdate()->first();
            // One message for unknown, someone else's and invalid passkeys, so it reveals nothing.
            if ($passkey === null || ($expected !== null && (int) $passkey->user_id !== (int) $expected->id)) {
                $this->fail('The passkey could not be verified. Try again.');
            }
            try {
                $record = $this->serializer()->deserialize($passkey->record, CredentialRecord::class, 'json');
                $updated = AuthenticatorAssertionResponseValidator::create($this->ceremonyFactory()->requestCeremony())
                    ->check($record, $credential->response, $options, $this->rpId(), $credential->response->userHandle);
            } catch (Throwable $e) {
                report($e);
                $this->fail('The passkey could not be verified. Try again.');
            }
            $passkey->forceFill(['record' => $this->serializer()->serialize($updated, 'json'), 'last_used_at' => now()])->save();

            return $passkey;
        });
    }

    /** The user's random WebAuthn handle (created on first use; never their id or email). */
    public function handleFor(User $user): string
    {
        if (blank($user->webauthn_handle)) {
            $user->forceFill(['webauthn_handle' => Str::random(48)])->saveQuietly();
        }

        return (string) $user->webauthn_handle;
    }

    private function descriptor(Passkey $passkey): PublicKeyCredentialDescriptor
    {
        return PublicKeyCredentialDescriptor::create('public-key', Base64UrlSafe::decodeNoPadding($passkey->credential_id));
    }

    private function remember(Session $session, string $key, object $options): string
    {
        $json = $this->serializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR,
        ]);
        $session->put($key, ['options' => $json, 'expires' => now()->addSeconds(self::TTL)->timestamp]);

        return $json;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private function recall(Session $session, string $key, string $class): ?object
    {
        $stored = $session->pull($key);
        if (! is_array($stored) || ($stored['expires'] ?? 0) < now()->timestamp) {
            return null;
        }

        return $this->serializer()->deserialize((string) $stored['options'], $class, 'json');
    }

    private function ceremonyFactory(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins([$this->origin()]);

        return $factory;
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(
            AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()])
        ))->create();
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['passkey' => $message]);
    }
}
