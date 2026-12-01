<?php

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * A software passkey for tests: a real P-256 key pair, real WebAuthn attestation ("none") and assertion messages,
 * real ECDSA signatures, so the server's verification (web-auth/webauthn-lib) runs end to end. Options for
 * tampering (wrong origin, no user verification, replayed counter) produce messages a real browser would refuse
 * to send or a cloned authenticator might.
 */
final class SoftAuthenticator
{
    public readonly string $credentialId;

    private \OpenSSLAsymmetricKey $key;

    private string $userHandle = '';

    public int $counter = 0;

    public function __construct(public string $origin, public string $rpId)
    {
        $this->credentialId = random_bytes(32);
        $settings = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        // Windows PHP builds look for openssl.cnf in a fixed place; point at the one shipped with PHP if needed.
        $bundled = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (getenv('OPENSSL_CONF') === false && is_file($bundled)) {
            $settings['config'] = $bundled;
        }
        $key = openssl_pkey_new($settings);
        if ($key === false) {
            throw new \RuntimeException('Could not create a test key: '.openssl_error_string());
        }
        $this->key = $key;
    }

    /**
     * Answer navigator.credentials.create() options (as decoded from the server's JSON).
     *
     * @param  array<string, mixed>  $options
     */
    public function create(array $options, bool $userVerified = true, ?string $origin = null): string
    {
        $this->userHandle = Base64UrlSafe::decodeNoPadding($options['user']['id']);
        $details = openssl_pkey_get_details($this->key);
        $cose = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)));
        $authData = hash('sha256', $this->rpId, true)
            .chr(0x01 | ($userVerified ? 0x04 : 0) | 0x40)
            .pack('N', $this->counter)
            .str_repeat("\0", 16).pack('n', strlen($this->credentialId)).$this->credentialId.(string) $cose;
        $attestation = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authData));
        $clientData = $this->clientData('webauthn.create', $options['challenge'], $origin);

        return json_encode(['id' => $this->id(), 'rawId' => $this->id(), 'type' => 'public-key', 'response' => [
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
            'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $attestation),
            'transports' => ['internal'],
        ]], JSON_THROW_ON_ERROR);
    }

    /**
     * Answer navigator.credentials.get() options.
     *
     * @param  array<string, mixed>  $options
     */
    public function get(array $options, bool $userVerified = true, ?string $origin = null, ?int $counter = null): string
    {
        $this->counter = $counter ?? $this->counter + 1;
        $authData = hash('sha256', $this->rpId, true).chr(0x01 | ($userVerified ? 0x04 : 0)).pack('N', $this->counter);
        $clientData = $this->clientData('webauthn.get', $options['challenge'], $origin);
        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return json_encode(['id' => $this->id(), 'rawId' => $this->id(), 'type' => 'public-key', 'response' => [
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
            'signature' => Base64UrlSafe::encodeUnpadded($signature),
            'userHandle' => Base64UrlSafe::encodeUnpadded($this->userHandle),
        ]], JSON_THROW_ON_ERROR);
    }

    public function id(): string
    {
        return Base64UrlSafe::encodeUnpadded($this->credentialId);
    }

    private function clientData(string $type, string $challenge, ?string $origin): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin ?? $this->origin, 'crossOrigin' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
