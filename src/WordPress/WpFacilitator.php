<?php

declare(strict_types=1);

namespace AiFinPay\WordPress;

defined( 'ABSPATH' ) || exit;

use AiFinPay\Core\Facilitator;

/** The owner's x402 facilitator over wp_remote_post. */
final class WpFacilitator implements Facilitator {

	public function __construct( private string $url ) {}

	public function post( string $step, string $json ): ?array {
		/** Extra request headers for the facilitator, such as its API authorization. */
		$extra    = apply_filters( 'aifinpay_x402_facilitator_headers', [], $step );
		$response = wp_remote_post(
			rtrim( $this->url, '/' ) . '/' . $step,
			[
				'headers'             => ( is_array( $extra ) ? $extra : [] ) + [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
				'body'                => $json,
				'timeout'             => 'settle' === $step ? 30 : 10,
				'redirection'         => 0,
				'sslverify'           => true,
				'reject_unsafe_urls'  => str_starts_with( $this->url, 'https://' ),
				'limit_response_size' => 65536,
				'user-agent'          => Api::identity()['User-Agent'],
			]
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status > 299 ) {
			return null;
		}
		$answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $answer ) && ! array_is_list( $answer ) ? $answer : null;
	}
}
