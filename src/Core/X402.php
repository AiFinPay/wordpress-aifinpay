<?php

declare(strict_types=1);

namespace AiFinPay\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Standard x402 v2 buyers, as standardX402 of @aifinpay/gate (gate/src/standard-x402.ts).
 *
 * One call under the `exact` scheme, paid straight to the owner's wallet
 * through the facilitator the owner named. AiFinPay is not in that flow.
 */
final class X402 {

	public const VERSION          = 2;
	public const PAYMENT_REQUIRED  = 'PAYMENT-REQUIRED';
	public const PAYMENT_SIGNATURE = 'PAYMENT-SIGNATURE';
	public const PAYMENT_RESPONSE  = 'PAYMENT-RESPONSE';
	public const MAX_HEADER_BYTES  = 16384;
	public const SEEN_SECONDS      = 2592000;
	public const TIMEOUT_SECONDS   = 60;

	private const RE_ADDRESS = '/^0x[0-9a-fA-F]{40}$/D';
	private const RE_NETWORK = '/^eip155:[1-9][0-9]{0,17}$/D';

	private function __construct(
		public readonly string $payTo,
		public readonly string $network,
		public readonly string $asset,
		public readonly string $name,
		public readonly string $version,
		public readonly string $origin
	) {}

	/** The configuration, or null when any part of it is not usable. */
	public static function from( mixed $payTo, mixed $network, mixed $asset, mixed $name, mixed $version, mixed $origin ): ?self {
		foreach ( [ $payTo, $network, $asset, $name, $version, $origin ] as $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				return null;
			}
		}
		if ( ! self::validAddress( $payTo ) || ! self::validAddress( $asset ) || ! self::validNetwork( $network )
			|| ! self::validLabel( $name ) || ! self::validLabel( $version ) || ! preg_match( '#^https?://[^/?\#\s]+$#D', $origin ) ) {
			return null;
		}
		return new self( $payTo, $network, $asset, $name, $version, $origin );
	}

	public static function validAddress( string $address ): bool {
		return 1 === preg_match( self::RE_ADDRESS, $address ) && 1 !== preg_match( '/^0x0{40}$/D', $address );
	}

	public static function validNetwork( string $network ): bool {
		return 1 === preg_match( self::RE_NETWORK, $network );
	}

	/** A token's EIP-712 name or version. */
	public static function validLabel( string $label ): bool {
		return 1 === preg_match( '/^[^\p{C}]{1,64}$/Du', $label ) && trim( $label ) === $label;
	}

	/** What one call of $weight units costs. */
	public function requirements( int $weight ): array {
		return [
			'scheme'            => 'exact',
			'network'           => $this->network,
			'asset'             => $this->asset,
			'amount'            => (string) ( $weight * Pricing::BASE_UNIT_MICRO ),
			'payTo'             => $this->payTo,
			'maxTimeoutSeconds' => self::TIMEOUT_SECONDS,
			'extra'             => [ 'name' => $this->name, 'version' => $this->version ],
		];
	}

	/** The PAYMENT-REQUIRED value for a 402 on $path. */
	public function requiredHeader( string $path, int $weight, string $detail = '' ): string {
		return base64_encode(
			Json::encode(
				[
					'x402Version' => self::VERSION,
					'error'       => '' !== $detail ? $detail : 'Payment required',
					'resource'    => [ 'url' => $this->origin . ( str_starts_with( $path, '/' ) ? $path : '/' . $path ) ],
					'accepts'     => [ $this->requirements( $weight ) ],
				]
			)
		);
	}

	/**
	 * Settle one signed payment for a call of $weight units, before it is served.
	 *
	 * @return array{ok: true, transaction: string, payer: ?string, header: string}|array{ok: false, detail: string}
	 */
	public function settle( Facilitator $facilitator, string $header, int $weight ): array {
		$fail = static fn ( string $detail ): array => [ 'ok' => false, 'detail' => $detail ];
		if ( strlen( $header ) > self::MAX_HEADER_BYTES ) {
			return $fail( 'x402 payment header is too large' );
		}
		$raw = base64_decode( trim( $header ), true );
		try {
			$payload = false === $raw ? null : json_decode( $raw, false, 32, JSON_THROW_ON_ERROR );
			$read    = false === $raw ? null : json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			$payload = null;
			$read    = null;
		}
		if ( ! $payload instanceof \stdClass || ! is_array( $read ) ) {
			return $fail( 'x402 payment header is not base64 JSON' );
		}
		if ( self::VERSION !== ( $read['x402Version'] ?? null ) ) {
			return $fail( 'x402 payment must be version 2' );
		}
		$required = $this->requirements( $weight );
		$accepted = $read['accepted'] ?? null;
		$same     = static fn ( mixed $a, string $b ): bool => is_string( $a ) && strtolower( $a ) === strtolower( $b );
		if ( ! is_array( $accepted ) || $required['scheme'] !== ( $accepted['scheme'] ?? null ) || $required['network'] !== ( $accepted['network'] ?? null )
			|| ! $same( $accepted['asset'] ?? null, $required['asset'] ) || ! $same( $accepted['payTo'] ?? null, $required['payTo'] )
			|| $required['amount'] !== ( $accepted['amount'] ?? null ) ) {
			return $fail( "x402 payment does not match this resource's price" );
		}
		if ( ! ( $payload->payload ?? null ) instanceof \stdClass ) {
			return $fail( 'x402 payment carries no signed payload' );
		}
		try {
			$body = Json::encode( [ 'x402Version' => self::VERSION, 'paymentPayload' => $payload, 'paymentRequirements' => $required ] );
		} catch ( \JsonException ) {
			return $fail( 'x402 payment header is not base64 JSON' );
		}

		$verified = $facilitator->post( 'verify', $body );
		if ( null === $verified ) {
			return $fail( 'x402 facilitator did not answer; nothing was charged' );
		}
		if ( true !== ( $verified['isValid'] ?? null ) ) {
			return $fail( 'x402 payment refused: ' . self::reason( $verified, 'invalidReason', 'invalidMessage' ) );
		}
		$settled = $facilitator->post( 'settle', $body );
		if ( null === $settled ) {
			return $fail( 'x402 facilitator did not confirm settlement' );
		}
		$transaction = $settled['transaction'] ?? null;
		if ( true !== ( $settled['success'] ?? null ) || ! is_string( $transaction ) || '' === $transaction ) {
			return $fail( 'x402 settlement failed: ' . self::reason( $settled, 'errorReason', 'errorMessage' ) );
		}
		if ( ( isset( $settled['network'] ) && $settled['network'] !== $required['network'] )
			|| ( isset( $settled['amount'] ) && $settled['amount'] !== $required['amount'] ) ) {
			return $fail( "x402 settlement does not match this resource's price" );
		}
		$payer = is_string( $settled['payer'] ?? null ) ? $settled['payer'] : ( is_string( $verified['payer'] ?? null ) ? $verified['payer'] : null );
		return [
			'ok'          => true,
			'transaction' => $transaction,
			'payer'       => $payer,
			'header'      => base64_encode(
				Json::encode( [ 'success' => true, 'transaction' => $transaction, 'network' => $required['network'] ] + ( null !== $payer ? [ 'payer' => $payer ] : [] ) )
			),
		];
	}

	private static function reason( array $answer, string ...$keys ): string {
		foreach ( $keys as $key ) {
			if ( is_string( $answer[ $key ] ?? null ) && '' !== $answer[ $key ] ) {
				return substr( (string) preg_replace( '/[^\x20-\x7E]+/', '?', $answer[ $key ] ), 0, 120 );
			}
		}
		return 'no reason given';
	}
}
