<?php
/**
 * The settings screen and the one option behind it.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, validates and renders every setting this plugin owns.
 */
class Settings {

	/**
	 * The neutral client panel: where a reseller's client lands when the brand has no
	 * panel address the edge serves yet. Never our own dashboard host (P7-224).
	 */
	public const NEUTRAL_PANEL_BASE = 'https://www.clientsitepanel.com';

	/**
	 * The reseller's OWN dashboard, for the reseller-only "create an API key" link in
	 * wp-admin. A reseller's client never sees it.
	 */
	public const RESELLER_DASHBOARD = 'https://app.zinndigital.com';

	/** Transient holding the panel address read from the API. */
	public const PANEL_CACHE_KEY = 'zinn_res_panel_base';

	/**
	 * Defaults. Every module is OFF until the reseller turns it on: installing a plugin
	 * is not consent to start calling an API, and a shop owner who activates this and
	 * immediately has provisioning hooks on their checkout has been surprised by us.
	 *
	 * @var array<string,mixed>
	 */
	private const DEFAULTS = array(
		'api_base'             => 'https://api.clientsitepanel.com',
		'api_key'              => '',
		'webhook_secret'       => '',
		'panel_base'           => '',
		'enable_domain_search' => false,
		'enable_panel_link'    => false,
		'enable_woocommerce'   => false,
		'plan_code'            => '',
		// AI agents (MCP): on by default for administrators (owner Q2, 2026-09-30).
		'mcp'                  => true,
	);

