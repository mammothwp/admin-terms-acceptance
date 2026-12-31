<?php
/**
 * Regression tests for saving the terms on the settings screen.
 *
 * A settings save must archive exactly one version carrying the admin's
 * summary and effective date; only changes made outside the screen are
 * archived as an automatic pickup.
 *
 * @package MammothWP\AcceptanceLogs
 */

namespace MammothWP\AcceptanceLogs\Tests;

use MammothWP\AcceptanceLogs\Acceptance\AcceptanceService;
use MammothWP\AcceptanceLogs\Admin\SettingsPage;
use MammothWP\AcceptanceLogs\Cron\HashWatcher;
use MammothWP\AcceptanceLogs\Database\Migrator;
use MammothWP\AcceptanceLogs\Frontend\PopupRenderer;
use MammothWP\AcceptanceLogs\Notifications\TermsPdfArchive;
use MammothWP\AcceptanceLogs\Support\ManagerAccess;
use MammothWP\AcceptanceLogs\Support\OptionKeys;
use MammothWP\AcceptanceLogs\Versioning\VersionRepository;
use ReflectionClass;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Settings save versioning tests.
 */
final class SettingsSaveVersionTest extends WP_UnitTestCase {

	private const AUTOMATIC = 'Recorded automatically: the terms source changed outside the settings screen.';

	/**
	 * Installs the schema, signs in as manager user 1.
	 */
	public function set_up(): void {
		parent::set_up();
		Migrator::activate();
		update_option( OptionKeys::MANAGERS, array( 1 ) );
		wp_set_current_user( 1 );
	}

	/**
	 * Clears the request globals and removes the test filters.
	 */
	public function tear_down(): void {
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
		remove_all_filters( 'wp_redirect' );
		remove_all_filters( 'mmwp_terms_content_source' );
		remove_all_filters( 'mmwp_terms_version_meta' );
		parent::tear_down();
	}

