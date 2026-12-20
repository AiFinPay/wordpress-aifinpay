<?php

declare(strict_types=1);

use AiFinPay\Core\Facilitator;
use AiFinPay\Core\MerchantRecord;
use AiFinPay\Core\ReceiptGate;
use AiFinPay\Core\Request;
use AiFinPay\Core\X402;
use AiFinPay\Tests\KeyPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/KeyPair.php';
require_once __DIR__ . '/GateDecisionTest.php';

final class FakeFacilitator implements Facilitator {
	public array $calls   = [];
	public ?array $verify = [ 'isValid' => true, 'payer' => X402Test::PAYER ];
	public ?array $settle = [ 'success' => true, 'transaction' => X402Test::TX, 'network' => X402Test::NETWORK, 'payer' => X402Test::PAYER ];
	public function post( string $step, string $json ): ?array {
		$this->calls[] = [ $step, json_decode( $json, true ), $json ];
		return 'verify' === $step ? $this->verify : $this->settle;
	}
}

/** Synthetic values throughout: no real wallet, token or facilitator. */
final class X402Test extends TestCase {

	public const PAYER    = '0x00000000000000000000000000000000000000C3';
	public const TX       = '0xABababababababababababababababababababababababababababababababab';
	public const NETWORK  = 'eip155:84532';
	private const PAY_TO  = '0x00000000000000000000000000000000000000A1';
	private const TOKEN   = '0x00000000000000000000000000000000000000B2';
	private const MERCHANT = 'mrch_wp_gate_test';
	private const HOST    = 'site.test';
	private const GPTBOT  = 'Mozilla/5.0 AppleWebKit/537.36; compatible; GPTBot/1.2; +https://openai.com/gptbot';
	private const NOW     = 1500;

	private KeyPair $key;
	private FakeMeter $meter;
	private FakeFacilitator $facilitator;
	private ReceiptGate $gate;

	protected function setUp(): void {
		$this->key         = new KeyPair();
		$this->meter       = new FakeMeter();
		$this->facilitator = new FakeFacilitator();
		$this->gate        = new ReceiptGate( new FakeKeys( $this->key->jwks ), $this->meter, 'https://api.aifinpay.io', x402: self::config(), facilitator: $this->facilitator );
	}

	private static function config(): X402 {
		return X402::from( self::PAY_TO, self::NETWORK, self::TOKEN, 'Test USD', '2', 'https://site.test' );
	}

	private static function charging(): array {
		return MerchantRecord::charging( self::MERCHANT, [ 'merchant_id' => self::MERCHANT, 'site_host' => self::HOST, 'site_verified' => true, 'network_mode' => 'live' ] );
	}

	private function ask( array $headers = [], string $tier = 'standard', ?ReceiptGate $gate = null ): array {
		$request = new Request( 'GET', self::HOST, '/news/a', [ 'user-agent' => self::GPTBOT ] + $headers );
		return ( $gate ?? $this->gate )->enforce( $request, self::MERCHANT, self::charging(), '/news/*', '/news/a', $tier, self::NOW );
	}

	/** What a stock x402 v2 client sends back: the offer it accepted and its signed payload. */
	private function signed( array $change = [], string $tier = 'standard' ): string {
		$offer = json_decode( base64_decode( $this->ask( [], $tier )['headers'][ X402::PAYMENT_REQUIRED ] ), true );
		return base64_encode(
			json_encode(
				[
					'x402Version' => 2,
					'resource'    => $offer['resource'],
					'accepted'    => $change + $offer['accepts'][0],
					'payload'     => [ 'signature' => '0xsigned', 'authorization' => [ 'from' => self::PAYER ] ],
					'extensions'  => new stdClass(),
				]
			)
		);
	}

	public function testTheRecordInThisTestApprovesCharging(): void {
		self::assertTrue( self::charging()['approved'] );
	}

	public function testOffUnlessConfigured(): void {
		$plain = new ReceiptGate( new FakeKeys( $this->key->jwks ), $this->meter, 'https://api.aifinpay.io' );
		$r     = $this->ask( [ 'payment-signature' => $this->signed() ], 'standard', $plain );
		self::assertSame( 402, $r['status'] );
		self::assertSame( [], $r['headers'] );
		self::assertSame( [], $this->facilitator->calls );
	}