	/**
	 * Wire the admin screen.
	 *
	 * @return void
	 */
	public static function register(): void {
		// ⛔⛔ ON `init`, NOT `plugins_loaded` — WordPress 6.7 raises *"Translation loading …
		// triggered too early"* for any `__()` before `init`, and a settings page is
		// translated labels by construction. Measured on WordPress 7.1.
		add_action( 'init', array( __CLASS__, 'declare_page' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_filter(
			'plugin_action_links_' . plugin_basename( dirname( __DIR__ ) . '/zinn-reseller.php' ),
			array( __CLASS__, 'action_links' )
		);
	}

	/**
	 * Every setting, with defaults filled in.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(): array {
		$stored = get_option( ZINN_RESELLER_OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() );
	}

	/**
	 * The API base URL.
	 *
	 * @return string
	 */
	public static function api_base(): string {
		return (string) self::get()['api_base'];
	}

	/**
	 * The panel base URL a client is sent to.
	 *
	 * @return string
	 */
	public static function panel_base(): string {
		$typed = untrailingslashit( (string) self::get()['panel_base'] );
		if ( '' !== $typed ) {
			return $typed;
		}
		return self::resolved_panel_base();
	}

	/**
	 * The reseller's own panel address, read from the API (P7-224).
	 *
	 * ⛔ A client of a reseller must never be sent to our own dashboard host. With no
	 * address typed on the settings screen, the brand's `panel_hostname` (their own
	 * domain, or the neutral `<brand>.clientsitepanel.com` every brand is given) is used
	 * once the edge serves it; otherwise the neutral client panel. Cached for twelve
	 * hours (ten minutes after a failed read), so a domain search never waits on it twice.
	 *
	 * @return string
	 */
	public static function resolved_panel_base(): string {
		if ( '' === (string) self::get()['api_key'] ) {
			return self::NEUTRAL_PANEL_BASE;
		}
		$cached = get_transient( self::PANEL_CACHE_KEY );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$brand = Client::get( '/v1/reseller/brand' );
		$base  = self::panel_base_from_brand( $brand );
		set_transient( self::PANEL_CACHE_KEY, $base, is_wp_error( $brand ) ? 600 : 12 * HOUR_IN_SECONDS );
		return $base;
	}

	/**
	 * The panel address a `GET /v1/reseller/brand` answer names, or the neutral panel.
	 *
	 * Only a hostname the edge is measured to serve (`panel_hostname_active`) is used:
	 * a claimed-but-unserved one is a link to nowhere on every client's screen.
	 *
	 * @param mixed $brand The decoded answer, or a WP_Error.
	 * @return string
	 */
	public static function panel_base_from_brand( $brand ): string {
		if ( is_array( $brand ) && ! empty( $brand['panel_hostname_active'] ) ) {
			$host = strtolower( (string) ( $brand['panel_hostname'] ?? '' ) );
			if ( 1 === preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host ) ) {
				return 'https://' . $host;
			}
		}
		return self::NEUTRAL_PANEL_BASE;
	}

	/**
	 * The API key.
	 *
	 * @return string
	 */
	public static function api_key(): string {
		return (string) self::get()['api_key'];
	}

	/*
	 * ⛔⛔ THE OLD `Settings →` SCREEN IS DELETED, NOT LEFT IN PLACE. ⚖️ The owner ruled on
	 * 2026-09-08 that every plugin lives under ONE `Zinn Digital®` menu, so `add_menu()` and
	 * the screen it pointed at were no longer hooked by anything — and a settings screen that
	 * still compiles, still reads the same option and can never be reached is the worst kind
	 * of dead code: the next person to change a field changes it in the copy nobody sees.
	 * The live declaration is `declare_page()`.
	 *
	 * ⛔ `register_settings()` / `register_setting()` SURVIVES and must. It is what makes
	 * `sanitize_option_{$option}` fire on the framework's own `update_option`, so the plugin's
	 * own normaliser still guards every write. Deleting it alongside the screen would have
	 * removed a control while removing something that looked like the same thing.
	 */


	/**
	 * Declare the screen through the shared Zinn settings framework.
	 *
	 * ⚖️ **Owner ruling, 2026-09-08: ONE top-level `Zinn` menu**, and *"customisable options
	 * and styling optiins etc also where needed"*. This plugin renders on a reseller's public
	 * pages, so it is one of the two that genuinely needed the styling half.
	 *
	 * @return void
	 */
	public static function declare_page(): void {
		\Zinn_Reseller_Style_Presets::register( self::style_component() );

		\Zinn_Reseller_Admin_UI::register(
			array(
				'title'      => __( 'Reseller Toolkit', 'zinn-reseller' ),
				'option'     => ZINN_RESELLER_OPTION,
				'position'   => 30,
				'connection' => array( __CLASS__, 'status' ),
				'tabs'       => array(
					'account'  => array(
						'title'  => __( 'Account', 'zinn-reseller' ),
						'fields' => array( __CLASS__, 'account_fields' ),
					),
					'features' => array(
						'title'  => __( 'Features', 'zinn-reseller' ),
						'fields' => array( __CLASS__, 'feature_fields' ),
					),
					'styling'  => array(
						'title'  => __( 'Styling', 'zinn-reseller' ),
						'fields' => array( __CLASS__, 'styling_fields' ),
					),
					'agents'   => array(
						'title'  => __( 'AI agents (MCP)', 'zinn-reseller' ),
						'fields' => array( __CLASS__, 'agent_fields' ),
					),
				),
			)
		);
	}

	/**
	 * The AI agents (MCP) switch, then the connection details (docs/901).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function agent_fields(): array {
		return array(
			array(
				'key'            => 'mcp',
				'type'           => 'toggle',
				'label'          => __( 'AI agents (MCP)', 'zinn-reseller' ),
				'checkbox_label' => __( 'Allow AI agents (MCP)', 'zinn-reseller' ),
				'description'    => __( 'Off: the tools below and their REST routes are not registered at all.', 'zinn-reseller' ),
				'default'        => true,
			),
			array(
				'type' => 'html',
				'html' => Mcp\Abilities::panel_html(),
			),
		);
	}

	/**
	 * Where this reseller's account lives, and the key that reaches it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function account_fields(): array {
		return array(
			array(
				'type'        => 'heading',
				'label'       => __( 'Your Zinn Digital® reseller account', 'zinn-reseller' ),
				'description' => __( 'Create a reseller API key in your Zinn® dashboard under Developer → API keys, and paste it here.', 'zinn-reseller' ),
			),
			array(
				'key'         => 'api_key',
				'type'        => 'password',
				'secret'      => true,
				'label'       => __( 'Reseller API key', 'zinn-reseller' ),
				'description' => __( 'Held on this site only, and never included in an export or a diagnostics report.', 'zinn-reseller' ),
				'default'     => '',
			),
			array(
				'key'         => 'webhook_secret',
				'type'        => 'password',
				'secret'      => true,
				'label'       => __( 'Webhook signing secret', 'zinn-reseller' ),
				/* translators: %s: this shop's webhook address. */
				'description' => sprintf( __( 'To have suspensions, reactivations and deletions noted on the order that sold the site, add a webhook in your Zinn® dashboard with the address %s, and paste its signing secret here.', 'zinn-reseller' ), Webhook_Endpoint::url() ),
				'default'     => '',
			),
			array(
				'key'         => 'plan_code',
				'type'        => 'text',
				'label'       => __( 'Plan to provision', 'zinn-reseller' ),
				'description' => __( 'The plan code new customers are put on. Leave blank to be asked each time.', 'zinn-reseller' ),
				'default'     => '',
			),
			array(
				'key'         => 'api_base',
				'type'        => 'url',
				'label'       => __( 'API address', 'zinn-reseller' ),
				'description' => __( 'Leave this alone unless Zinn® support has asked you to change it.', 'zinn-reseller' ),
				'default'     => self::DEFAULTS['api_base'],
			),
			array(
				'key'         => 'panel_base',
				'type'        => 'url',
				'label'       => __( 'Control-panel address', 'zinn-reseller' ),
				'description' => __( 'Where the “My hosting” link sends your customers. Leave it empty to use your own panel address from your account, or the neutral client panel until you have one.', 'zinn-reseller' ),
				'default'     => self::DEFAULTS['panel_base'],
			),
		);
	}

	/**
	 * Which parts of the toolkit are switched on.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function feature_fields(): array {
		return array(
			array(
				'key'            => 'enable_domain_search',
				'type'           => 'toggle',
				'label'          => __( 'Domain search', 'zinn-reseller' ),
				'checkbox_label' => __( 'Provide the [zinn_domain_search] shortcode', 'zinn-reseller' ),
				'description'    => __( 'Put the shortcode on any page to let visitors check a domain and buy it through you.', 'zinn-reseller' ),
				'default'        => false,
			),
			array(
				'key'            => 'enable_panel_link',
				'type'           => 'toggle',
				'label'          => __( 'Panel link', 'zinn-reseller' ),
				'checkbox_label' => __( 'Show a “My hosting” link to signed-in customers', 'zinn-reseller' ),
				'default'        => false,
			),
			array(
				'key'            => 'enable_woocommerce',
				'type'           => 'toggle',
				'label'          => __( 'WooCommerce provisioning', 'zinn-reseller' ),
				'checkbox_label' => __( 'Provision hosting automatically when a WooCommerce order completes', 'zinn-reseller' ),
				'description'    => __( 'Only takes effect on orders containing a product you have mapped to a Zinn® plan.', 'zinn-reseller' ),
				'default'        => false,
			),
		);
	}

	/**
	 * How the domain-search widget looks on the reseller's own site.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function styling_fields(): array {
		return array_merge(
			array(
				array(
					'type'        => 'heading',
					'label'       => __( 'Domain search appearance', 'zinn-reseller' ),
					'description' => __( 'This widget renders inside your own theme. Pick a preset, or set your own colours — either way nothing is added to your pages that a visitor can see as ours.', 'zinn-reseller' ),
				),
			),
			\Zinn_Reseller_Style_Presets::fields( 'domain-search' ),
			array(
				array(
					'type'  => 'notice',
					'kind'  => 'info',
					'label' => __( 'Every class the widget uses is listed in the plugin’s readme, so a developer can override anything a preset does not cover.', 'zinn-reseller' ),
				),
			)
		);
	}

	/**
	 * The domain-search widget's presets and design tokens.
	 *
	 * @return array<string, mixed>
	 */
	private static function style_component(): array {
		return array(
			'id'       => 'domain-search',
			'selector' => '.zdrt-domain-search, .zdrt-domain-results',
			'presets'  => array(
				'theme'    => array(
					'label'  => __( 'Follow my theme', 'zinn-reseller' ),
					'tokens' => array(
						'accent'     => 'inherit',
						'text'       => 'inherit',
						'available'  => '#008a20',
						'unknown'    => '#996800',
						'error'      => '#b32d2e',
						'rule'       => 'rgba(0,0,0,0.1)',
						'gap'        => '0.5rem',
						'rowpad'     => '0.6rem',
						'radius'     => '0',
						'nameweight' => '600',
						'fontsize'   => 'inherit',
					),
				),
				'soft'     => array(
					'label'  => __( 'Soft', 'zinn-reseller' ),
					'tokens' => array(
						'accent'     => '#2563eb',
						'text'       => '#111827',
						'available'  => '#047857',
						'unknown'    => '#b45309',
						'error'      => '#b91c1c',
						'rule'       => 'rgba(0,0,0,0.06)',
						'gap'        => '0.75rem',
						'rowpad'     => '0.9rem',
						'radius'     => '8px',
						'nameweight' => '600',
						'fontsize'   => '1rem',
					),
				),
				'contrast' => array(
					'label'  => __( 'High contrast', 'zinn-reseller' ),
					'tokens' => array(
						'accent'     => '#0000ee',
						'text'       => '#000000',
						'available'  => '#006400',
						'unknown'    => '#8b4500',
						'error'      => '#a10000',
						'rule'       => 'rgba(0,0,0,0.45)',
						'gap'        => '0.75rem',
						'rowpad'     => '0.8rem',
						'radius'     => '0',
						'nameweight' => '700',
						'fontsize'   => '1.05rem',
					),
				),
				'compact'  => array(
					'label'  => __( 'Compact', 'zinn-reseller' ),
					'tokens' => array(
						'accent'     => 'inherit',
						'text'       => 'inherit',
						'available'  => '#008a20',
						'unknown'    => '#996800',
						'error'      => '#b32d2e',
						'rule'       => 'rgba(0,0,0,0.08)',
						'gap'        => '0.35rem',
						'rowpad'     => '0.35rem',
						'radius'     => '0',
						'nameweight' => '600',
						'fontsize'   => '0.9rem',
					),
				),
			),
			'tokens'   => array(
				'accent'     => array(
					'type'  => 'color',
					'label' => __( 'Buy-link colour', 'zinn-reseller' ),
				),
				'available'  => array(
					'type'  => 'color',
					'label' => __( '“Available” colour', 'zinn-reseller' ),
				),
				'unknown'    => array(
					'type'  => 'color',
					'label' => __( '“Could not check” colour', 'zinn-reseller' ),
				),
				'error'      => array(
					'type'  => 'color',
					'label' => __( 'Error colour', 'zinn-reseller' ),
				),
				'radius'     => array(
					'type'  => 'text',
					'label' => __( 'Corner rounding', 'zinn-reseller' ),
				),
				'rowpad'     => array(
					'type'  => 'text',
					'label' => __( 'Space inside each row', 'zinn-reseller' ),
				),
				'fontsize'   => array(
					'type'  => 'text',
					'label' => __( 'Text size', 'zinn-reseller' ),
				),
				'nameweight' => array(
					'type'  => 'text',
					'label' => __( 'Domain-name weight', 'zinn-reseller' ),
				),
			),
		);
	}

	/**
	 * Whether the toolkit can reach the reseller's Zinn® account.
	 *
	 * ⛔⛔ **THE STATES ARE DIFFERENT ANSWERS AND ARE NOT COLLAPSED (§2.57).** "No key yet",
	 * "the key was refused" and "we could not reach us" send the reader to three different
	 * places, and only one of them is something they can fix by typing.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$settings = self::get();

		if ( '' === (string) $settings['api_key'] ) {
			return array(
				'state'   => 'disconnected',
				'summary' => __( 'No reseller API key yet.', 'zinn-reseller' ),
				'reason'  => __( 'Domain search already works without one, at the public prices. The panel link and WooCommerce provisioning need a key: create one in your Zinn® dashboard under Developer → API keys.', 'zinn-reseller' ),
				'action'  => array(
					'label' => __( 'Open my Zinn® dashboard', 'zinn-reseller' ),
					'url'   => self::RESELLER_DASHBOARD . '/api-keys',
					'style' => 'primary',
				),
			);
		}

		$enabled = array_filter(
			array(
				'enable_domain_search' => $settings['enable_domain_search'],
				'enable_panel_link'    => $settings['enable_panel_link'],
				'enable_woocommerce'   => $settings['enable_woocommerce'],
			)
		);

		if ( array() === $enabled ) {
			return array(
				'state'   => 'degraded',
				'summary' => __( 'A key is set, but nothing is switched on.', 'zinn-reseller' ),
				'reason'  => __( 'None of the three features is enabled, so this plugin is doing nothing on your site. Turn on what you need under Features.', 'zinn-reseller' ),
				'action'  => array(
					'label' => __( 'Open Features', 'zinn-reseller' ),
					'url'   => \Zinn_Reseller_Admin_UI::page_url( 'features' ),
				),
			);
		}

		return array(
			'state'   => 'connected',
			'summary' => sprintf(
				/* translators: %d: how many toolkit features are switched on. */
				_n( 'Ready — %d feature switched on.', 'Ready — %d features switched on.', count( $enabled ), 'zinn-reseller' ),
				count( $enabled )
			),
			'details' => array(
				array(
					'label' => __( 'Selling from', 'zinn-reseller' ),
					'value' => self::panel_base(),
				),
			),
		);
	}

	/**
	 * Register the option with its sanitizer.
	 *
	 * @return void
	 */
	public static function register_setting(): void {
		register_setting(
			'zinn_reseller',
			ZINN_RESELLER_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::DEFAULTS,
			)
		);
	}

	/**
	 * A "Settings" link on the plugins list.
	 *
	 * @param array<int,string> $links Existing action links.
	 * @return array<int,string>
	 */
	public static function action_links( array $links ): array {
		$url = admin_url( 'options-general.php?page=zinn-reseller' );
		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'zinn-reseller' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Sanitize the submitted settings.
	 *
	 * ⛔ `esc_url_raw` on both base URLs, and the key is trimmed rather than stripped:
	 * an API key is opaque and a sanitizer that "cleaned" it would silently produce a
	 * credential that never works, which is the hardest kind of misconfiguration to
	 * diagnose because the screen shows exactly what you pasted.
	 *
	 * @param mixed $input Raw submitted value.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		delete_transient( self::PANEL_CACHE_KEY );
		$clean = array(
			'api_base'             => esc_url_raw( (string) ( $input['api_base'] ?? self::DEFAULTS['api_base'] ) ),
			'panel_base'           => esc_url_raw( (string) ( $input['panel_base'] ?? self::DEFAULTS['panel_base'] ) ),
			'api_key'              => trim( (string) ( $input['api_key'] ?? '' ) ),
			'webhook_secret'       => trim( (string) ( $input['webhook_secret'] ?? '' ) ),
			'plan_code'            => sanitize_text_field( (string) ( $input['plan_code'] ?? '' ) ),
			'enable_domain_search' => ! empty( $input['enable_domain_search'] ),
			'enable_panel_link'    => ! empty( $input['enable_panel_link'] ),
			'enable_woocommerce'   => ! empty( $input['enable_woocommerce'] ),
			'mcp'                  => array_key_exists( 'mcp', $input ) ? ! empty( $input['mcp'] ) : true,
		);

		// ⛔⛔ **THE STYLING KEYS MUST SURVIVE THIS FUNCTION.** It is `register_setting`'s
		// `sanitize_callback`, so it runs on EVERY `update_option` for this option —
		// including the shared framework's. Rebuilding the array from a fixed list alone
		// deleted the reseller's chosen preset and colours the moment anything else was
		// saved: the widget would quietly go back to its defaults with nothing red anywhere
		// (§2.44). They are already sanitised by the framework, by declared type, and are
		// re-sanitised here rather than trusted because this function is reachable from
		// `options.php` as well.
		foreach ( $input as $key => $value ) {
			if ( 0 !== strpos( (string) $key, 'style_' ) ) {
				continue;
			}
			$clean[ (string) $key ] = is_bool( $value ) ? $value : sanitize_text_field( (string) $value );
		}

		return $clean;
	}


	/**
	 * The permissions this toolkit uses, read from `api-permissions.json` beside the plugin
	 * (the ONE list, P7-206; the same file the WHMCS and HostBill modules read).
	 *
	 * @param string $file Path to the list; defaults to the copy shipped with the plugin.
	 * @return list<string>|null Null when the list is missing or unreadable.
	 */
	public static function needed_permissions( string $file = '' ): ?array {
		$file = '' !== $file ? $file : dirname( __DIR__ ) . '/api-permissions.json';
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$listing = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file shipped with the plugin.
		if ( ! is_array( $listing ) || ! isset( $listing['calls'] ) || ! is_array( $listing['calls'] ) ) {
			return null;
		}
		$needed = array();
		foreach ( $listing['calls'] as $call ) {
			foreach ( (array) ( $call['needs'] ?? array() ) as $permission ) {
				$needed[ (string) $permission ] = true;
			}
		}
		$names = array_keys( $needed );
		sort( $names );
		return $names;
	}

	/**
	 * The connection test's answer, from what the platform said (P7-212).
	 *
	 * Three questions, all answered plainly: can the programme sell (`can_sell`), does the
	 * reseller have a plan to sell from (`has_hosting_plan`), and does this key hold every
	 * permission the toolkit uses (`GET /v1/api-keys/current` scopes against
	 * `api-permissions.json`). Reading only `status` said "Connected" to a key that lacked
	 * `org.create`, and the first paid order failed.
	 *
	 * @param array<string,mixed> $program `GET /v1/reseller/program`.
	 * @param array<string,mixed> $key     `GET /v1/api-keys/current`.
	 * @param list<string>|null   $needed  The toolkit's permission list, or null if missing.
	 * @return array{ok:bool,problems:list<string>}
	 */
	public static function connection_verdict( array $program, array $key, ?array $needed ): array {
		$problems = array();
		if ( empty( $program['can_sell'] ) ) {
			$problems[] = sprintf(
				/* translators: %s: the reseller programme status, e.g. "pending". */
				__( 'Your reseller programme is "%s", so it cannot sell yet. Check your Zinn® dashboard.', 'zinn-reseller' ),
				isset( $program['status'] ) ? (string) $program['status'] : ''
			);
		}
		// P7-212: an active programme with no reseller plan has `can_sell` true, and its first
		// order is refused "This organization has no hosting plan". Absent (older API): not judged.
		if ( array_key_exists( 'has_hosting_plan', $program ) && false === $program['has_hosting_plan'] ) {
			$problems[] = __( 'You have no reseller plan yet, so your first order will be refused ("This organization has no hosting plan"). Choose a reseller plan in your Zinn® dashboard, then test again.', 'zinn-reseller' );
		}
		if ( null === $needed ) {
			$problems[] = __( 'The plugin\'s permission list (api-permissions.json) is missing, so the key\'s permissions could not be checked. Reinstall the plugin.', 'zinn-reseller' );
		} else {
			$scopes  = array_map( 'strval', (array) ( $key['scopes'] ?? array() ) );
			$missing = array_values( array_diff( $needed, $scopes ) );
			if ( array() !== $missing ) {
				$problems[] = sprintf(
					/* translators: 1: how many permissions are missing, 2: their names, comma separated. */
					_n(
						'This API key is missing %1$d permission the plugin uses: %2$s. Create a key that has it in your Zinn® dashboard (Settings, API keys).',
						'This API key is missing %1$d permissions the plugin uses: %2$s. Create a key that has them in your Zinn® dashboard (Settings, API keys).',
						count( $missing ),
						'zinn-reseller'
					),
					count( $missing ),
					implode( ', ', $missing )
				);
			}
		}
		return array(
			'ok'       => array() === $problems,
			'problems' => $problems,
		);
	}

	/**
	 * Show whether the key actually works, by making real calls.
	 *
	 * ⛔⛔ LIVE CALLS, not a "key is not empty" check, and not "the programme answered" either:
	 * the key must also hold every permission the toolkit uses, or the first paid order fails.
	 * Each missing permission is named (P7-212, the same check as the WHMCS and HostBill
	 * modules' Test connection).
	 *
	 * @return void
	 */
	private static function render_status(): void {
		if ( ! Client::is_configured() ) {
			echo '<p>' . esc_html__( 'No API key yet, so nothing is connected.', 'zinn-reseller' ) . '</p>';
			return;
		}
		$program = Client::get( '/v1/reseller/program', array(), false );
		$key     = is_wp_error( $program ) ? $program : Client::get( '/v1/api-keys/current', array(), false );
		if ( is_wp_error( $key ) ) {
			echo '<p style="color:#b32d2e">' . esc_html(
				sprintf(
					/* translators: %s: error message returned by the hosting API. */
					__( 'Not connected: %s', 'zinn-reseller' ),
					$key->get_error_message()
				)
			) . '</p>';
			return;
		}
		$verdict = self::connection_verdict( (array) $program, (array) $key, self::needed_permissions() );
		if ( ! $verdict['ok'] ) {
			echo '<p style="color:#b32d2e">' . esc_html__( 'Connected, but orders will fail:', 'zinn-reseller' ) . '</p><ul>';
			foreach ( $verdict['problems'] as $problem ) {
				echo '<li>' . esc_html( $problem ) . '</li>';
			}
			echo '</ul>';
			return;
		}
		$status = isset( $program['status'] ) ? (string) $program['status'] : '';
		echo '<p style="color:#008a20">' . esc_html(
			sprintf(
				/* translators: %s: the reseller programme status, e.g. "active". */
				__( 'Connected. Your reseller programme is %s, and this key has every permission the plugin uses.', 'zinn-reseller' ),
				$status
			)
		) . '</p>';
	}
}