	/**
	 * A changed settings save archives one version with the typed summary and date.
	 */
	public function test_second_publication_from_settings_keeps_admin_metadata(): void {
		$this->save_settings( '<p>Terms one.</p>', 'First.' );
		$first = $this->versions()->active();
		$this->assertNotNull( $first );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$user    = get_user_by( 'id', $user_id );
		$this->assertNotNull( ( new AcceptanceService() )->record_acceptance( $user ) );

		$this->save_settings( '<p>Terms two.</p>', 'We now charge for widgets.', 30 );

		$this->assertSame( 2, $this->versions()->count_all() );
		$active = $this->versions()->active();
		$this->assertNotNull( $active );
		$this->assertNotSame( $first->id, $active->id );
		$this->assertSame( 'settings', $active->source );
		$this->assertSame( 'We now charge for widgets.', $active->change_summary );
		$expected_date = gmdate( 'Y-m-d', strtotime( '+30 days' ) );
		$this->assertSame( $expected_date, $active->effective_date );

		wp_set_current_user( $user_id );
		ob_start();
		( new PopupRenderer( new AcceptanceService() ) )->maybe_render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'We now charge for widgets.', $html );
		$this->assertStringContainsString( wp_date( (string) get_option( 'date_format' ), strtotime( $expected_date . ' 00:00:00 UTC' ) ), $html );
		$this->assertStringNotContainsString( self::AUTOMATIC, $html );
	}

	/**
	 * A change picked up from the content source filter stays an automatic version.
	 */
	public function test_filter_change_picked_up_by_hash_watcher_is_automatic(): void {
		$this->save_settings( '<p>Terms one.</p>', 'First.' );

		add_filter(
			'mmwp_terms_content_source',
			static function () {
				return '<p>Terms from the CMS.</p>';
			}
		);

		( new HashWatcher( new AcceptanceService() ) )->check();

		$this->assertSame( 2, $this->versions()->count_all() );
		$active = $this->versions()->active();
		$this->assertNotNull( $active );
		$this->assertSame( 'filter', $active->source );
		$this->assertSame( self::AUTOMATIC, $active->change_summary );
	}

	/**
	 * Re-saving unchanged text mints no version and fires no change action.
	 */
	public function test_unchanged_resave_creates_no_version(): void {
		$this->save_settings( '<p>Terms one.</p>', 'First.' );
		$changed = 0;
		add_action(
			'mmwp_terms_version_changed',
			static function () use ( &$changed ) {
				++$changed;
			}
		);

		$this->save_settings( '<p>Terms one.</p>', 'Different words.' );

		$this->assertSame( 1, $this->versions()->count_all() );
		$this->assertSame( 0, $changed );
	}

	/**
	 * The public action fires once, after archiving, and a filter number cannot cause a second version.
	 */
	public function test_version_changed_fires_once_and_filter_number_creates_no_second_version(): void {
		$this->save_settings( '<p>Terms one.</p>', 'First.' );
		$old_hash = (string) get_option( OptionKeys::CURRENT_HASH );

		add_filter(
			'mmwp_terms_version_meta',
			static function ( $meta ) {
				if ( 'filter' === ( $meta['source'] ?? '' ) ) {
					$meta['version_number'] = '9.9';
				}
				return $meta;
			}
		);

		$calls = array();
		add_action(
			'mmwp_terms_version_changed',
			function ( $from, $to ) use ( &$calls ) {
				$calls[] = array( $from, $to, $this->versions()->count_all() );
			},
			10,
			2
		);

		$this->save_settings( '<p>Terms two.</p>', 'Second.' );

		$new_hash = (string) get_option( OptionKeys::CURRENT_HASH );
		$this->assertNotSame( $old_hash, $new_hash );
		$this->assertSame( array( array( $old_hash, $new_hash, 2 ) ), $calls );
		$this->assertSame( 2, $this->versions()->count_all() );
		$active = $this->versions()->active();
		$this->assertNotNull( $active );
		$this->assertSame( 'settings', $active->source );
		$this->assertSame( 'Second.', $active->change_summary );
	}

	/**
	 * If archiving the save fails, the request does not archive the text automatically.
	 */
	public function test_failed_archive_is_not_recorded_as_automatic(): void {
		$this->save_settings( '<p>Terms one.</p>', 'First.' );
		$old_hash = (string) get_option( OptionKeys::CURRENT_HASH );

		// A number already in use makes publish() refuse and return null.
		add_filter(
			'mmwp_terms_version_meta',
			static function ( $meta ) {
				$meta['version_number'] = '1';
				return $meta;
			}
		);

		$changed = 0;
		add_action(
			'mmwp_terms_version_changed',
			static function () use ( &$changed ) {
				++$changed;
			}
		);

		$this->save_settings( '<p>Terms two.</p>', 'Second.' );

		$this->assertSame( 0, $changed );
		$this->assertSame( 1, $this->versions()->count_all() );
		$this->assertSame( $old_hash, (string) get_option( OptionKeys::CURRENT_HASH ) );
	}

	/**
	 * Drives the real SettingsPage::handle_save() with a valid nonce.
	 *
	 * @param string $content Terms text.
	 * @param string $summary Change summary.
	 * @param int    $days    Days until the terms take effect.
	 */
	private function save_settings( string $content, string $summary, int $days = 7 ): void {
		$post = array(
			'mmwp_terms_settings_nonce' => wp_create_nonce( 'mmwp_terms_save_settings' ),
			'mmwp_terms_content'        => $content,
			'mmwp_terms_change_summary' => $summary,
			'mmwp_terms_effective_days' => (string) $days,
		);

		$get      = array( 'page' => SettingsPage::PAGE_SLUG );
		$_POST    = wp_slash( $post );
		$_GET     = $get;
		$_REQUEST = wp_slash( $post ) + $get;

		add_filter(
			'wp_redirect',
			static function () {
				throw new RuntimeException( 'redirected' );
			}
		);

		$archive = ( new ReflectionClass( TermsPdfArchive::class ) )->newInstanceWithoutConstructor();
		$page    = new SettingsPage( new AcceptanceService(), $archive, new ManagerAccess() );

		try {
			$page->handle_save();
			$this->fail( 'handle_save() did not redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}
	}

	/**
	 * The version repository under test.
	 */
	private function versions(): VersionRepository {
		return new VersionRepository();
	}
}