	public function testThe402OffersOneCallAndKeepsItsBody(): void {
		$plain = new ReceiptGate( new FakeKeys( $this->key->jwks ), $this->meter, 'https://api.aifinpay.io' );
		foreach ( [ 'standard' => '500', 'complex' => '2000', 'premium' => '5000' ] as $tier => $amount ) {
			$r = $this->ask( [], $tier );
			self::assertSame( 402, $r['status'] );
			self::assertSame( $this->ask( [], $tier, $plain )['body'], $r['body'] );
			self::assertSame(
				[
					'x402Version' => 2,
					'error'       => 'Payment required',
					'resource'    => [ 'url' => 'https://site.test/news/a' ],
					'accepts'     => [
						[
							'scheme'            => 'exact',
							'network'           => self::NETWORK,
							'asset'             => self::TOKEN,
							'amount'            => $amount,
							'payTo'             => self::PAY_TO,
							'maxTimeoutSeconds' => 60,
							'extra'             => [ 'name' => 'Test USD', 'version' => '2' ],
						],
					],
				],
				json_decode( base64_decode( $r['headers'][ X402::PAYMENT_REQUIRED ] ), true )
			);
		}
	}

	public function testVerifiesSettlesThenServes(): void {
		$r = $this->ask( [ 'payment-signature' => $this->signed( [], 'complex' ) ], 'complex' );
		self::assertSame( 200, $r['status'] );
		self::assertSame( [ 'verify', 'settle' ], array_column( $this->facilitator->calls, 0 ) );
		foreach ( $this->facilitator->calls as [ , $body, $json ] ) {
			self::assertSame( 2, $body['x402Version'] );
			self::assertSame( '2000', $body['paymentRequirements']['amount'] );
			self::assertSame( self::PAY_TO, $body['paymentRequirements']['payTo'] );
			self::assertSame( '0xsigned', $body['paymentPayload']['payload']['signature'] );
			// An empty object the buyer sent stays an object on its way to the facilitator.
			self::assertStringContainsString( '"extensions":{}', $json );
		}
		self::assertSame(
			[ 'success' => true, 'transaction' => self::TX, 'network' => self::NETWORK, 'payer' => self::PAYER ],
			json_decode( base64_decode( $r['headers'][ X402::PAYMENT_RESPONSE ] ), true )
		);
		self::assertSame( 'paid', $r['outcome'] );
		self::assertSame( 4, $r['units'] );
		self::assertSame( 'serve', $r['event']['kind'] );
	}

	public function testOneSettledTransactionOpensOneCall(): void {
		$signed = $this->signed();
		self::assertSame( 200, $this->ask( [ 'payment-signature' => $signed ] )['status'] );
		$again = $this->ask( [ 'payment-signature' => $signed ] );
		self::assertSame( 402, $again['status'] );
		self::assertSame( 'x402 payment was already used', $again['body']['detail'] );
		// The same transaction in another letter case is the same transaction.
		$this->facilitator->settle['transaction'] = strtolower( self::TX );
		self::assertSame( 402, $this->ask( [ 'payment-signature' => $signed ] )['status'] );
	}

	public static function mismatches(): array {
		return [
			'a lower amount'    => [ [ 'amount' => '1' ] ],
			'a numeric amount'  => [ [ 'amount' => 500 ] ],
			'a padded amount'   => [ [ 'amount' => '0500' ] ],
			'another recipient' => [ [ 'payTo' => self::PAYER ] ],
			'another token'     => [ [ 'asset' => self::PAYER ] ],
			'another network'   => [ [ 'network' => 'eip155:1' ] ],
			'another scheme'    => [ [ 'scheme' => 'upto' ] ],
		];
	}

	#[DataProvider( 'mismatches' )]
	public function testAPaymentSignedForSomethingElseNeverReachesTheFacilitator( array $change ): void {
		$r = $this->ask( [ 'payment-signature' => $this->signed( $change ) ] );
		self::assertSame( 402, $r['status'] );
		self::assertSame( "x402 payment does not match this resource's price", $r['body']['detail'] );
		self::assertArrayHasKey( X402::PAYMENT_REQUIRED, $r['headers'] );
		self::assertSame( [], $this->facilitator->calls );
	}

