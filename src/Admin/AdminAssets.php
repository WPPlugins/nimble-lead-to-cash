<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Admin;

final class AdminAssets {

	/**
	 * Skærmene dette plugin selv registrerer.
	 *
	 * Listen havde tre navne mere - en licensfane og to skærme fra tillægget.
	 * De hører ikke til her: et plugin skal ikke holde plads åben til sider,
	 * det ikke har. Et tillæg lægger sine egne skærme i filteret nedenfor og
	 * får den samme stil.
	 *
	 * @var string[]
	 */
	private const SCREENS = array(
		'toplevel_page_nimbleplugins-lead-to-cash',
		'lead-to-cash_page_nimble-ltc-users',
	);

	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue( string $hookSuffix ): void {
		/** @var string[] $screens */
		$screens = (array) apply_filters( 'nimble_ltc_admin_screens', self::SCREENS );
		if ( ! in_array( $hookSuffix, $screens, true ) ) {
			return;
		}
		wp_enqueue_style(
			'nimble-ltc-admin',
			NIMBLE_LTC_URL . 'admin/admin.css',
			array(),
			NIMBLE_LTC_VERSION
		);
		wp_enqueue_script(
			'nimble-ltc-admin',
			NIMBLE_LTC_URL . 'admin/admin.js',
			array(),
			NIMBLE_LTC_VERSION,
			true
		);
	}
}
