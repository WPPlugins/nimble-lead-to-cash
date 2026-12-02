<?php
/**
 * Plugin Name: Nimble Lead to Cash
 * Plugin URI: https://nimbleplugins.com/lead-to-cash/
 * Description: Turn WordPress enquiries into customers with a simple, self-hosted sales pipeline.
 * Version: 1.48.1
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: NimblePlugins
 * Author URI: https://nimbleplugins.com/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: nimble-lead-to-cash
 * Domain Path: /languages
 *
 * @package NimblePluginsLeadToCash
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'NIMBLE_LTC_VERSION', '1.48.1' );
define( 'NIMBLE_LTC_DB_VERSION', '0.9.5' );
define( 'NIMBLE_LTC_PRODUCT_ID', 'nimbleplugins-lead-to-cash' );
/*
 * The app's own URL.
 *
 * Overridable from wp-config.php. A site may already have a page at
 * /lead-to-cash/ - a product page, a landing page - and activation refuses in
 * that case rather than fight it for the URL. Until now the only way out was
 * renaming the existing page, which is not a reasonable thing to ask of a site
 * that had the URL first.
 *
 * Pro derives the PWA's id, start_url, scope and Service-Worker-Allowed header
 * from this same constant, so an override carries all the way through.
 *
 * Changing it on an existing install needs a permalink flush, and the PWA
 * changes scope, so installed app shortcuts must be re-added.
 */
if ( ! defined( 'NIMBLE_LTC_APP_SLUG' ) ) {
	define( 'NIMBLE_LTC_APP_SLUG', 'lead-to-cash' );
}
define( 'NIMBLE_LTC_FILE', __FILE__ );
define( 'NIMBLE_LTC_DIR', plugin_dir_path( __FILE__ ) );
define( 'NIMBLE_LTC_URL', plugin_dir_url( __FILE__ ) );
if ( ! defined( 'NIMBLE_LTC_BRAND_URL' ) ) {
	define( 'NIMBLE_LTC_BRAND_URL', 'https://nimbleplugins.com/' );
}


/**
 * One invoice, decrypted, for an add-on that has business with it.
 *
 * Add-ons have been reaching for InvoiceRepository directly, which means
 * knowing how to build it - three collaborators, in the right order - and
 * breaking quietly the day that changes. This is the supported way in, and
 * the only thing Lead to Cash promises about it: a public id goes in, the
 * invoice comes out, and an empty array means there is no such invoice.
 *
 * It decrypts, so it is for server-side callers with a reason. It performs
 * no capability check of its own - the caller is code in the same process,
 * not a request - and must therefore not be wired straight to anything a
 * visitor can reach.
 *
 * @return array<string,mixed>
 */
function nimble_ltc_get_invoice( string $public_id ): array {
	static $repository = null;
	if ( $public_id === '' ) {
		return array();
	}
	try {
		if ( $repository === null ) {
			$crypto     = new NimblePlugins\LeadToCash\Services\Crypto();
			$repository = new NimblePlugins\LeadToCash\Repositories\InvoiceRepository(
				$crypto,
				new NimblePlugins\LeadToCash\Repositories\EventRepository( $crypto ),
				new NimblePlugins\LeadToCash\Services\CompanySettings()
			);
		}
		return $repository->getByPublicId( $public_id );
	} catch ( \Throwable $e ) {
		return array();
	}
}

/**
 * Register the Lead to Cash administration menu.
 */
