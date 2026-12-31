<?php
/**
 * WP-CLI `--require` bootstrap for the CI `check:reference` job.
 *
 * The built plugin zip does not ship wp-self-test (a require-dev package), so this file loads
 * it from the repo's vendor/ directory and lets it boot even though the throwaway WordPress
 * reports the `production` environment (wp-self-test stays off there by default).
 * Used via MMWP_REFERENCE_REQUIRE in .gitlab-ci.yml; never shipped (`/bin` is in .distignore).
 *
 * @package MammothWP\AcceptanceLogs
 */

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

WP_CLI::add_hook(
	'after_wp_config_load',
	/**
	 * Allow wp-self-test to boot, then load its bootstrap (ABSPATH exists by now).
	 *
	 * @return void
	 */
	static function () {
		putenv( 'WP_ENVIRONMENT_TYPE=local' );
		require dirname( __DIR__ ) . '/vendor/mammothwp/wp-self-test/bootstrap.php';
	}
);
