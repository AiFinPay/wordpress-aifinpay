<?php

declare(strict_types=1);

namespace AiFinPay\Core;

defined( 'ABSPATH' ) || exit;

/** The x402 facilitator the site owner named. */
interface Facilitator {

	/**
	 * POST one step ('verify' or 'settle').
	 *
	 * @return array|null The JSON object of a 2xx answer, or null for anything else.
	 */
	public function post( string $step, string $json ): ?array;
}