	public static function badHeaders(): array {
		return [
			'not base64'  => [ '%%%' ],
			'not JSON'    => [ base64_encode( 'hello' ) ],
			'a list'      => [ base64_encode( '[1]' ) ],
			'version 1'   => [ base64_encode( '{"x402Version":1}' ) ],
			'too large'   => [ str_repeat( 'A', 20000 ) ],
			'no payload'  => [ null ],
		];
	}

	#[DataProvider( 'badHeaders' )]
	public function testABadHeaderIsRefused( ?string $header ): void {
		if ( null === $header ) {
			$decoded = json_decode( base64_decode( $this->signed() ), true );
			unset( $decoded['payload'] );
			$header = base64_encode( json_encode( $decoded ) );
		}
		$r = $this->ask( [ 'payment-signature' => $header ] );
		self::assertSame( 402, $r['status'] );
		self::assertSame( [], $this->facilitator->calls );
	}

	public function testAnInvalidPaymentIsNotSettled(): void {
		$this->facilitator->verify = [ 'isValid' => false, 'invalidReason' => 'insufficient_funds' ];
		$r                         = $this->ask( [ 'payment-signature' => $this->signed() ] );
		self::assertSame( 402, $r['status'] );
		self::assertSame( 'x402 payment refused: insufficient_funds', $r['body']['detail'] );
		self::assertSame( [ 'verify' ], array_column( $this->facilitator->calls, 0 ) );
	}

	public static function failedSettlements(): array {
		return [
			'refused'             => [ [ 'success' => false, 'errorReason' => 'nonce_used', 'transaction' => '' ] ],
			'a reverted transfer' => [ [ 'success' => false, 'errorReason' => 'invalid_transaction_state', 'transaction' => self::TX, 'network' => self::NETWORK ] ],
			'a null transaction'  => [ [ 'success' => true, 'transaction' => null ] ],
			'no transaction'      => [ [ 'success' => true, 'transaction' => '' ] ],
			'no answer'           => [ null ],
			'another network'     => [ [ 'success' => true, 'transaction' => self::TX, 'network' => 'eip155:1' ] ],
			'another amount'      => [ [ 'success' => true, 'transaction' => self::TX, 'network' => self::NETWORK, 'amount' => '1' ] ],
		];
	}

	#[DataProvider( 'failedSettlements' )]
	public function testNothingIsServedWhenSettlementFails( ?array $settle ): void {
		$this->facilitator->settle = $settle;
		$r                         = $this->ask( [ 'payment-signature' => $this->signed() ] );
		self::assertSame( 402, $r['status'] );
		self::assertSame( [], $this->meter->used );
	}

	public function testNothingIsServedWhenTheFacilitatorDoesNotAnswer(): void {
		$this->facilitator->verify = null;
		self::assertSame( 402, $this->ask( [ 'payment-signature' => $this->signed() ] )['status'] );
		self::assertSame( [ 'verify' ], array_column( $this->facilitator->calls, 0 ) );
	}

	public function testEmptySettlementFieldsAreNotAMismatch(): void {
		$this->facilitator->settle = [ 'success' => true, 'transaction' => self::TX, 'network' => null, 'amount' => null ];
		self::assertSame( 200, $this->ask( [ 'payment-signature' => $this->signed() ] )['status'] );
	}

	public function testALongReasonInAnyAlphabetStaysA402(): void {
		$this->facilitator->verify = [ 'isValid' => false, 'invalidReason' => str_repeat( 'a', 119 ) . "\u{e9}\r\n" . str_repeat( "\u{e9}", 50 ) ];
		$r                         = $this->ask( [ 'payment-signature' => $this->signed() ] );
		self::assertSame( 402, $r['status'] );
		self::assertSame( 'x402 payment refused: ' . str_repeat( 'a', 119 ) . '?', $r['body']['detail'] );
		self::assertNotFalse( json_encode( $r['body'] ) );
	}

	public function testANumberNoJsonCanCarryIsRefused(): void {
		$header = base64_encode( str_replace( '"0xsigned"', '1e999', base64_decode( $this->signed() ) ) );
		self::assertSame( 402, $this->ask( [ 'payment-signature' => $header ] )['status'] );
		self::assertSame( [], $this->facilitator->calls );
	}

