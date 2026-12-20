<?php

declare(strict_types=1);

namespace AiFinPay\Tests;

use AiFinPay\WordPress\Admin;
use AiFinPay\WordPress\Settings;
use AiFinPay\WordPress\WpFacilitator;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/TestCase.php';

/** Synthetic wallet, token and facilitator throughout. */
final class X402AdapterTest extends TestCase {

	private const GOOD = [
		'x402_enabled'       => true,
		'x402_pay_to'        => '0x00000000000000000000000000000000000000A1',
		'x402_network'       => 'eip155:84532',
		'x402_asset'         => '0x00000000000000000000000000000000000000B2',
		'x402_asset_name'    => 'Test USD',
		'x402_asset_version' => '2',
		'x402_facilitator'   => 'https://facilitator.example/v2',
	];

	public function testOffOnAFreshSiteAndOnASiteSavedBefore(): void {
		self::assertFalse( Settings::get()['x402_enabled'] );
		update_option( Settings::OPTION, [ 'mode' => 'enforce' ] );
		self::assertNull( Settings::x402( Settings::get() ) );
	}

	public function testOnWithEveryField(): void {
		$s = $this->settings( self::GOOD );
		self::assertTrue( $s['x402_enabled'] );
		self::assertSame( '500', Settings::x402( $s )->requirements( 1 )['amount'] );
	}

	public static function bad(): array {
		return [
			'http facilitator'       => [ 'x402_facilitator', 'http://facilitator.example' ],
			'facilitator with query' => [ 'x402_facilitator', 'https://facilitator.example/?a=1' ],
			'facilitator with login' => [ 'x402_facilitator', 'https://a:b@facilitator.example' ],
			'facilitator by IP'      => [ 'x402_facilitator', 'https://10.0.0.5' ],
			'facilitator port'       => [ 'x402_facilitator', 'https://facilitator.example:8443' ],
			'facilitator no host'    => [ 'x402_facilitator', 'https://.' ],
			'no facilitator'         => [ 'x402_facilitator', '' ],
			'no wallet'              => [ 'x402_pay_to', '' ],
			'a network name'         => [ 'x402_network', 'base' ],
			'not a string'           => [ 'x402_asset', [ 'x' ] ],
			'not exactly true'       => [ 'x402_enabled', 'yes' ],
		];
	}

	#[DataProvider( 'bad' )]
	public function testOneBadFieldKeepsItOff( string $key, mixed $value ): void {
		$s = $this->settings( [ $key => $value ] + self::GOOD );
		self::assertFalse( $s['x402_enabled'] );
		self::assertNull( Settings::x402( $s ) );
	}

	public function testTheFacilitatorRequestIsPinned(): void {
		$this->responder = static fn () => [ 200, [ 'isValid' => true ] ];
		self::assertSame( [ 'isValid' => true ], ( new WpFacilitator( 'https://facilitator.example/v2/' ) )->post( 'verify', '{"a":1}' ) );
		$call = $this->calls[0];
		self::assertSame( [ 'POST', 'https://facilitator.example/v2/verify', '{"a":1}' ], [ $call['method'], $call['url'], $call['body'] ] );
		self::assertSame( 0, $call['args']['redirection'] );
		self::assertTrue( $call['args']['sslverify'] );
		self::assertTrue( $call['args']['reject_unsafe_urls'] );
		self::assertStringNotContainsString( 'http', $call['args']['user-agent'], 'the site URL stays out of the User-Agent' );
	}

	public function testSettlingMayTakeLongerThanVerifying(): void {
		$this->responder = static fn () => [ 200, [ 'success' => true ] ];
		$facilitator     = new WpFacilitator( 'https://facilitator.example' );
		$facilitator->post( 'verify', '{}' );
		$facilitator->post( 'settle', '{}' );
		self::assertSame( [ 10, 30 ], [ $this->calls[0]['args']['timeout'], $this->calls[1]['args']['timeout'] ] );
	}

	public function testTheStatusTableNamesTheNetworkOnlyWhenOn(): void {
		self::assertArrayNotHasKey( 'Standard x402 buyers', Admin::statusRows( $this->settings( [] ) ) );
		self::assertStringContainsString( 'eip155:84532', Admin::statusRows( $this->settings( self::GOOD ) )['Standard x402 buyers'] );
	}

	public function testOnlyA2xxObjectIsAnAnswer(): void {
		foreach ( [ 500, 302, [ 402, [ 'isValid' => true ] ], [ 200, 'not json' ], [ 200, '[1]' ], [ 200, 'true' ], new \WP_Error( 'down', 'down' ) ] as $answer ) {
			$this->responder = static fn () => $answer;
			self::assertNull( ( new WpFacilitator( 'https://facilitator.example' ) )->post( 'settle', '{}' ) );
		}
	}

	public function testTheOwnerCanAuthorizeTheFacilitator(): void {
		$this->responder = static fn () => [ 200, [ 'success' => true ] ];
		$add             = static fn ( array $h, string $step ): array => [ 'Authorization' => "Bearer test-$step" ];
		add_filter( 'aifinpay_x402_facilitator_headers', $add, 10, 2 );
		( new WpFacilitator( 'https://facilitator.example' ) )->post( 'settle', '{}' );
		remove_filter( 'aifinpay_x402_facilitator_headers', $add, 10 );
		self::assertSame( 'Bearer test-settle', $this->calls[0]['headers']['Authorization'] );
		self::assertSame( 'application/json', $this->calls[0]['headers']['Content-Type'] );
	}

	public function testTheFormShowsWhatIsSavedEscaped(): void {
		wp_set_current_user( 1 );
		$this->settings( [ 'x402_asset_name' => '"><b>x' ] + self::GOOD );
		ob_start();
		try {
			Admin::render();
		} finally {
			$html = (string) ob_get_clean();
			wp_set_current_user( 0 );
		}
		self::assertStringNotContainsString( '"><b>x', $html );
		self::assertStringContainsString( 'value="eip155:84532"', $html );
	}
}