function nimble_ltc_register_menu(): void {
	add_menu_page(
		'Lead to Cash',
		'Lead to Cash',
		'nimble_ltc_access',
		'nimbleplugins-lead-to-cash',
		'nimble_ltc_render_menu',
		'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCIgd2lkdGg9IjIwIiBoZWlnaHQ9IjIwIj48aW1hZ2UgaHJlZj0iZGF0YTppbWFnZS9wbmc7YmFzZTY0LGlWQk9SdzBLR2dvQUFBQU5TVWhFVWdBQUFDZ0FBQUFvQ0FZQUFBQ00vcmh0QUFBTVpVbEVRVlI0MnUyWWE0eGQxMVhIZjJ1ZjEzM05uVHR2MjJNN1R1SkgvRWlhRUtkdElLcVRWRkRhSXRIU2psTWl3UWVLS0ZVL2dOb0dCSlV5bnFSQVFlRlJpYWdJV2lvS0NKaEphV2twU0FsSkdWSUNSSW5TNERpT1Evd2MyL08rTS9kOVhuc3ZQc3lFcEhtVVZFVUtIN3Frb3lNZDZlejlPLysxOXpwNy9lRUg4ZjJGL0gvaFVKUmpJQno1WndPM2N2Qmo2TVJSM0p2SXBESTlvZDcwdEhyZlRhWTNSY0ZKMU54anhLbDdDZUwrc2Rib1NzWHNhTlhrcXBYSTdDM3ZZLy80aGVZdWVUUGdwaEFIY00vN09qOVZIUEUrMkdsenFObVE4Y1RKWUhzMVlDR0ZHeVVoT3RuQ2YzMzVNU2NPSUFjUG9pOCtuUUVPVEtEUEhrVU9MQ0hNNGw2YzdBM0JUYXFadWtmY1BUdFg5bSsvcysrUGszSjR5K0paYURWQWt4eDdubXoxc25WWHUxVU5ZMS9PKzFYN0tnV25KNmE5Tzc1ODFPb2JuSFppUXIyWkdiRnZTRGtqN3RPRjl2WFJCNk1IMmVtUExENmR4bVpGeEV1US9LTEl5akl5SW5XR25YRGVETEpjc2JsODUyVFQzc3pNVVF2UGhKKzRidmU3Qm5icTI0TlF0bHVuNVRRbHNBaysxdEJlMWJhZnV1TzFTL2tEbjJwWG41dWNWRE0xOWQyVVZGR0ZZM0tpWEh6M25pZnFZK0UrWGtoN1VZZEFXZ0tMUXRLQ1FhbFRVTWNTTmVZQ1QzcWptc2tybGJqdlJ4WitkTzlFLys4UDdDc2M5SXVRNU5CcVFhTUI3U2FzTGtLcEROZGVCODg4bE1lTEQyYjMvdGJKMG05T1Q2aDM5SFdVbkR5aS90U3M1Ris4dnZkaCs1N0M1NStmVFh0OUt4S1lwdUt2QzE0UCttUVoxTEpHalJVaTVzb2k3TkRjZnpuY1BYZm9UOVFPOGRYVkNHOTVMb3U5ME5GckdKcnJTS2NCaldVWTNRN1gzb0JlUHF2YTlJMmY3eWoreG1UYUNZL095TEVYUVY0SmVPeGo2TlFzaE9QYzJseEh5eGN4aFE2RVRTRktvY3dTVmxNYVZNanhpWTJRbGFBeUtPb3JLaktOKzdXZjA1SHp6NS85MDI4K2R0dzBGL3ZpZ3p0djhhKytQU0x1VDZoZk5QUWFVSzFCdFF6Zm1sR1N1aUNwMDY3TDQ3Ulltcnh2ZCt1L1Bqa3JmL2xha0RNekcvZDBXYXVkSnRKWEY4b3hGRE1oWkFsTGp4NGxIQUVwaHRpQWxxQThwdUlmQXcrUlBOcTErcjdhdWFkSEJ2aGFiTG5rbjNwaE8vSDV1eGw3L3hXMGs1aWs1UkY2OE5UWG9PU0VvaWpHaWhTczgxYlRQQXRzNFF0L2RFM2p6Qy9PeXIrOU10MHpMNjdFaGpWaER1VzJVbEdqSG11UzB5Q25pR0t3K0NSaVNBSW9iWUZkQjBUTmk0TkVpKzZhSWZicnVOekdOamxNMlZ6bVF2WkxQUDMxZWJKZWdWYkRNZitVRUY5UzdDTFlSY0hVbFdBTnFTWk9sMklUWEl5TEQzemw2dFVkUjJmRVR2TFMyQytHVFhJcE5LQ21TaVJkY1N6akVCUndDQTVEWmlBTllIQW43RDdFUzNVd3ZjSWJOS2ZHcGFwWDRFaFF6Vm1WcDJuMlBzWGN2MzZPMHFpUFhiTWdndE9OdjZmNFlBU0tSa3dpTnIyVUJ0dEsxZkxmWHRoKzRSMDdMNUlvS29Mb2dRT2J0VFMybEh0UXdkRm1IVWNDbEZFTWlrKytDWmg0VUJ5QlhoMHhCeWMyWGg1NXJ4bjErZ29FakVsTnhtV0FiUXpvTlZUbEhIUStRN2JpWVR4RjJrclFVL3l1dzdRdHB1UHd1MHExaTI5N1dYeHVMVHI4bGVMSW54dkVIVHVDcDZnd3RabmlIbExLSUNRbnA0bHVjZ3NDR0p3SXVZRDJ3ZnhKZVBLYmlwbVkzamd4bE45U0dLN2VrT0ZSbFlvTTZ5RGJHR0lML2JxUGtqeE0xdm9iMUl0RUEwZmtsTkJad2p3bnlqSUtTVTZVT2tZdGZxdVh4YWZYQ2grNGYwL25kNmRtSlQ5MkJPOS9xbUdTbThncWhoeXJDYnFKcUJnRWc2aVFlTkRmaHVRNTZQVlFJeUlLVHdTZHBobUtmOGluVUZSQzEwZWZERERBS0lPTVVOV3JLZkY1bW8zSDZWVUxaTVlTNHZESjhNa0lYRWJSWmhSengxWlZiNzZaeDg4MVN4Ly9rOTNOajA3TlNzNkJqYVZrOHR3RUxrUEljR1JZTnZhUmg4SERrSWd3bEFzNzFnQUZkWUlCK0lXZjN0cWZkOXhBcTIySUQ1UWtFcUZJaFNvRDFCaGhnRkVxREZKMWY2Q1gyZ3V5UEZEU0dNRVR4ZE1jajR4UWM0b3VwNXdqVzBXOUM0MDhmYnBidlAvUDlqVGVNL1dzcEtvcW5zc3dKT1FrV0JJY0ZvUGlvWURIRmhVT1pyb2h1UU4xS2daZ2RIdGxJT2xKbjEyMDFrcVZkTENmVUlWSWl2VFJSNDFCK3RuR2tNRDI1Qy95YzRrTEZxb1JpWVlnZ21BUkxLRTZJaHlsSE5saWxMbXVzWSs3MGwvTjdGNjdRVVJVTkEweWJkR2xTVXlYbkJnbHd5QlV5ZGxMUm9EZ0NYZ09WRGZMakdndzZucEJRQk1iTkhKUlJsRnZrRkNoU0ZrcTlGR2pwdjE2bFgrZHVIclFYci8zaEFUK2ZMSGdVbzF3WWpZK21aeEFMUVdVb2hNelpKeTk1THpxWS8yVnI5N0hjOE8rZE5zSkRScXNrdEFocFlOaThVam9aNTBBMUVNSkZZd0RsK3ZHMmtpdGp1WTlRVnFvMXdPdmF5bTRLN0d5VHFwdHlwU3hwTlFRVzlVOS9iUGt2N08xa1JhQy92QXVVbzNIcmZGOVVnd0txbmlxK0U0cHFIZ2xteWNMcFdCbitKTTdwOHQvOTJpVWVGWmJ0aWs5MmhSeEZHbWpkTEdNSUtpRVFLQWJDcnBzc3c3R1BiT2wxQUt2alVvc2VLbFNWS0hNSVpSMWJaTkpoWnFXaUtnd3BwOWxkSEFCZmpWcXB6Zm5RWGlMczVwc3hYZ2VGc05HblJRRjQ1UUNlTTFtbXVsYmk3Y0Y3NzZlRS8vNHBUd3d6bGdISlJJc0dRT01rbE5EU1FrSmlJREFRVzQzcTMwZXMxVWI0UFVFaVNHMFFvaWxRc1J1RGxPbW9pVks5RE1va2RRNEN3WkVyYzAvdE9UbDgyZEdnMkFPMzdVbHBDcytLWUlxaUFNdmgxSXFNdmRVbXBaK1pqUWZ2ZjBtNXR4cFZzdzhpMXlnd1JveEhYcTB5WW1KZ0FJUVdwQnNjeGVuSGRrbUxUQUpCQmxFS0NHQ1IwWS9BK3psSmtyMFVhRkdSRTFqeUFDNVNQbFNNOGsrdEJJNVhiblM0NXdhYllxaEMyUU9KQU0vZ1RBR2YwWE1JMTlPS2IvckNQN3dFVmIxZWRabGpTWnJ0RmluUjR1RUhnR09JbERJd2NXNkNkalNiVFRCaTVFb2d3Z0lnUUJCeUJoZ2lPM3NwVUFGOFlyYUszWUI5QUFhcnVTbGYxbXVwNy9jR2ZUQzdLRFlzdzZhbnRBRE5OLzRhTDhMVVF6SmNlRS9QcGV4VUxtVFhHNm1vM09zczBhZEZkcXMwYVdKa0ZKQktGbkJ6MFFOcUdqWEcvUGFFR1pJcEVvQkNJQUFneVdselNwRGpGTmhYQklQaWtPYmgxeklqNkQreFU3NUQ1OC9uWHl4dk44dkJOZVJYOGlGbm9GTU53QzlEZ1NyTUh3WnhwY2RXNWFzTHZFckdLNmh6aGxXV0dTRkJacXNrTktpQXZRN0NITXdjS0ljOW5RdzZDaEJybEpRQ0ZFaVBESVNHaXdURUFJZUhTbzB5NTZybHJzS2NBeDBGdXpFaEhvWDFpOTg5T1RKOVBHYlBoQVVvbjFxbDNNa0UxQzNrZUtST2d4MW9UODJ2Q1hONVcwbUpKWkpoRUdXT2NzcVM5UlpwRTJkSWprRFRnZ3lWYk4veTdhaFFrTE5qM09OY2lGQUNmQko2YkhHSEFFZUhrVTZ3SXFucE1Ob2YwLzE1YWJBekF3S2U1UGpKN3AzUFBKUXZuTGRlejIvM1lkdHVZM05NcFFyQTZyVW5ESnNsZjdjY0xPTjlURDkyaS8zNHZDWTV3eEx6Rk5uSGtlSFFhQ1lvMmFzTDlwU3lPZ0xZMnpnVkVJQ2NybzBPVXVBUjBRZktUNnJ3SHhWU1BlSWpIUmYxZjg3VUM5aDROdy9mU3UvODVHSGtKRWJoYnBEUzV1N3NnaFVnWDZVUVN3VlJkNnVQUTdydU81bGlnNXRMdkk4Qzh5eHhnSVZuSVJkd1F5RmpCZnp3UE1UZFNFZWpnNDl6aERpVTZhR284UXljQkhvM2lnNmRvaHVjOFUyZWRWeFZDeW9qeFFmT25VOHVXdDUzZzhMV3pUUEhIaXlVUmtpTEJFWlBqRStIUXc5MlVkRERuTU5oN21iRlpZNHpiZVo0N1I2dEdUN1dyWm0rcTNzS3NaQ2FIMFZlampPVWlDaWoyRU1WZXFJem9FN05TSnBZYTluN0wrbkQ5N0YxczcwWDZzbmlMNENNaitpNnE5SjZmZTZwK0l2alVsUWJFZGtSc0dnQ0JtV0hqbHRFcHJFck5PbHdRQUx2SlViK0dIdXBZN2hKSS9aQlM2S0ordmY4Q3U0WFlVZUNCMEtjbDVyV3RFeWc1cFQxZ3Q0NWdWRGNISFFTUGxhUXYvaDlSUDIxTUt2cTZvY2syUDZXaTNtTE5nSlZlOXh6bjFrZkhIcnZuSTFlbHM3bzd2VmRVTkhnaVBldkJKQUNZZ0lDQ2hJaC8xNkNPRXorVWx6cWZDb1Y1d2Y4cmQ5MmcveVlFZWhHK2Nqekx1S2p2bVdFZStDZ2NzQ2wwMUNPK3lzRFVUcDZSMG5tdjh3dlBqM256MHFuNmgvV0ZTbW1IS3Y1NlFkUVBVQnJveWJUdCsvcFhGMmR0R0VlODVKTGRtbG9vb1Z4MGJUdHdGWEphSEtlUTMwSENuMVFxRlFjVnZiMjB4eXgyUlBMc25ranM2Wm0xWktWK1pleHBMTjBqWHRuZXRvNnoreG5TYzh2ZnpFVmZhWlozK1dqOC9ycGcybHV0Rm52RkdUNk9lWjI3NUg2bC9veXRDUGxYV01VYldFWkJnTVVLQmhESE1sV053T3BWRW9ubDU3Y25qcDJ4LzVaSGI3a3hPb0ovZFhtbDhmTk5rTHphaitXTkk3Zlh4TCs4ZlBISVgwTzBVeFRMN2pZZi9ZN0szMmpjQzkyc2tTZnB2bU81dkU3OHp4cmpDWVNFQlNoRGdJTlJzbEt3OXpxYi91SHIxNzd2RnZDTGZsRTZnM3crdDRQaE9vTjRuNjAweHZORDNmajAySmluNlBQdVRMVzFZQmxVbndEb0tlQUozYVVFai9yMzNCQ2RRN0FITHd0Y2FlZ0JOTHlMT3o2QXc0dm9jcy9TRCt0L2h2ZjhadFVPUDZpa3NBQUFBQVNVVk9SSzVDWUlJPSIgeD0iMCIgeT0iMCIgd2lkdGg9IjIwIiBoZWlnaHQ9IjIwIi8+PC9zdmc+',
		58
	);
}