	public function testHeadNeverPays(): void {
		$signed  = $this->signed();
		$request = new Request( 'HEAD', self::HOST, '/news/a', [ 'user-agent' => self::GPTBOT, 'payment-signature' => $signed ] );
		$r       = $this->gate->enforce( $request, self::MERCHANT, self::charging(), '/news/*', '/news/a', 'standard', self::NOW );
		self::assertSame( 402, $r['status'] );
		self::assertSame( [], $this->facilitator->calls );
	}

	public function testATokenNameMayUseAnyAlphabet(): void {
		$config = X402::from( self::PAY_TO, self::NETWORK, self::TOKEN, "USD\u{20AE}0", '1', 'https://site.test' );
		self::assertSame( "USD\u{20AE}0", $config->requirements( 1 )['extra']['name'] );
		self::assertNull( X402::from( self::PAY_TO, self::NETWORK, self::TOKEN, "USD\n", '1', 'https://site.test' ) );
	}

	public function testAStoreFailureServesNothing(): void {
		$signed            = $this->signed();
		$this->meter->down = true;
		$r                 = $this->ask( [ 'payment-signature' => $signed ] );
		self::assertSame( 402, $r['status'] );
		self::assertSame( 'x402 payment settled but could not be recorded', $r['body']['detail'] );
	}

	public function testShadowSettlesNothingAndOffersNothing(): void {
		$signed  = $this->signed();
		$request = new Request( 'GET', self::HOST, '/news/a', [ 'user-agent' => self::GPTBOT, 'payment-signature' => $signed ] );
		$r       = $this->gate->shadow( $request, self::MERCHANT, 'live', '/news/*', '/news/a', 'standard', self::NOW );
		self::assertSame( 200, $r['status'] );
		self::assertArrayNotHasKey( X402::PAYMENT_REQUIRED, $r['headers'] );
		self::assertSame( [], $this->facilitator->calls );
	}

	public function testAnUnapprovedSiteSettlesNothing(): void {
		$signed  = $this->signed();
		$request = new Request( 'GET', self::HOST, '/news/a', [ 'user-agent' => self::GPTBOT, 'payment-signature' => $signed ] );
		$r       = $this->gate->enforce( $request, self::MERCHANT, MerchantRecord::charging( self::MERCHANT, null ), '/news/*', '/news/a', 'standard', self::NOW );
		self::assertSame( 503, $r['status'] );
		self::assertSame( [], $this->facilitator->calls );
	}

	public function testAReceiptWinsOverAnX402Header(): void {
		$signed  = $this->signed();
		$receipt = $this->key->sign(
			[
				'iss'        => 'https://api.aifinpay.io',
				'aud'        => self::MERCHANT,
				'exp'        => self::NOW + 600,
				'iat'        => self::NOW,
				'receipt_id' => 'rcpt_x402_wins',
				'resource'   => '/news/*',
				'scope'      => 'exact',
				'unit_quota' => 5,
				'typ_aifp'   => 'quota',
				'network_mode' => 'live',
			]
		);
		$r       = $this->ask( [ 'aifp-receipt' => $receipt, 'payment-signature' => $signed ] );
		self::assertSame( 200, $r['status'] );
		self::assertSame( '4', $r['headers']['AIFP-Quota-Remaining'] );
		self::assertSame( [], $this->facilitator->calls );
	}

	public static function badConfigs(): array {
		return [
			'zero wallet'   => [ [ 0 => '0x0000000000000000000000000000000000000000' ] ],
			'not a wallet'  => [ [ 0 => 'wallet' ] ],
			'network name'  => [ [ 1 => 'base' ] ],
			'token symbol'  => [ [ 2 => 'USDC' ] ],
			'empty name'    => [ [ 3 => '' ] ],
			'origin + path' => [ [ 5 => 'https://site.test/shop' ] ],
			'not a string'  => [ [ 4 => 2 ] ],
		];
	}

	#[DataProvider( 'badConfigs' )]
	public function testAnIncompleteConfigurationIsNoConfiguration( array $change ): void {
		$args = $change + [ self::PAY_TO, self::NETWORK, self::TOKEN, 'Test USD', '2', 'https://site.test' ];
		ksort( $args );
		self::assertNull( X402::from( ...$args ) );
	}
}
