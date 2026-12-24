<?php
/**
 * Cookie consent on the website: listed scripts and frames leave the server switched off, the banner, and consent.js,
 * which switches on what the visitor allows. The settings page is ../cookie-banner.php.
 *
 * Rule: nothing in the HTML depends on the visitor's choice, so a page cache can keep the page for everybody.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SNN_Cookie_Consent {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'buffer' ), 0 );
		add_action( 'wp_head', array( __CLASS__, 'head' ), -100 );
		// The names and priorities of the first version, so that remove_action() in a snippet keeps working.
		add_action( 'wp_footer', 'snn_output_cookie_banner' );
		add_action( 'wp_head', 'snn_output_script_blocker', 2 );
		add_action( 'wp_footer', 'snn_output_service_scripts', 99 );
		add_action( 'wp_footer', 'snn_output_banner_js', 100 );
		add_action( 'wp_footer', 'snn_output_custom_css', 999 );
	}

	/** Whether a snippet has taken out one of the old actions: 'script_blocker' (wp_head), 'service_scripts', 'banner_js'. */
	private static function removed( $part ) {
		return false === has_action( 'script_blocker' === $part ? 'wp_head' : 'wp_footer', 'snn_output_' . $part );
	}

	/** The kinds of services, in the order of the banner. */
	public static function kinds() {
		return array(
			'necessary'  => __( 'Necessary', 'snn' ),
			'functional' => __( 'Functional', 'snn' ),
			'statistics' => __( 'Statistics', 'snn' ),
			'marketing'  => __( 'Marketing', 'snn' ),
		);
	}

	/** The kind of a service or a listed script: the saved one, or for older entries a guess from name and code. */
	public static function kind( $row ) {
		$row = (array) $row;
		if ( isset( self::kinds()[ $row['kind'] ?? '' ] ) ) {
			return $row['kind'];
		}
		if ( 'yes' === ( $row['mandatory'] ?? '' ) ) {
			return 'necessary';
		}
		$text = strtolower( ( $row['script'] ?? '' ) . ' ' . ( $row['url'] ?? '' ) . ' ' . ( $row['name'] ?? '' ) );
		if ( preg_match( '/fbq|facebook|connect\.|doubleclick|googlead|google ads|adservice|["\'=]aw-|tiktok|linkedin|snap\.licdn|pinterest|bat\.bing|hubspot|marketing|advert/', $text ) ) {
			return 'marketing';
		}
		if ( preg_match( '/googletagmanager|google-analytics|gtag|analytics|clarity|matomo|piwik|hotjar|plausible|statisti/', $text ) ) {
			return 'statistics';
		}
		return 'functional';
	}

	/** Everything a visitor can decide about, plus the necessary services: k (key), kind, name, text and url or code + pos. */
	public static function items() {
		$options = (array) get_option( SNN_OPTIONS );
		$items   = array();
		$silent  = self::silent();
		foreach ( (array) ( $options['snn_cookie_settings_services'] ?? array() ) as $row ) {
			if ( $silent || self::removed( 'service_scripts' ) || ! is_array( $row ) || '' === trim( $row['script'] ?? '' ) ) {
				continue;
			}
			$kind    = self::kind( $row );
			$items[] = array( 'k' => self::key( $kind, $row['script'] ), 'kind' => $kind, 'name' => $row['name'] ?? '', 'text' => $row['description'] ?? '', 'code' => $row['script'], 'pos' => $row['position'] ?? 'body_bottom' );
		}
		foreach ( (array) ( $options['snn_cookie_settings_blocked_scripts'] ?? array() ) as $row ) {
			$row = is_array( $row ) ? $row : array( 'url' => $row ); // The first version kept only the address.
			if ( empty( $row['url'] ) || self::removed( 'script_blocker' ) || 'necessary' === self::kind( $row ) ) {
				continue;
			}
			$kind    = self::kind( $row );
			$items[] = array( 'k' => self::key( $kind, $row['url'] ), 'kind' => $kind, 'name' => ! empty( $row['name'] ) ? $row['name'] : (string) wp_parse_url( $row['url'], PHP_URL_HOST ), 'text' => $row['description'] ?? '', 'url' => $row['url'] );
		}
		// Google or Clarity put in elsewhere, with nothing listed here: the visitor decides about the two kinds.
		if ( ! $silent && ! array_filter( $items, fn( $i ) => 'necessary' !== $i['kind'] ) && ( self::on( 'enable_ga_consent' ) || self::on( 'enable_clarity_consent' ) ) ) {
			foreach ( array( 'statistics', 'marketing' ) as $kind ) {
				$items[] = array( 'k' => $kind, 'kind' => $kind, 'name' => self::kinds()[ $kind ], 'text' => '' );
			}
		}
		return $items;
	}

	/** The key a choice is stored under: made from what runs and its kind, so it survives moving and renaming. */
	private static function key( $kind, $what ) {
		return substr( md5( $kind . '|' . trim( $what ) ), 0, 10 );
	}

	public static function on( $name ) {
		return 'yes' === ( ( (array) get_option( SNN_OPTIONS ) )[ 'snn_cookie_settings_' . $name ] ?? '' );
	}

	/** "Disable scripts for logged-in users": the services do not run for them. Listed scripts still wait for a yes. */
	private static function silent() {
		return is_user_logged_in() && self::on( 'disable_scripts_for_logged_in' );
	}

	/** The Bricks builder: its canvas needs its scripts as they are, and no banner. */
	private static function builder() {
		return function_exists( 'bricks_is_builder' ) && bricks_is_builder();
	}

	/* Switched off on the server */

	public static function buffer() {
		if ( is_feed() || is_robots() || is_trackback() || ! snn_is_cookie_banner_enabled() || self::builder() ) {
			return;
		}
		$listed = array_values( array_filter( self::items(), fn( $i ) => ! empty( $i['url'] ) ) );
		if ( $listed ) {
			ob_start( fn( $html ) => self::removed( 'script_blocker' ) || self::removed( 'banner_js' ) ? $html : self::switch_off( $html, $listed ) );
		}
	}

	/** Listed scripts become text/plain and listed frames lose their address: the browser asks nobody for them. */
	public static function switch_off( $html, array $listed ) {
		if ( ! is_string( $html ) || ( false === stripos( $html, '<script' ) && false === stripos( $html, '<iframe' ) ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( 'LINK' === $tag ) {
				if ( preg_match( '/preload|prefetch|preconnect/i', (string) $tags->get_attribute( 'rel' ) ) && self::match( $tags->get_attribute( 'href' ), $listed, true ) ) {
					$tags->remove_attribute( 'href' );
				}
				continue;
			}
			if ( 'SCRIPT' !== $tag && 'IFRAME' !== $tag ) {
				continue;
			}
			foreach ( array( 'src', 'data-src', 'data-lazy-src', 'data-litespeed-src' ) as $name ) {
				$src  = $tags->get_attribute( $name );
				$keys = self::match( $src, $listed );
				if ( ! $keys ) {
					continue;
				}
				$tags->set_attribute( 'data-snn-consent', implode( ' ', $keys ) );
				if ( 'SCRIPT' === $tag ) {
					$tags->set_attribute( 'data-snn-type', (string) $tags->get_attribute( 'type' ) );
					$tags->set_attribute( 'type', 'text/plain' );
					$tags->set_attribute( 'src', $src );
				} else {
					$tags->set_attribute( 'data-snn-src', $src );
					$tags->remove_attribute( 'src' );
				}
				if ( 'src' !== $name ) {
					$tags->remove_attribute( $name );
				}
				break;
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * The keys of the listed services an address belongs to. The whole address first (gtag/js?id=A and ?id=B are two
	 * services), then without what follows the "?". $host: the same server is enough (preconnect).
	 */
	public static function match( $url, array $listed, $host = false ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return array();
		}
		if ( '/' === $url[0] && '/' !== ( $url[1] ?? '' ) ) {
			$home = wp_parse_url( home_url() );
			$url  = '//' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $url;
		}
		$plain = fn( $u ) => preg_replace( '~^(https?:)?//(www\.)?~i', '', html_entity_decode( $u ) );
		$path  = fn( $u ) => preg_split( '/[?#]/', $u )[0];
		$full  = $plain( $url );
		$exact = array();
		$loose = array();
		foreach ( $listed as $item ) {
			$want = $plain( $item['url'] );
			if ( 0 === strpos( $full, $want ) ) {
				$exact[] = $item['k'];
			} elseif ( 0 === strpos( $path( $full ), $path( $want ) ) || ( $host && rtrim( $full, '/' ) === strtok( $want, '/' ) ) ) {
				$loose[] = $item['k'];
			}
		}
		return $exact ? $exact : $loose;
	}

	/* In the head: the settings and consent.js, before any other script */

	public static function head() {
		if ( self::removed( 'banner_js' ) || ! snn_is_cookie_banner_enabled() || self::builder() ) {
			return;
		}
		$options = (array) get_option( SNN_OPTIONS );
		$items   = array();
		foreach ( self::items() as $item ) {
			unset( $item['name'], $item['text'] );
			$items[] = $item;
		}
		$frame = trim( $options['snn_cookie_settings_iframe_block_text'] ?? '' );
		$data  = array(
			'items'   => $items,
			'google'  => self::on( 'enable_ga_consent' ),
			'clarity' => self::on( 'enable_clarity_consent' ),
			'path'    => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
			'text'    => array(
				'frame' => '' !== $frame ? $frame : __( 'Please accept cookies to see the contents of this iframe.', 'snn' ),
				'allow' => __( 'Allow and show', 'snn' ),
			),
		);
		echo '<script id="snn-consent">window.snnConsentData=' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . ";\n" . file_get_contents( __DIR__ . '/consent.js' ) . "</script>\n"; // phpcs:ignore
	}

	/* The banner */

	/** A text of the settings. The old default "Accept" is shown as "Accept all": that is what the button does. */
	private static function text( $name, $default ) {
		$text = trim( (string) ( ( (array) get_option( SNN_OPTIONS ) )[ 'snn_cookie_settings_' . $name ] ?? '' ) );
		if ( 'accept_button' === $name && in_array( $text, array( 'Accept', 'Akzeptieren' ), true ) ) {
			return 'Accept' === $text ? $default : 'Alle akzeptieren';
		}
		return '' !== $text ? $text : $default;
	}

	public static function banner() {
		if ( ! snn_is_cookie_banner_enabled() || self::builder() || ( self::silent() && ! self::items() ) || ( is_user_logged_in() && self::on( 'disable_for_logged_in' ) ) ) {
			return;
		}
		$options  = (array) get_option( SNN_OPTIONS );
		$get      = fn( $name, $default ) => '' !== (string) ( $options[ 'snn_cookie_settings_' . $name ] ?? '' ) ? (string) $options[ 'snn_cookie_settings_' . $name ] : $default;
		$layout   = $get( 'layout', 'box' );
		$layout   = isset( snn_cookie_banner_layouts()[ $layout ] ) ? $layout : 'box';
		$position = $get( 'banner_position', 'left' );
		$overlay  = self::on( 'enable_overlay' );
		$groups   = array();
		foreach ( self::items() as $item ) {
			$groups[ $item['kind'] ][ $item['k'] ] = $item; // The same code twice is one decision.
		}
		self::css( $get, $layout, $position );
		if ( $overlay ) {
			printf( '<div id="snn-cookie-overlay" class="snn-cookie-overlay" hidden style="background-color:%s;opacity:%s"></div>', esc_attr( $get( 'overlay_color', '#000000' ) ), esc_attr( $get( 'overlay_opacity', '0.5' ) ) );
		}
		?>
		<div id="snn-cookie-banner" class="snn-cookie-banner snn-layout-<?php echo esc_attr( $layout . ' ' . $position ); ?>" role="dialog" aria-labelledby="snn-cookie-title" aria-describedby="snn-cookie-text"<?php echo $overlay ? ' aria-modal="true"' : ''; ?> tabindex="-1" hidden>
			<div id="snn-cookie-title" class="snn-preferences-title"><?php echo esc_html( self::text( 'preferences_title', __( 'Cookie Preferences', 'snn' ) ) ); ?></div>
			<div id="snn-cookie-services" class="snn-preferences-content">
				<?php foreach ( self::kinds() as $kind => $label ) : ?>
					<?php
					if ( empty( $groups[ $kind ] ) ) {
						continue;
					}
					?>
					<div class="snn-service-kind" id="snn-kind-<?php echo esc_attr( $kind ); ?>"><?php echo esc_html( $label ); ?></div>
					<ul class="snn-services-list" aria-labelledby="snn-kind-<?php echo esc_attr( $kind ); ?>">
						<?php foreach ( $groups[ $kind ] as $item ) : ?>
							<li class="snn-service-item">
								<label class="snn-switch-row">
									<span class="snn-service-name"><strong><?php echo esc_html( $item['name'] ); ?></strong></span>
									<span class="snn-switch"><input type="checkbox" role="switch" class="snn-service-toggle" data-key="<?php echo esc_attr( $item['k'] ); ?>"<?php echo 'necessary' === $kind ? ' checked disabled' : ''; ?>><span class="snn-slider"></span></span>
								</label>
								<?php if ( '' !== trim( $item['text'] ) ) : ?>
									<p class="snn-service-description-text"><?php echo esc_html( $item['text'] ); ?></p>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endforeach; ?>
			</div>
			<div id="snn-cookie-text" class="snn-banner-text"><?php echo $options['snn_cookie_settings_banner_description'] ?? ''; // phpcs:ignore -- written by an administrator ?></div>
			<div class="snn-banner-buttons">
				<button type="button" class="snn-button snn-accept"><?php echo esc_html( self::text( 'accept_button', __( 'Accept all', 'snn' ) ) ); ?></button>
				<button type="button" class="snn-button snn-save"><?php echo esc_html( self::text( 'save_button', __( 'Save my choice', 'snn' ) ) ); ?></button>
				<button type="button" class="snn-button snn-deny"><?php echo esc_html( self::text( 'deny_button', __( 'Deny', 'snn' ) ) ); ?></button>
				<button type="button" class="snn-button snn-preferences" aria-expanded="false" aria-controls="snn-cookie-services"><?php echo esc_html( self::text( 'preferences_button', __( 'Preferences', 'snn' ) ) ); ?></button>
			</div>
			<?php if ( self::on( 'enable_legal_text' ) ) : ?>
				<div class="snn-legal-text"><?php echo $options['snn_cookie_settings_additional_description'] ?? ''; // phpcs:ignore ?></div>
			<?php endif; ?>
		</div>
		<?php
		if ( self::on( 'show_link' ) ) {
			printf( '<button type="button" id="snn-cookie-link" class="snn-cookie-change snn-cookie-link" hidden>%s</button>', esc_html( self::text( 'link_text', __( 'Cookie settings', 'snn' ) ) ) );
		}
	}

	/** The look: the same rules as before, with the values of the settings. */
	private static function css( callable $get, $layout, $position ) {
		$vertical = $get( 'banner_vertical_position', 'bottom' );
		$width    = (int) $get( 'banner_width', '400' );
		$bg       = $get( 'banner_bg_color', '#333333' );
		$opacity  = (float) $get( 'banner_bg_opacity', '1' );
		$bg       = $opacity < 1 ? snn_cookie_hex_to_rgba( $bg, $opacity ) : $bg;
		$blur     = absint( $get( 'banner_blur', '0' ) );
		$button   = $get( 'button_bg_color', '#555555' );
		$css      = '.snn-cookie-banner[hidden],.snn-cookie-overlay[hidden],.snn-cookie-link[hidden]{display:none!important}'
			. '.snn-cookie-overlay{position:fixed;inset:0;z-index:9998}'
			. '.snn-cookie-banner{position:fixed;width:' . $width . 'px;z-index:9999;padding:20px;background:' . $bg . ';' . ( $blur ? "-webkit-backdrop-filter:blur({$blur}px);backdrop-filter:blur({$blur}px);" : '' )
			. 'color:' . $get( 'banner_text_color', '#ffffff' ) . ';box-shadow:0 0 ' . (int) $get( 'banner_shadow_spread', '10' ) . 'px ' . $get( 'banner_shadow_color', '#000000' ) . '44;border-radius:' . (int) $get( 'banner_border_radius', '10' ) . 'px;margin:10px;max-height:calc(100vh - 20px);overflow:auto;outline:0}';
		if ( 'box' === $layout ) {
			$middle = 'middle' === $vertical;
			$css   .= '.snn-cookie-banner{' . ( 'top' === $vertical ? 'top:10px' : ( $middle ? 'top:50%;transform:translateY(-50%)' : 'bottom:10px' ) ) . '}.snn-cookie-banner.left{left:0}.snn-cookie-banner.right{right:0}'
				. '.snn-cookie-banner.middle{left:50%;transform:' . ( $middle ? 'translate(-50%,-50%)' : 'translateX(-50%)' ) . '}';
		} elseif ( 'bar' === $layout || 'floating_bar' === $layout ) {
			$css .= '.snn-cookie-banner{box-sizing:border-box;display:grid;grid-template-columns:1fr auto;column-gap:24px;align-items:center;' . ( 'top' === $vertical ? 'top' : 'bottom' ) . ':' . ( 'bar' === $layout ? '0' : '16px' ) . '}'
				. '.snn-cookie-banner>.snn-preferences-title,.snn-cookie-banner>.snn-preferences-content,.snn-cookie-banner>.snn-legal-text{grid-column:1/-1}.snn-cookie-banner .snn-preferences-title{text-align:left}.snn-cookie-banner .snn-banner-text,.snn-cookie-banner .snn-banner-text p{margin:0}'
				. '.snn-cookie-banner .snn-banner-buttons .snn-button{width:auto;white-space:nowrap;padding:10px 18px}'
				. ( 'bar' === $layout ? '.snn-cookie-banner{left:0;right:0;width:100%;max-width:none;margin:0;border-radius:0;padding:16px max(20px,calc((100% - 1200px)/2))}' : '.snn-cookie-banner{left:50%;transform:translateX(-50%);margin:0;width:calc(100% - 32px);max-width:' . $width . 'px;padding:14px 20px}' );
		} elseif ( 'modal' === $layout ) {
			$css .= '.snn-cookie-banner{top:50%;left:50%;transform:translate(-50%,-50%);margin:0;box-sizing:border-box;max-width:calc(100% - 20px);max-height:calc(100vh - 40px);padding:28px}.snn-cookie-banner .snn-preferences-title{font-size:1.25em}.snn-cookie-banner .snn-banner-text{text-align:center;margin-bottom:18px}';
		} else {
			$css .= '.snn-cookie-banner{top:0;bottom:0;box-sizing:border-box;' . ( 'left' === $position ? 'left' : 'right' ) . ':0;margin:0;max-width:100%;max-height:none;display:flex;flex-direction:column;border-radius:0;padding:28px 24px}'
				. '.snn-cookie-banner .snn-preferences-title{text-align:left;font-size:1.25em;margin-bottom:12px}.snn-cookie-banner .snn-preferences-content{order:2;margin:12px 0}.snn-cookie-banner .snn-banner-text{order:1}.snn-cookie-banner .snn-banner-buttons{order:3;margin-top:auto;flex-direction:column}.snn-cookie-banner .snn-legal-text{order:4}';
		}
		// The panel always shows the services; the other layouts after a click on Preferences, then with "Save my choice".
		$css .= 'panel' === $layout
			? '.snn-cookie-banner .snn-preferences{display:none}'
			: '.snn-preferences-content,.snn-cookie-banner .snn-save{display:none}.snn-cookie-banner.is-open .snn-preferences-content,.snn-cookie-banner.is-open .snn-save{display:block}.snn-cookie-banner.is-open .snn-accept,.snn-cookie-banner.is-open .snn-preferences{display:none}';
		$css .= '.snn-banner-buttons{display:flex;gap:10px}.snn-banner-text{margin-bottom:10px}.snn-legal-text{margin-top:10px}.snn-preferences-title{font-weight:600;text-align:center}'
			. '.snn-preferences-content{max-height:min(400px,50vh);overflow-y:auto;overscroll-behavior:contain;margin:10px 0;padding:0 4px}'
			. '.snn-service-kind{margin:12px 0 6px;font-size:.85em}.snn-services-list{list-style:none;margin:0;padding:0}.snn-service-item{margin:0 0 10px}.snn-switch-row{display:flex;justify-content:space-between;gap:16px;align-items:center;cursor:pointer}.snn-service-description-text{margin:4px 0 0}'
			. '.snn-banner-buttons .snn-button,.snn-cookie-link,.snn-frame-cover button{background:' . $button . ';color:' . $get( 'button_text_color', '#ffffff' ) . ';border:0;padding:10px;font:inherit;cursor:pointer;border-radius:' . (int) $get( 'button_border_radius', '5' ) . 'px}.snn-banner-buttons .snn-button{width:100%;text-align:center}'
			. '.snn-cookie-banner button:focus-visible,.snn-cookie-banner a:focus-visible,.snn-cookie-link:focus-visible,.snn-frame-cover button:focus-visible,.snn-switch input:focus-visible+.snn-slider{outline:2px solid currentColor;outline-offset:2px}'
			. '.snn-switch{position:relative;flex:none;width:40px;height:20px}.snn-switch input{position:absolute;inset:0;width:100%;height:100%;margin:0;opacity:0;cursor:pointer}'
			. '.snn-slider{position:absolute;inset:0;background:#767676;border-radius:20px;transition:background .2s;pointer-events:none}.snn-slider:before{content:"";position:absolute;width:16px;height:16px;left:2px;top:2px;background:#fff;border-radius:50%;transition:transform .2s}'
			. '.snn-switch input:checked+.snn-slider{background:#2e7d32}.snn-switch input:checked+.snn-slider:before{transform:translateX(20px)}.snn-switch input:disabled{cursor:not-allowed}.snn-switch input:disabled+.snn-slider{opacity:.55}'
			. '.snn-cookie-link{position:fixed;left:10px;bottom:10px;z-index:9997;padding:6px 10px;font-size:13px}'
			. '.snn-frame-cover{box-sizing:border-box;max-width:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:12px;padding:20px;text-align:center;background:#f5f5f5;border:1px solid #ddd;color:#444}.snn-frame-cover p{margin:0}.snn-frame-cover button{padding:10px 18px}'
			. '@media(max-width:768px){.snn-banner-buttons{flex-direction:column}'
			. ( 'modal' === $layout ? '.snn-cookie-banner{width:calc(100% - 20px);padding:20px}' : ( 'panel' === $layout ? '.snn-cookie-banner{width:100%}' : ( 'box' === $layout ? '.snn-cookie-banner{box-sizing:border-box;width:calc(100% - 20px);left:0!important;right:0!important;transform:none!important;padding:14px}' : '.snn-cookie-banner{grid-template-columns:1fr;row-gap:12px}.snn-cookie-banner .snn-banner-buttons .snn-button{white-space:normal;width:100%}' ) ) ) . '}'
			. '@media(prefers-reduced-motion:reduce){.snn-slider,.snn-slider:before{transition:none}}';
		echo '<style id="snn-dynamic-styles">' . wp_strip_all_tags( $css ) . '</style>'; // phpcs:ignore
	}

	public static function custom_css() {
		$css = ( (array) get_option( SNN_OPTIONS ) )['snn_cookie_settings_custom_css'] ?? '';
		if ( snn_is_cookie_banner_enabled() && '' !== $css ) {
			echo "<style id='snn-custom-css'>" . $css . '</style>'; // phpcs:ignore -- written by an administrator
		}
	}
}

/* The functions of the first version. Two still print something, the others only stand for a part that can be removed. */
function snn_output_cookie_banner() {
	SNN_Cookie_Consent::banner();
}
function snn_output_custom_css() {
	SNN_Cookie_Consent::custom_css();
}
function snn_output_script_blocker() {}
function snn_output_service_scripts() {}
function snn_output_banner_js() {}

SNN_Cookie_Consent::init();
