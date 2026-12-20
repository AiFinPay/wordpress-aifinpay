<?php

declare(strict_types=1);

namespace AiFinPay\WordPress;

defined( 'ABSPATH' ) || exit;

use AiFinPay\Core\About;
use AiFinPay\Core\Paths;
use AiFinPay\Core\Pricing;
use AiFinPay\Core\Unproven;
use AiFinPay\Core\X402;

/** Plugin settings. Approval and charging host are deliberately not among them. */
final class Settings {

	public const OPTION = 'aifinpay_settings';

	public static function defaults(): array {
		return [
			'mode'                => 'shadow',
			'tier'                => 'standard',
			'protected_paths'     => [ Paths::ALL ],
			'path_tiers'          => [],
			'excluded_paths'      => [],
			'charge_alternates'   => true,
			'report_events'       => false,
			'discovery_documents' => true,
			'discovery_link'      => true,
			'free_readers'        => Unproven::NAMED,
			'turnstile_sitekey'   => '',
			'about_pages'         => About::SUMMARY,
			'report_traffic'      => true,
			'country_header'      => 'CF-IPCountry',
			'network_header'      => '',
			'x402_enabled'        => false,
			'x402_pay_to'         => '',
			'x402_network'        => '',
			'x402_asset'          => '',
			'x402_asset_name'     => '',
			'x402_asset_version'  => '',
			'x402_facilitator'    => '',
		];
	}

	public static function get(): array {
		$stored = get_option( self::OPTION, [] );
		$s      = ( is_array( $stored ) ? $stored : [] ) + self::defaults();
		// A site saved before this setting existed sends the 402 it sent.
		$s['about_pages'] = is_array( $stored ) && [] !== $stored && ! array_key_exists( 'about_pages', $stored ) ? About::OFF : $s['about_pages'];
		$s['about_pages'] = in_array( $s['about_pages'], About::SETTINGS, true ) ? $s['about_pages'] : About::OFF;
		// Only the exact word turns charging on; anything else observes.
		$s['mode'] = in_array( $s['mode'], [ 'off', 'shadow', 'enforce' ], true ) ? $s['mode'] : 'shadow';
		$s['tier'] = Pricing::isTier( $s['tier'] ) ? $s['tier'] : 'standard';
		foreach ( [ 'protected_paths', 'excluded_paths' ] as $key ) {
			$s[ $key ] = is_array( $s[ $key ] ) ? array_values( array_filter( $s[ $key ], static fn ( $p ): bool => is_string( $p ) && Paths::validPattern( $p ) ) ) : [];
		}
		// A price of its own only for a path still listed, and only a known one.
		$s['path_tiers'] = is_array( $s['path_tiers'] ) ? array_filter( $s['path_tiers'], static fn ( $t, $p ): bool => in_array( $p, $s['protected_paths'], true ) && Pricing::isTier( $t ), ARRAY_FILTER_USE_BOTH ) : [];
		foreach ( [ 'charge_alternates', 'report_events', 'discovery_documents', 'discovery_link', 'report_traffic' ] as $key ) {
			$s[ $key ] = (bool) $s[ $key ];
		}
		foreach ( [ 'country_header', 'network_header' ] as $key ) {
			$s[ $key ] = is_string( $s[ $key ] ) && self::validHeaderName( $s[ $key ] ) ? $s[ $key ] : '';
		}
		// A site saved before this setting existed keeps what it did: named agents pay, everyone else reads.
		$s['free_readers']      = in_array( $s['free_readers'], Unproven::SETTINGS, true ) ? $s['free_readers'] : Unproven::NAMED;
		$s['turnstile_sitekey'] = is_string( $s['turnstile_sitekey'] ) && self::validSitekey( $s['turnstile_sitekey'] ) ? $s['turnstile_sitekey'] : '';
		foreach ( self::X402_FIELDS as $key ) {
			$s[ $key ] = is_string( $s[ $key ] ) ? $s[ $key ] : '';
		}
		// Standard x402 buyers are taken only with every field in place.
		$s['x402_enabled'] = true === $s['x402_enabled'] && null !== self::x402( [ 'x402_enabled' => true ] + $s );
		return $s;
	}

	public const X402_FIELDS = [ 'x402_pay_to', 'x402_network', 'x402_asset', 'x402_asset_name', 'x402_asset_version', 'x402_facilitator' ];

