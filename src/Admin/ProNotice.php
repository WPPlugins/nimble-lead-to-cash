<?php
/**
 * Beskeden om at Pro findes.
 *
 * Det her er det eneste salgsfremstoed i den gratis pakke, og det er bygget
 * efter WordPress.org's retningslinjer for netop det:
 *
 *   - Den vises kun paa Lead to Cashs egne skaermbilleder. Ikke paa
 *     Kontrolpanelet, ikke paa Indlaeg, ikke paa Plugins. Et plugin maa ikke
 *     tage admin som gidsel.
 *   - Den kan lukkes, og lukket betyder lukket. Valget gemmes pr. bruger og
 *     bliver ved med at gaelde. Plugin-teamets klager handler naesten altid om
 *     beskeder der kommer igen; derfor er standarden her at den ikke goer.
 *   - Den indeholder ingen licenskode. Den gratis pakke har hverken
 *     noeglelager, licenstjek eller noget der kan slaas fra. Den spoerger kun
 *     om Pro-tillaegget er aktivt, og tier hvis det er.
 *
 * Perioden kan saettes med filteret, hvis beskeden en dag skal vende tilbage.
 * 0 betyder aldrig, og det er med vilje det den staar paa.
 *
 * @package NimblePlugins\LeadToCash
 */

declare( strict_types=1 );

namespace NimblePlugins\LeadToCash\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProNotice {

	private const META  = 'nimble_ltc_pro_notice_dismissed_at';
	private const NONCE = 'nimble_ltc_dismiss_pro_notice';

	/** Produktsiden, hvor en licens kan koebes. */
	private const BUY_URL = 'https://nimbleplugins.com/lead-to-cash/';

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'wp_ajax_nimble_ltc_dismiss_pro_notice', array( $this, 'dismiss' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/** Kun paa pluginnets egne skaerme, og kun naar der er noget at fortaelle. */
	private function should_show(): bool {
		if ( (bool) apply_filters( 'nimble_ltc_pro_active', false ) ) {
			return false;
		}
		if ( ! current_user_can( 'nimble_ltc_manage' ) ) {
			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! str_contains( (string) $screen->id, 'nimbleplugins-lead-to-cash' ) ) {
			return false;
		}

		return ! $this->dismissed();
	}

	private function dismissed(): bool {
		$at = (int) get_user_meta( get_current_user_id(), self::META, true );
		if ( $at <= 0 ) {
			return false;
		}

		/** Hvor laenge en lukning gaelder. 0 = for altid. */
		$snooze = (int) apply_filters( 'nimble_ltc_pro_notice_snooze', 0 );

		return $snooze <= 0 || ( time() - $at ) < $snooze;
	}

	public function assets( string $hook ): void {
		unset( $hook );
		if ( ! $this->should_show() ) {
			return;
		}
		wp_enqueue_script(
			'nimble-ltc-pro-notice',
			NIMBLE_LTC_URL . 'assets/js/pro-notice.js',
			array(),
			NIMBLE_LTC_VERSION,
			true
		);
		wp_localize_script(
			'nimble-ltc-pro-notice',
			'NimbleLeadToCashProNotice',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
			)
		);
	}

	public function render(): void {
		if ( ! $this->should_show() ) {
			return;
		}

		$url = (string) apply_filters( 'nimble_ltc_pro_buy_url', self::BUY_URL );
		$url = '' !== $url ? $url : self::BUY_URL;
		?>
		<div class="notice notice-info is-dismissible" id="nimble-ltc-pro-notice">
			<p>
				<strong><?php esc_html_e( 'Lead to Cash Pro', 'nimble-lead-to-cash' ); ?></strong>
				&mdash;
				<?php esc_html_e( 'Outgoing mail, accounting, payments, calendar, reviews and the automation that runs them. Lead to Cash keeps working on its own; Pro is a separate add-on.', 'nimble-lead-to-cash' ); ?>
				<a class="button button-primary" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See Pro', 'nimble-lead-to-cash' ); ?></a>
			</p>
		</div>
		<?php
	}

	/** Husk lukningen. Pr. bruger, saa den ene admins valg ikke gaelder de andre. */
	public function dismiss(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		$user = get_current_user_id();
		if ( $user <= 0 ) {
			wp_send_json_error( null, 403 );
		}

		update_user_meta( $user, self::META, time() );
		wp_send_json_success();
	}
}