/**
 * Render the administration menu landing page.
 */
function nimble_ltc_render_menu(): void {
	if ( ! current_user_can( 'nimble_ltc_access' ) ) {
		wp_die( esc_html__( 'Access denied.', 'nimble-lead-to-cash' ) );
	}

	/*
	 * The Overview submenu uses the same slug and owns the page output.
	 * Keep the top-level callback intentionally empty so WordPress does
	 * not render a second unbranded landing block above Overview.
	 */
}
add_action( 'admin_menu', 'nimble_ltc_register_menu', 5 );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'NimblePlugins\\LeadToCash\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = NIMBLE_LTC_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);


register_activation_hook( __FILE__, array( 'NimblePlugins\\LeadToCash\\Database\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'NimblePlugins\\LeadToCash\\Database\\Installer', 'deactivate' ) );

/*
 * Interface language follows the LTC hierarchy (backend = WordPress or its
 * override; frontend = per-user or backend) rather than the raw site locale.
 * Overriding the .mo path per request works for both explicit and just-in-time
 * textdomain loading, across WordPress versions.
 */
add_filter(
	'load_textdomain_mofile',
	static function ( string $mofile, string $domain ): string {
		if ( 'nimble-lead-to-cash' !== $domain ) {
			return $mofile;
		}
		$locale = NimblePlugins\LeadToCash\Localization\Locale::forContext();

		/*
		 * A catalog installed by WordPress itself wins. Translations from
		 * translate.wordpress.org land in WP_LANG_DIR and are kept current
		 * without a plugin release; pointing unconditionally at our own
		 * languages/ directory would make the plugin ignore them. No catalog
		 * is bundled any more - the directory asks that translations come
		 * from translate.wordpress.org - so the second path is only a seam
		 * for a catalog dropped in by hand. Missing, WordPress simply loads
		 * nothing and the source language shows.
		 */
		$installed = trailingslashit( (string) WP_LANG_DIR ) . 'plugins/nimble-lead-to-cash-' . $locale . '.mo';
		if ( is_readable( $installed ) ) {
			return $installed;
		}

		// English is the source language (no .mo); Danish loads its catalog.
		return trailingslashit( dirname( NIMBLE_LTC_FILE ) ) . 'languages/nimble-lead-to-cash-' . $locale . '.mo';
	},
	10,
	2
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Lead to Cash by NimblePlugins requires PHP 8.1 or newer.', 'nimble-lead-to-cash' ) . '</p></div>';
				}
			);
			return;
		}

		( new NimblePlugins\LeadToCash\Plugin() )->boot();
	},
	10
);
