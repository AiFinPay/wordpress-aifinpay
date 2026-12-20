// Breaks the code on purpose and shows the tests go red. Restores every file, and refuses to start on a dirty src/.
// Usage: node scripts/mutation-check.mjs [--e2e] [--only=<part of a name>]   (--e2e also runs the mutants only a real WordPress can catch; about 2 minutes each)
import { execFileSync, spawnSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = dirname(dirname(fileURLToPath(import.meta.url)));
const withE2e = process.argv.includes('--e2e');
const only = (process.argv.find((a) => a.startsWith('--only=')) ?? '').slice(7);
const unit = [
  // Approval
  ['approval', 'every merchant is approved', 'src/Core/MerchantRecord.php', "'approved'     => in_array( $reason, [ 'test_merchant', 'live_domain_verified' ], true ),", "'approved'     => true,"],
  ['approval', 'an unverified live domain counts as verified', 'src/Core/MerchantRecord.php', "$reason = true === $record['site_verified'] ? 'live_domain_verified' : 'live_domain_unverified';", "$reason = 'live_domain_verified';"],
  ['approval', 'the gate ignores approval', 'src/Core/ReceiptGate.php', "|| true !== $charging['approved']\n", "\n"],
  ['approval', 'a record of another merchant is accepted', 'src/Core/MerchantRecord.php', "( $record['merchant_id'] ?? null ) === $merchant;", "true;"],
  ['approval', 'the Enforce form ignores approval', 'src/Core/Eligibility.php', "if ( ! $charging['approved'] ) {", "if ( false ) {"],
  ['approval', 'a stale record serves forever', 'src/WordPress/RecordStore.php', "&& $now - (int) ( $last['fetched_at'] ?? 0 ) <= self::STALE_LIMIT ", ""],
  ['approval', 'a typo in the mode turns charging on', 'src/WordPress/Settings.php', "in_array( $s['mode'], [ 'off', 'shadow', 'enforce' ], true ) ? $s['mode'] : 'shadow'", "( $s['mode'] ? ( 'off' === $s['mode'] || 'shadow' === $s['mode'] ? $s['mode'] : 'enforce' ) : 'shadow' )"],
  // Host
  ['host', 'the gate charges on any host', 'src/Core/ReceiptGate.php', "\n\t\t\t|| null === $charging['host'] || Request::normaliseHost( $request->host ) !== $charging['host'] ) {", " ) {"],
  ['host', 'the Enforce form ignores the host', 'src/Core/Eligibility.php', "} elseif ( Request::normaliseHost( $site_host ) !== $charging['host'] ) {", "} elseif ( false ) {"],
  ['host', 'the record host is not validated', 'src/Core/MerchantRecord.php', "if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! isset( $parts['host'] ) ) {", "if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {"],
  // Metering
  ['metering', 'the UPDATE has no limit', 'src/WordPress/WpdbMeter.php', "'UPDATE %i SET used = used + %d WHERE receipt_hash = %s AND used + %d <= %d', $table, $weight, $hash, $weight, $limit", "'UPDATE %i SET used = used + %d WHERE receipt_hash = %s', $table, $weight, $hash"],
  ['metering', 'a first spend may exceed the batch', 'src/WordPress/WpdbMeter.php', "if ( (int) $exists > 0 || $weight > $limit ) {", "if ( (int) $exists > 0 ) {"],
  ['metering', 'one counter per receipt across merchants', 'src/WordPress/WpdbMeter.php', "hash( 'sha256', $merchant . \"\\0\" . $receiptId )", "hash( 'sha256', $receiptId )"],
  ['metering', 'every tier meters one unit', 'src/Core/ReceiptGate.php', "$this->meter->spend( $merchant, $p['receipt_id'], $weight, $limit,", "$this->meter->spend( $merchant, $p['receipt_id'], 1, $limit,"],
  ['metering', 'an exhausted batch is served', 'src/Core/ReceiptGate.php', "if ( null === $used ) {", "if ( false ) {"],
  ['metering', 'a broken meter serves free', 'src/Core/ReceiptGate.php', "[ 'error' => 'AIFP-503-METER', 'detail' => 'quota store unavailable — retry shortly' ],\n\t\t\t\t[ 'Retry-After' => '5' ],\n\t\t\t\tnull,\n\t\t\t\t'refused'\n\t\t\t);", "[ 'error' => 'x' ],\n\t\t\t\t[],\n\t\t\t\tnull,\n\t\t\t\t'paid'\n\t\t\t) && false ?: self::result( 200, null, [], null, 'paid' );"],
  ['metering', 'any payer may spend a batch', 'src/Core/ReceiptGate.php', "if ( is_string( $payer ) && '' !== $payer && ! self::samePayer( $payer, $agent ) ) {", "if ( false ) {"],
  ['metering', 'a receipt alone spends the batch', 'src/Core/ReceiptGate.php', "if ( is_string( $payer ) && '' !== $payer && ! self::samePayer( $payer, $agent ) ) {", "if ( is_string( $payer ) && '' !== $payer && '' !== (string) $agent && ! self::samePayer( $payer, $agent ) ) {"],
  ['metering', 'a single-use receipt needs no nonce', 'src/Core/ReceiptGate.php', "if ( $limit <= 1 && ( ! is_string( $p['nonce'] ?? null ) || '' === $p['nonce'] ) ) {", "if ( false ) {"],
  ['metering', 'a kid-less token picks any key of several', 'src/Core/Receipt.php', "if ( null !== $key || 'OKP' !== ( $jwk['kty'] ?? '' )", "if ( 'OKP' !== ( $jwk['kty'] ?? '' )"],
  ['metering', 'any typ is accepted', 'src/Core/Receipt.php', "|| ( isset( $h['typ'] ) && 'JWT' !== $h['typ'] ) ", ""],
  ['metering', 'a bad unit_quota counts as one', 'src/Core/ReceiptGate.php', "if ( isset( $p['unit_quota'] ) && ! is_int( $p['unit_quota'] ) ) {", "if ( false ) {"],
  ['metering', 'the SDK section batch misses the section page', 'src/Core/ReceiptGate.php', "return $path === substr( $boundary, 0, -1 ) || str_starts_with( $path, $boundary );", "return str_starts_with( $path, $boundary );"],
  ['metering', 'a receipt opens any path', 'src/Core/ReceiptGate.php', "if ( ! self::scopeCovers( $p['scope'] ?? null, is_string( $bought ) ? Paths::spelled( $bought ) : $bought, $path ) ) {", "if ( false ) {"],
  ['metering', 'a testnet receipt opens a live site', 'src/Core/ReceiptGate.php', "if ( null !== $network && ( 'test' === ( $p['network_mode'] ?? null ) ? 'test' : 'live' ) !== $network ) {", "if ( false ) {"],
  ['metering', 'a receipt with no network claim opens a test site', 'src/Core/ReceiptGate.php', "( 'test' === ( $p['network_mode'] ?? null ) ? 'test' : 'live' ) !== $network", "isset( $p['network_mode'] ) && $p['network_mode'] !== $network"],
  ['metering', 'a key outage serves free', 'src/Core/ReceiptGate.php', "if ( 'keys_unavailable' === $e->getMessage() ) {", "if ( 'keys_unavailable' === $e->getMessage() ) {\n\t\t\t\treturn self::result( 200, null, [], null, 'paid' );"],
  ['metering', 'an action receipt is spendable', 'src/Core/ReceiptGate.php', "if ( isset( $p['typ_aifp'] ) && 'quota' !== $p['typ_aifp'] ) {", "if ( false ) {"],
  // Readers
  ['readers', 'browsers are charged', 'src/Core/AgentIdentity.php', "return 'human' === $class || ( $request->loggedIn && 'aifp_agent' !== $class );", "return $request->loggedIn && 'aifp_agent' !== $class;"],
  ['readers', 'logged-in users are charged', 'src/Core/AgentIdentity.php', "return 'human' === $class || ( $request->loggedIn && 'aifp_agent' !== $class );", "return 'human' === $class;"],
  ['readers', 'a login exempts a paying agent', 'src/Core/AgentIdentity.php', "( $request->loggedIn && 'aifp_agent' !== $class )", "$request->loggedIn"],
  ['readers', 'an unapproved site refuses readers too', 'src/Core/ReceiptGate.php', "if ( AgentIdentity::isReader( $request ) ) {\n\t\t\treturn self::result( 200, null, [ 'AIFP-Paywall' => 'exempt' ], null, 'reader' );\n\t\t}\n\t\treturn $this->charge", "return $this->charge"],
  // Shadow and the secret
  ['shadow', 'a fresh install charges', 'src/WordPress/Settings.php', "'mode'                => 'shadow',", "'mode'                => 'enforce',"],
  ['shadow', 'shadow reports readers', 'src/Core/ReceiptGate.php', "if ( AgentIdentity::isReader( $request ) ) {\n\t\t\treturn self::result( 200, null, [], null, 'reader' );\n\t\t}\n", ""],
  ['shadow', 'shadow spends the batch', 'src/Core/ReceiptGate.php', "if ( ! $spend ) {", "if ( false ) {"],
  ['shadow', 'a refused receipt reaches the agent in shadow', 'src/Core/ReceiptGate.php', "return self::result( 200, null, $headers, $would['event'], null === $would['event'] ? 'refused' : 'shadow', $would['units'] );", "return $would;"],
  ['shadow', 'shadow takes every receipt on trust', 'src/Core/ReceiptGate.php', "$headers = 200 === $would['status'] ? [] : [ 'AIFP-Shadow-Status' => (string) $would['status'] ];", "$headers = [];"],
  ['shadow', 'reporting is on by default', 'src/WordPress/Settings.php', "'report_events'       => false,", "'report_events'       => true,"],
  ['secret', 'the secret is autoloaded', 'src/WordPress/Connection.php', "'connected_at' => time() ], false );", "'connected_at' => time() ], true );"],
  ['paths', '%3F is decoded', 'src/Core/Paths.php', "$code < 0x80 && 0x3f !== $code && 0x23 !== $code", "$code < 0x80 && 0x23 !== $code"],
  ['paths', '%23 is decoded', 'src/Core/Paths.php', "$code < 0x80 && 0x3f !== $code && 0x23 !== $code", "$code < 0x80 && 0x3f !== $code"],
  ['paths', 'a spelling still decoding is not ambiguous', 'src/Core/Paths.php', " || self::decodeRound( $path ) !== $path;", ";"],
  ['paths', 'an escaped mark walks around an exact pattern', 'src/Core/Paths.php', "return null === $own || ( null !== $before && self::weight( $before, $tiers ) > self::weight( $own, $tiers ) ) ? $before : $own;", "return $own;"],
  ['paths', 'a receipt for the page before the mark opens a page under the rule', 'src/Core/Paths.php', "return null === $own || ( null !== $before && self::weight( $before, $tiers ) > self::weight( $own, $tiers ) ) ? $before : $own;", "return $before ?? $own;"],
  ['paths', 'an escaped mark hides in a dropped parameter', 'src/Core/Paths.php', "if ( 1 === preg_match( '/%(?:3f|23)/i', substr( $piece, strlen( $segment ) ) ) ) {", "if ( false ) {"],
  ['paths', 'an escaped mark reads as ambiguous', 'src/Core/Paths.php', " || self::decodeRound( $path ) !== $path;", " || self::decodeRound( $path ) !== $path || str_contains( $path, '%3f' );"],
  ['paths', 'a raw # is not ambiguous', 'src/Core/Paths.php', "str_contains( $target, '#' ) || ", ""],
  ['paths', 'a dot segment is not ambiguous', 'src/Core/Paths.php', "$ambiguous = true;\n", "\n"],
  ['paths', 'one decoding round', 'src/Core/Paths.php', "$round < 3", "$round < 1"],
  ['paths', 'non-ASCII stays raw', 'src/Core/Paths.php', "$canonical = preg_replace_callback( '/[\\x80-\\xff]/', static fn ( array $m ): string => sprintf( '%%%02x', ord( $m[0] ) ), '/' . implode( '/', $out ) );", "$canonical = '/' . implode( '/', $out );"],
  ['paths', 'the longest pattern wins over an exact one', 'src/Core/Paths.php', ": PHP_INT_MAX;", ": strlen( $pattern );"],
  ['paths', 'the receipt resource is compared as written', 'src/Core/ReceiptGate.php', "is_string( $bought ) ? Paths::spelled( $bought ) : $bought", "$bought"],
  ['parity', 'the 402 body drifts', 'src/Core/ReceiptGate.php', "'no_minimum_fee'            => true,", "'no_minimum_fee'            => false,"],
  ['parity', 'the minimum batch drifts', 'src/Core/Pricing.php', "'standard' => 40,", "'standard' => 200,"],
  ['parity', 'a classifier marker goes missing', 'src/Core/AgentIdentity.php', "\t\t'claudebot'          => [ 'anthropic', 'ai_crawler' ],\n", ""],
  // A price per path
  ['prices', 'an unknown price word is accepted', 'src/Core/Paths.php', " || ( null !== $tier && ! Pricing::isTier( $tier ) )", ""],
  ['prices', 'a third word on a line is ignored', 'src/Core/Paths.php', "count( $words ) > 2 || ", ""],
  ['prices', 'a path given two prices is no conflict', 'src/Core/Paths.php', "} elseif ( array_key_exists( $pattern, $valid ) && $valid[ $pattern ] !== $tier ) {", "} elseif ( false ) {"],
  ['prices', 'the first spelling of a page sets its price', 'src/Core/Paths.php', "( null === $best || self::weight( [ 'rule' => $rule ], $tiers ) > self::weight( $best, $tiers ) )", "null === $best"],
  ['prices', 'of two equal spellings the last sets the price', 'src/Core/Paths.php', "self::weight( [ 'rule' => $rule ], $tiers ) > self::weight( $best, $tiers )", "self::weight( [ 'rule' => $rule ], $tiers ) >= self::weight( $best, $tiers )"],
  ['prices', 'a dearer page before the mark does not set the price', 'src/Core/Paths.php', "( null !== $before && self::weight( $before, $tiers ) > self::weight( $own, $tiers ) )", "false"],
  ['prices', 'an equal page before the mark sets the price', 'src/Core/Paths.php', "self::weight( $before, $tiers ) > self::weight( $own, $tiers )", "self::weight( $before, $tiers ) >= self::weight( $own, $tiers )"],
  ['prices', 'a stored price outlives its path', 'src/WordPress/Settings.php', "in_array( $p, $s['protected_paths'], true ) && ", ""],
  ['prices', 'a stored price is not checked', 'src/WordPress/Settings.php', " && Pricing::isTier( $t ), ARRAY_FILTER_USE_BOTH", ", ARRAY_FILTER_USE_BOTH"],
  ['prices', 'every path costs the site-wide price', 'src/WordPress/Settings.php', "$tiers[ $pattern ] = $settings['path_tiers'][ $pattern ] ?? $settings['tier'];", "$tiers[ $pattern ] = $settings['tier'];"],
  ['prices', 'the REST API and feed cost the site-wide price', 'src/WordPress/Settings.php', "$tiers[ $pattern ] ??= self::alternatesTier( $settings );", "$tiers[ $pattern ] ??= $settings['tier'];"],
  ['prices', 'a REST route of its own prices the REST API and feed', 'src/WordPress/Settings.php', "! str_starts_with( $pattern, self::restPath() . '/' ) && ", ""],
  ['prices', 'the box loses the prices', 'src/WordPress/Settings.php', "isset( $settings['path_tiers'][ $p ] ) ? $p . ' ' . $settings['path_tiers'][ $p ] : $p", "$p"],
  ['prices', 'x402.json ignores the price of a path', 'src/Core/Discovery.php', "Pricing::isTier( $tiers[ $pattern ] ?? null ) ? $tiers[ $pattern ] : $tier", "$tier"],
  ['prices', 'x402.json publishes an unknown tier', 'src/Core/Discovery.php', "Pricing::isTier( $tiers[ $pattern ] ?? null ) ? $tiers[ $pattern ] : $tier", "$tiers[ $pattern ] ?? $tier"],
  ['prices', 'llms.txt names no price', 'src/Core/Discovery.php', " . ': ' . $tier . ', $' . ( Pricing::UNIT_PRICE_USD[ $tier ] ?? '0.0005' ) . ' per request'", ""],
  ['prices', 'a pattern is registered at the site-wide price', 'src/WordPress/Resources.php', "'tier'          => $tiers[ $pattern ],", "'tier'          => $settings['tier'],"],
  ['prices', 'a new price is not registered again', 'src/WordPress/Resources.php', " || ( $state['tiers'] ?? null ) !== Settings::tiers( $settings )", ""],
  ['prices', 'the price table shows the site-wide price for every path', 'src/WordPress/Admin.php', "isset( $settings['path_tiers'][ $pattern ] ) ? $price( $settings['path_tiers'][ $pattern ] ) : ", ""],
  ['prices', 'the price table shows the REST API and feed at the site-wide price', 'src/WordPress/Admin.php', "$price( Settings::alternatesTier( $settings ) )", "$price( $settings['tier'] )"],
  ['prices', 'the box is four lines whatever it holds', 'src/WordPress/Admin.php', "min( 12, max( 4, count( $settings['protected_paths'] ) + 1 ) )", "4"],
  ['prices', 'a label is drawn as a path', 'src/WordPress/Admin.php', "<?php if ( str_starts_with( $path, '/' ) ) : ?>", "<?php if ( true ) : ?>"],
  ['prices', 'the meter takes the price from the receipt', 'src/Core/ReceiptGate.php', "$this->meter->spend( $merchant, $p['receipt_id'], $weight, $limit,", "$this->meter->spend( $merchant, $p['receipt_id'], Pricing::TIER_WEIGHTS[ $p['tier'] ?? '' ] ?? 1, $limit,"],
  ['events', 'a rejected credential drops the events', 'src/WordPress/EventDelivery.php', " || 401 === $status || 403 === $status;", ";"],
  ['events', 'the raw User-Agent goes on the wire', 'src/WordPress/EventQueue.php', "'verified' => $event['verified'],", "'verified' => $event['verified'],\n\t\t\t'ua' => 'x',"],
  ["unproven", "any reader cookie is accepted", "src/Core/ReaderProof.php", "return hash_equals( $this->sign( $m[1], $user_agent ), $m[2] );", "return true;"],
  ["unproven", "the User-Agent is left out of the signature", "src/Core/ReaderProof.php", "$exp . \"\\n\" . $user_agent, $this->key", "$exp . \"\\n\", $this->key"],
  ["unproven", "an expired reader cookie is accepted", "src/Core/ReaderProof.php", "|| $exp <= $now ", ""],
  ["unproven", "the content is rendered on a held page", "src/WordPress/PaidContent.php", "return is_feed() ? '<p>' . esc_html__( 'This post is paid for automated access.', 'aifinpay' ) . '</p>' : self::holder();", "return $content;"],
  ["unproven", "the excerpt carries the text", "src/WordPress/PaidContent.php", "self::remember( $post );\n\t\treturn '';", "self::remember( $post );\n\t\treturn $excerpt;"],
  ["unproven", "the feed carries the text", "src/WordPress/PaidContent.php", "return $post instanceof \\WP_Post && self::isPaid( $post ) ? '<p>'", "return false && $post instanceof \\WP_Post && self::isPaid( $post ) ? '<p>'"],
  ["unproven", "the REST API carries the text", "src/WordPress/PaidContent.php", "$data[ $field ] = [ 'rendered' => '', 'protected' => true ];", "$data[ $field ]['protected'] = true;"],
  ["unproven", "a guarded page is sent with the text in it", "src/WordPress/PaidContent.php", "$sure = ! PaidText::leaks( $page, self::$texts )", "$sure = true"],
  ["unproven", "reverse DNS is not forward-confirmed", "src/Core/SearchBot.php", "foreach ( array_slice( $dns->forward( $name, $family ), 0, 32 ) as $address ) {", "return true;\n\t\t\tforeach ( array_slice( $dns->forward( $name, $family ), 0, 32 ) as $address ) {"],
  ["unproven", "a PTR suffix matches without its leading dot", "src/Core/SearchBot.php", "str_ends_with( $name, $s )", "str_ends_with( $name, ltrim( $s, '.' ) )"],
  ["unproven", "a resolver error is free", "src/Core/SearchBot.php", "return [ 'category' => null, 'ttl' => self::TTL_ERROR ];", "return [ 'category' => self::TABLE[ $operator ][2], 'ttl' => self::TTL_ERROR ];"],
  ["unproven", "an AI marker does not stop a search-engine claim", "src/Core/SearchBot.php", "if ( str_contains( $ua, $marker ) ) {\n\t\t\t\treturn null;", "if ( false ) {\n\t\t\t\treturn null;"],
  ["unproven", "the hostname is not checked after siteverify", "src/Core/HumanCheck.php", "|| Request::normaliseHost( $verdict['hostname'] ) !== Request::normaliseHost( $site_host ) || '' === $site_host ", ""],
  ["unproven", "a failed siteverify passes", "src/Core/HumanCheck.php", "|| true !== ( $verdict['success'] ?? null ) ", ""],
  ["unproven", "proven without its keys reads free", "src/WordPress/Settings.php", "return Unproven::EVERYONE;", "return Unproven::NAMED;"],
  ["unproven", "an unknown setting turns proven on", "src/WordPress/Settings.php", "in_array( $s['free_readers'], Unproven::SETTINGS, true ) ? $s['free_readers'] : Unproven::NAMED", "( $s['free_readers'] ? Unproven::PROVEN : Unproven::NAMED )"],
  ["unproven", "the agent header is free with a cookie", "src/Core/Unproven.php", "if ( '' !== (string) $request->header( 'AIFP-Receipt' ) || '' !== (string) $request->header( 'AIFP-Agent-Id' ) ) {\n\t\t\treturn 'agent';\n\t\t}\n", ""],
  ["unproven", "a JSON client gets the held page", "src/Core/Unproven.php", "&& self::acceptsHtml( $request->header( 'Accept' ) );\n\t}\n\n\t/** The free page", "&& true;\n\t}\n\n\t/** The free page"],
  ["unproven", "the Turnstile secret is autoloaded", "src/WordPress/ReaderKeys.php", "array_merge( self::stored(), $patch ), false );", "array_merge( self::stored(), $patch ), true );"],
  ["unproven", "the secret keys survive uninstall", "src/WordPress/Maintenance.php", "\t\tReaderKeys::OPTION,\n", ""],
  ["about", "the automatic excerpt is the description", "src/WordPress/PageAbout.php", "return '' === $post->post_password ? $post->post_excerpt : '';", "return get_the_excerpt( $post );"],
  ["about", "use strip_tags", "src/Core/About.php", "$text = (string) preg_replace( self::TAG, '', $value );", "$text = strip_tags( $value );"],
  ["about", "tags are not stripped", "src/Core/About.php", "$text = (string) preg_replace( self::TAG, '', $value );", "$text = $value;"],
  ["about", "the cap is ignored", "src/Core/About.php", "preg_match( '/^.{0,' . $max . '}/su', $text, $cut );", "preg_match( '/^.*/su', $text, $cut );"],
  ["about", "said when the setting is off", "src/Core/About.php", "if ( self::TITLE !== $setting && self::SUMMARY !== $setting ) {", "if ( false ) {"],
  ["about", "the title setting says the summary too", "src/Core/About.php", "if ( self::TITLE === $setting && null !== $about ) {", "if ( false ) {"],
  ["about", "a description that repeats the paid text is said", "src/WordPress/PageAbout.php", "&& PaidText::leaks( $about['description'], [ $post->post_content ] ) ) {", "&& false ) {"],
  ["about", "about goes last, not after resource", "src/Core/About.php", "if ( 'resource' === $key ) {\n\t\t\t\t$out['about'] = $about;\n\t\t\t}", ""],
  ["about", "a throwing filter breaks the 402", "src/WordPress/PageAbout.php", "} catch ( \\Throwable ) {\n\t\t\treturn $body;", "} catch ( \\Throwable $e ) {\n\t\t\tthrow $e;"],
  ["about", "a held page counts its own published excerpt as leaked text", "src/WordPress/PaidContent.php", "PageAbout::publishes( $post ) ? '' : $post->post_excerpt", "$post->post_excerpt"],
  ["about", "an installed site starts telling agents", "src/WordPress/Settings.php", "! array_key_exists( 'about_pages', $stored ) ? About::OFF : $s['about_pages']", "! array_key_exists( 'about_pages', $stored ) ? $s['about_pages'] : $s['about_pages']"],
  // Gate identity and traffic summaries
  ["traffic", "readers are not counted", "src/Core/Traffic.php", "if ( ! self::counted( $r['target'], $r['outcome'] ) ) {\n\t\t\treturn null;", "if ( ! self::counted( $r['target'], $r['outcome'] ) || 'human' === $r['ua_class'] ) {\n\t\t\treturn null;"],
  ["traffic", "the adapter drops readers", "src/WordPress/TrafficCounter.php", "$who        = null !== $event ? $event : AgentIdentity::classify( $request );", "$who        = null !== $event ? $event : AgentIdentity::classify( $request );\n\t\tif ( 'human' === $who['ua_class'] ) {\n\t\t\treturn;\n\t\t}"],
  ["traffic", "a full path in a section", "src/Core/Traffic.php", "[ 'sections', [ self::sectionOf( $r['target'] ), $r['ua_class'] ] ]", "[ 'sections', [ self::pathOf( $r['target'] ), $r['ua_class'] ] ]"],
  ["traffic", "network stored for a reader", "src/Core/Traffic.php", "if ( $agent && $network ) {", "if ( $network ) {"],
  ["traffic", "an asset served free is counted", "src/Core/Traffic.php", "if ( 'served' !== $outcome ) {\n\t\t\treturn true;", "if ( true ) {\n\t\t\treturn true;"],
  ["traffic", "windows merged on retry", "src/Core/TrafficSender.php", "$state['held'][] = $window;", "$state['held'] = $state['held'] ? [ [ 'id' => $state['held'][0]['id'], 'to' => $window['to'], 'body' => $window['body'] ] ] : [ $window ];"],
  ["traffic", "every request joins the oldest window", "src/WordPress/TrafficCounter.php", "MIN(CASE WHEN window_from > %d AND mode = %s", "MIN(CASE WHEN window_from > %d - 100000 AND mode = %s"],
  ["traffic", "a closed window stays in the table", "src/WordPress/TrafficCounter.php", "$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE window_from = %d AND mode = %s AND charge = %s', $table, $from, $w['mode'], $w['charge'] ) );", ""],
  ["traffic", "no bound on random paths", "src/WordPress/TrafficCounter.php", "$rows   = self::bounded( $rows, $from, $seen );", ""],
  ["traffic", "a traffic 404 stops event delivery", "src/WordPress/TrafficDelivery.php", "update_option( self::STATE, $state, false );", "update_option( self::STATE, $state, false );\n\t\t\tif ( null !== $state['paused_until'] ) {\n\t\t\t\tEventQueue::clear();\n\t\t\t}"],
  ["traffic", "a 404 is retried", "src/Core/TrafficSender.php", "return 404 === $status ? 'pause404' : 'pause';", "return 404 === $status ? 'retry' : 'pause';"],
  ["traffic", "held windows are never dropped for age", "src/Core/TrafficSender.php", "static fn ( array $w ): bool => $w['to'] >= $at - self::STALE", "static fn ( array $w ): bool => true"],
  ["traffic", "the edge mark is ignored", "src/WordPress/TrafficCounter.php", "Traffic::edgeCounted( null === $seen['edge'] ? [] : [ $seen['edge'] ] ) || ", ""],
  ["traffic", "any edge value counts as marked", "src/Core/Traffic.php", "'1' === trim( $lines[0], \" \\t\" )", "'' !== trim( $lines[0], \" \\t\" )"],
  ["traffic", "the setting off still counts", "src/WordPress/TrafficCounter.php", "if ( null !== self::$seen || ! $settings['report_traffic'] || 'off' === $settings['mode'] ) {", "if ( null !== self::$seen || 'off' === $settings['mode'] ) {"],
  ["traffic", "the setting off still sends", "src/WordPress/TrafficDelivery.php", "if ( ! Settings::get()['report_traffic'] || null === Connection::get() ) {", "if ( null === Connection::get() ) {"],
  ["identity", "the identity header is missing on gate events", "src/WordPress/Api.php", "$headers['AIFP-Gate'] = $identity['AIFP-Gate'];", ""],
  ["identity", "the User-Agent is the old one", "src/WordPress/Api.php", "'user-agent'          => $identity['User-Agent'],", "'user-agent'          => 'AiFinPay-WordPress/' . AIFINPAY_VERSION,"],
  ["identity", "the charge ignores who reads for free", "src/WordPress/Api.php", "GateIdentity::charge( Settings::readers( $settings ) )", "GateIdentity::charge( 'named' )"],
  // Standard x402 buyers
  ["x402", "the price is not compared", "src/Core/X402.php", "|| $required['amount'] !== ( $accepted['amount'] ?? null ) ) {", ") {"],
  ["x402", "the wallet is not compared", "src/Core/X402.php", " || ! $same( $accepted['payTo'] ?? null, $required['payTo'] )", ""],
  ["x402", "an unverified payment is settled", "src/Core/X402.php", "if ( true !== ( $verified['isValid'] ?? null ) ) {", "if ( false ) {"],
  ["x402", "a failed settlement opens the page", "src/Core/X402.php", "if ( true !== ( $settled['success'] ?? null ) || ! is_string( $transaction )", "if ( ! is_string( $transaction )"],
  ["x402", "a settlement on another network opens the page", "src/Core/X402.php", "( isset( $settled['network'] ) && $settled['network'] !== $required['network'] )", "( false )"],
  ["x402", "one payment opens many calls", "src/Core/ReceiptGate.php", "if ( null === $first ) {", "if ( false ) {"],
  ["x402", "letter case makes a second payment", "src/Core/ReceiptGate.php", "'x402:' . strtolower( $paid['transaction'] )", "'x402:' . $paid['transaction']"],
  ["x402", "HEAD pays for an empty answer", "src/Core/ReceiptGate.php", " || 'HEAD' === $request->method", ""],
  ["x402", "settling has no more time than verifying", "src/WordPress/WpFacilitator.php", "'settle' === $step ? 30 : 10", "10"],
  ["x402", "a facilitator WordPress will not call is accepted", "src/WordPress/Settings.php", "(?::(?:443|8080))?", "(?::\\d+)?"],
  ["identity", "build metadata is kept", "src/Core/GateIdentity.php", "explode( '+', strtr(", "explode( '#', strtr("],
];
const e2e = [
  ['cache', 'no DONOTCACHEPAGE', 'src/WordPress/CacheCompat.php', "define( 'DONOTCACHEPAGE', true );", "// removed"],
  ['cache', 'no purge on a mode change', 'src/WordPress/Admin.php', "if ( $changed( 'mode' ) || $changed( 'protected_paths' ) || $changed( 'excluded_paths' ) || $changed( 'charge_alternates' ) ) {", "if ( false ) {"],
  ['cache', 'no Cache-Control: no-store', 'src/WordPress/CacheCompat.php', "header( 'Cache-Control: private, no-store, max-age=0' );", "// removed"],
  ['cache', 'Surrogate-Control survives on a protected response', 'src/WordPress/CacheCompat.php', "'Surrogate-Control', ", ""],
  ['cache', 'no cf-edge-cache for APO', 'src/WordPress/CacheCompat.php', "header( 'cf-edge-cache: no-cache' );", "// removed"],
  ['bypass', 'the gate runs before canonical redirects', 'src/WordPress/Plugin.php', "[ FrontGate::class, 'onTemplateRedirect' ], 20, 0", "[ FrontGate::class, 'onTemplateRedirect' ], 1, 0"],
  ['bypass', 'the permalink of the queried post is not matched', 'src/WordPress/FrontGate.php', "if ( is_singular() ) {", "if ( false ) {"],
  ['bypass', 'query-string feeds are not matched', 'src/WordPress/FrontGate.php', "if ( is_feed() ) {", "if ( false ) {"],
  ['bypass', 'an ambiguous spelling gets a price', 'src/WordPress/FrontGate.php', "if ( $ambiguous && 'enforce' === $settings['mode'] && ! AgentIdentity::isReader( $request ) ) {", "if ( false ) {"],
  ['readers', 'an ambiguous spelling refuses a reader', 'src/WordPress/FrontGate.php', "if ( $ambiguous && 'enforce' === $settings['mode'] && ! AgentIdentity::isReader( $request ) ) {", "if ( $ambiguous && 'enforce' === $settings['mode'] ) {"],
  ['cache', 'Edge-Control survives on a protected response', 'src/WordPress/CacheCompat.php', "'Edge-Control', ", ""],
  ['bypass', 'OPTIONS skips the gate on a page', 'src/WordPress/FrontGate.php', "$candidates = [ $request->path ];", "if ( 'OPTIONS' === $request->method ) {\n\t\t\treturn;\n\t\t}\n\t\t$candidates = [ $request->path ];"],
  ['bypass', 'no REST gate', 'src/WordPress/Plugin.php', "add_action( 'rest_api_init', [ FrontGate::class, 'onRestInit' ], 0, 0 );", ""],
  ['bypass', 'a site-wide pattern reaches every REST route', 'src/WordPress/FrontGate.php', "$patterns = array_filter( Settings::patterns( $settings ), static fn ( string $p ): bool => str_starts_with( $p, $rest . '/' ) );", "$patterns = Settings::patterns( $settings );"],
  ['parity', 'a JSON refusal keeps the discovery Link', 'src/WordPress/FrontGate.php', "header_remove( 'Link' );", ""],
  ['prices', 'a page is charged at the site-wide price', 'src/WordPress/FrontGate.php', "self::run( $request, $resolved['rule'], $resolved['path'], $tiers[ $resolved['rule'] ], $settings );", "self::run( $request, $resolved['rule'], $resolved['path'], $settings['tier'], $settings );"],
  ['prices', 'a REST route is charged at the site-wide price', 'src/WordPress/FrontGate.php', "$resolved = Paths::resolve( [ $path ], $patterns, $settings['excluded_paths'], $tiers );\n\t\tif ( null !== $resolved ) {\n\t\t\tself::run( $request, $resolved['rule'], $resolved['path'], $tiers[ $resolved['rule'] ], $settings );", "$resolved = Paths::resolve( [ $path ], $patterns, $settings['excluded_paths'], $tiers );\n\t\tif ( null !== $resolved ) {\n\t\t\tself::run( $request, $resolved['rule'], $resolved['path'], $settings['tier'], $settings );"],
  ['prices', 'Shadow counts at the site-wide price', 'src/WordPress/FrontGate.php', "$decision = $gate->shadow( $request, $merchant, $network, $rule, $path, $tier, time() );", "$decision = $gate->shadow( $request, $merchant, $network, $rule, $path, $settings['tier'], time() );"],
  ['prices', 'the agent documents ignore the price of a path', 'src/WordPress/FrontGate.php', "Discovery::resources( Settings::patterns( $settings ), $settings['tier'], Settings::tiers( $settings ) )", "Discovery::resources( Settings::patterns( $settings ), $settings['tier'] )"],
  ['prices', 'the form drops the prices', 'src/WordPress/Admin.php', "$next['path_tiers']      = array_intersect_key( $priced['tiers'], array_flip( $next['protected_paths'] ) );", "$next['path_tiers']      = [];"],
  ['prices', 'a path given two prices is saved', 'src/WordPress/Admin.php', "} elseif ( $priced['conflicts'] ) {", "} elseif ( false ) {"],
  ['prices', 'the box shows no prices', 'src/WordPress/Admin.php', "implode( \"\\n\", Settings::protectedLines( $settings ) )", "implode( \"\\n\", $settings['protected_paths'] )"],
  ['approval', 'the charging host and approval are read from settings', 'src/WordPress/FrontGate.php', "$charging = $reader ? MerchantRecord::charging( '', null ) : MerchantRecord::charging( $merchant, RecordStore::get() );", "$charging = $reader ? MerchantRecord::charging( '', null ) : ( ( $settings['approved'] ?? false ) ? [ 'approved' => true, 'host' => '127.0.0.1', 'network_mode' => 'live', 'reason' => 'x' ] : MerchantRecord::charging( $merchant, RecordStore::get() ) );"],
];
const unprovenE2e = [
  ["unproven", "a held page may be cached", "src/WordPress/FrontGate.php", "CacheCompat::forbid();\n\t\tPaidContent::onProtected();", "PaidContent::onProtected();"],
  ["unproven", "a full page for a reader may be cached", "src/WordPress/PaidContent.php", "// A page carrying the text must never be stored for the next client.\n\t\t\tCacheCompat::forbid();", ""],
  ["unproven", "a held page without a holder is sent", "src/WordPress/PaidContent.php", "str_contains( $page, '<div data-aifp-paid>' ) && ", ""],
  ["unproven", "unproven clients get the page whole", "src/WordPress/FrontGate.php", "if ( in_array( $kind, Unproven::FREE_KINDS, true ) ) {", "if ( true ) {"],
  ["unproven", "the browser gets the 402 JSON, not the page", "src/WordPress/FrontGate.php", "&& Unproven::holdable( $request, $kind, $page, $readers ) ) {", "&& false ) {"],
];
if (execFileSync('git', ['-C', root, 'status', '--porcelain', 'src', 'aifinpay.php'], { encoding: 'utf8' }).trim()) {
  console.error('Commit src/ first: this script edits it in place.');
  process.exit(2);
}
const wpRoot = join(root, '.local/test/web');
const phpunit = () => {
  const run = (args, env = {}) => spawnSync('php', ['vendor/bin/phpunit', ...args], { cwd: root, encoding: 'utf8', env: { ...process.env, ...env }, maxBuffer: 1 << 26 });
  for (const r of [run(['--testsuite', 'core']), run(['--testsuite', 'wordpress'], { AIFINPAY_WP_ROOT: wpRoot })]) {
    if (r.status !== 0) {
      const first = (r.stdout + r.stderr).match(/^1\) (.+)$/m)?.[1] ?? 'failed to run';
      return first.replace(/ with data set.*/, '');
    }
  }
  return null;
};
const fullE2e = (script = 'run.mjs') => {
  const r = spawnSync('node', [`tests/e2e/${script}`, 'sqlite'], { cwd: root, encoding: 'utf8', maxBuffer: 1 << 26 });
  if (r.status === 0) return null;
  return (r.stderr.match(/^FAIL (.+)$/m)?.[1] ?? 'failed to run');
};
const baseline = phpunit();
if (baseline) { console.error(`Baseline is red: ${baseline}`); process.exit(2); }
let survived = 0;
const lines = ['| Area | Broken on purpose | Result | First test that went red |', '|---|---|---|---|'];
const runAll = (mutants, runner, label) => {
  for (const [area, name, file, find, replace] of mutants) {
    if (only && !name.includes(only)) continue;
    const path = join(root, file);
    const original = readFileSync(path, 'utf8');
    if (!original.includes(find)) { console.error(`Mutant no longer applies: ${name}`); survived++; lines.push(`| ${area} | ${name} | **DOES NOT APPLY** | |`); continue; }
    writeFileSync(path, original.replace(find, replace));
    let red;
    try { red = runner(); } finally { writeFileSync(path, original); }
    if (!red) survived++;
    const result = red ? 'red' : '**SURVIVED**';
    console.log(`${red ? 'RED     ' : 'SURVIVED'} ${label} ${area}: ${name}${red ? ` <- ${red}` : ''}`);
    lines.push(`| ${area} | ${name} | ${result} (${label}) | ${red ?? ''} |`);
  }
};
runAll(unit, phpunit, 'PHPUnit');
if (withE2e) runAll(e2e, fullE2e, 'e2e');
if (withE2e) runAll(unprovenE2e, () => fullE2e('unproven.mjs'), 'e2e');
writeFileSync(join(root, '.local/mutation.md'), lines.join('\n') + '\n');
console.log(`\n${survived} survived.`);
process.exitCode = survived ? 1 : 0;