	/** The owner's x402 settings, or null when off or incomplete. */
	public static function x402( array $settings ): ?X402 {
		if ( true !== ( $settings['x402_enabled'] ?? false ) || ! self::validFacilitator( (string) $settings['x402_facilitator'] ) ) {
			return null;
		}
		$home = wp_parse_url( home_url() );
		return X402::from(
			$settings['x402_pay_to'],
			$settings['x402_network'],
			$settings['x402_asset'],
			$settings['x402_asset_name'],
			$settings['x402_asset_version'],
			( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' )
		);
	}

	/** The saved facilitator; a test one only from wp-config.php, only on loopback, only in a local environment. */
	public static function facilitator( array $settings ): string {
		if ( defined( 'AIFINPAY_TEST_X402_FACILITATOR' ) && 'local' === wp_get_environment_type()
			&& preg_match( '~^http://127\.0\.0\.1:[1-9][0-9]{3,4}(/[a-z0-9]+)?$~D', (string) constant( 'AIFINPAY_TEST_X402_FACILITATOR' ) ) ) {
			return (string) constant( 'AIFINPAY_TEST_X402_FACILITATOR' );
		}
		return (string) $settings['x402_facilitator'];
	}

	/** An https address by name, on a port WordPress lets a site call, with no login or query. */
	public static function validFacilitator( string $url ): bool {
		return 1 === preg_match( '#^https://(?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?\.)+[A-Za-z](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?::(?:443|8080))?(?:/[A-Za-z0-9._~/-]*)?$#D', $url ) && strlen( $url ) <= 200;
	}

	/** A request header the site's own CDN or server sets, by name; empty means none. */
	public static function validHeaderName( string $name ): bool {
		return '' === $name || 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $name );
	}

	public static function validSitekey( string $key ): bool {
		return 1 === preg_match( '/^[0-9A-Za-z_-]{1,100}$/D', $key );
	}

	/** Who reads protected paths free in Enforce. `proven` without its keys is `everyone`: never free. */
	public static function readers( array $settings ): string {
		if ( Unproven::PROVEN === $settings['free_readers'] && ( '' === $settings['turnstile_sitekey'] || ! ReaderKeys::complete() ) ) {
			return Unproven::EVERYONE;
		}
		return $settings['free_readers'];
	}

	public static function save( array $settings ): void {
		update_option( self::OPTION, array_intersect_key( $settings, self::defaults() ), true );
	}

	/** The path of home_url(), '' for a site at the domain root. */
	public static function homePath(): string {
		$path = Paths::inspect( (string) wp_parse_url( home_url(), PHP_URL_PATH ) )['path'];
		return '/' === $path ? '' : $path;
	}

	public static function restPath(): string {
		return self::homePath() . '/' . strtolower( rest_get_url_prefix() );
	}

	/** The same content at other URLs: the REST content routes and the main feed. */
	public static function alternates(): array {
		return [ self::restPath() . '/wp/v2/*', self::homePath() . '/feed/*' ];
	}

	public static function patterns( array $settings ): array {
		if ( 'enforce' === $settings['mode'] && $settings['charge_alternates'] ) {
			return array_values( array_unique( [ ...$settings['protected_paths'], ...self::alternates() ] ) );
		}
		return $settings['protected_paths'];
	}

	/** Every gated pattern => its tier: the one written beside it, else the site-wide one. */
	public static function tiers( array $settings ): array {
		$tiers = [];
		foreach ( $settings['protected_paths'] as $pattern ) {
			$tiers[ $pattern ] = $settings['path_tiers'][ $pattern ] ?? $settings['tier'];
		}
		foreach ( self::patterns( $settings ) as $pattern ) {
			$tiers[ $pattern ] ??= self::alternatesTier( $settings );
		}
		return $tiers;
	}

	/** The REST content routes and the feed carry the posts of every page, so they cost what the dearest page path costs. */
	public static function alternatesTier( array $settings ): string {
		$dearest = null;
		foreach ( $settings['protected_paths'] as $pattern ) {
			$tier = $settings['path_tiers'][ $pattern ] ?? $settings['tier'];
			if ( ! str_starts_with( $pattern, self::restPath() . '/' ) && ( null === $dearest || Pricing::TIER_WEIGHTS[ $tier ] > Pricing::TIER_WEIGHTS[ $dearest ] ) ) {
				$dearest = $tier;
			}
		}
		return $dearest ?? $settings['tier'];
	}

	/** The Protected paths box as the owner wrote it: a path, then its own price if it has one. */
	public static function protectedLines( array $settings ): array {
		return array_map( static fn ( string $p ): string => isset( $settings['path_tiers'][ $p ] ) ? $p . ' ' . $settings['path_tiers'][ $p ] : $p, $settings['protected_paths'] );
	}
}
