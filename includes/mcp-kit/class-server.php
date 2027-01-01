<?php
/**
 * The plugin's own MCP server: its abilities, as MCP tools, on the site itself.
 *
 * Generated from wp/packages/zinn-mcp-kit/src/class-server.php by wp/bin/build-mcp-kit.php.
 * Edit the package, never this copy: `--check` refuses a copy that differs.
 *
 * @package Zinn\Reseller\McpKit
 */

declare( strict_types = 1 );

namespace Zinn\Reseller\McpKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One server per plugin, at `/wp-json/<rest namespace>/mcp` (HTTP) and
 * `wp mcp-adapter serve --server=<id> --user=<login>` (STDIO, WP-CLI).
 *
 * Who may connect: a SIGNED-IN user (an application password over HTTP, `--user` over WP-CLI)
 * holding the plugin's capability. Each tool then checks its own permission again for the exact
 * post it touches. Nothing is reachable anonymously, and a site owner turns the whole thing off
 * with the plugin's "Allow AI agents (MCP)" setting: with it off, neither the abilities nor the
 * server are registered at all.
 */
final class Server {

	/**
	 * The host's configuration.
	 *
	 * @var array<string, mixed>
	 */
	private static array $config = array();

	/**
	 * Boot the kit for a plugin.
	 *
	 * @param array<string, mixed> $config `id` (server id, the plugin slug), `rest_namespace`
	 *                                     (e.g. `pbsw/v1`), `name`, `description` (string or
	 *                                     callable), `version`,
	 *                                     `capability` (to connect at all), `category`
	 *                                     (`slug`, `label`, `description`), `enabled` (callable
	 *                                     returning bool: the site owner's switch),
	 *                                     `abilities` (callable that registers the abilities
	 *                                     with Ability::register), `vendor_dir`, `docs`
	 *                                     (`guide`, `developers`: the product site's user
	 *                                     guide and developer docs URLs).
	 * @return void
	 */
	public static function boot( array $config ): void {
		self::$config = $config;
		if ( ! self::enabled() ) {
			return;
		}
		Adapter::offer( (string) $config['vendor_dir'] );
		// `wp mcp-adapter serve --server=<another server>`: this server is not served, so none of
		// its abilities, category or sign-in is built (Adapter::cli_server()).
		$serving = Adapter::cli_server();
		if ( null !== $serving && (string) $config['id'] !== $serving ) {
			return;
		}
		// dotorg-omit:begin
		// Claude, ChatGPT and other AI apps can also sign in with OAuth 2.1 (this site is the
		// authorization server). Application passwords keep working. Not in the WordPress.org
		// build, which serves MCP with Application Passwords only (review round 5).
		OAuth::offer( (string) $config['rest_namespace'] . '/mcp', self::text( $config['name'] ), (string) $config['capability'] );
		// dotorg-omit:end
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', $config['abilities'] );
		add_filter( 'rest_pre_dispatch', array( self::class, 'delete_body_input' ), 10, 3 );
		add_action( 'mcp_adapter_init', array( self::class, 'create' ) );
		add_filter( 'mcp_adapter_tool_call_result', array( self::class, 'object_result' ) );
		add_filter( 'mcp_adapter_tools_list', array( self::class, 'directory_tools' ) );
		add_filter( 'mcp_adapter_pre_tool_call', array( self::class, 'directory_call' ), 10, 2 );
	}

	/**
	 * A destructive ability runs as `DELETE …/run`, and WordPress reads a DELETE's input from the
	 * QUERY STRING only: a JSON body was dropped and the call still answered 200 with nothing
	 * done. Move the body into the input, so an AI client that sends one gets what it asked for.
	 * The query string wins when both are present.
	 *
	 * @param mixed  $result  The pre-dispatch result (passed through).
	 * @param mixed  $server  The REST server (unused).
	 * @param object $request The REST request.
	 * @return mixed `$result`, unchanged.
	 */
	public static function delete_body_input( $result, $server, $request ) {
		unset( $server );
		if ( ! is_object( $request ) || 'DELETE' !== $request->get_method() || 1 !== preg_match( '#^/wp-abilities/v1/.+/run$#', (string) $request->get_route() ) ) {
			return $result;
		}
		$query = (array) $request->get_query_params();
		$body  = $request->get_json_params();
		if ( isset( $query['input'] ) || ! is_array( $body ) || array() === $body ) {
			return $result;
		}
		// `{"input": {...}}` (the shape the run endpoint documents) or the bare input object.
		$query['input'] = isset( $body['input'] ) && is_array( $body['input'] ) ? $body['input'] : $body;
		$request->set_query_params( $query );
		return $result;
	}

	/**
	 * Tool names a connector-directory app is not served on this request (abilities registered
	 * with `directory => false`); empty for every other client.
	 *
	 * @return list<string>
	 */
	public static function directory_hidden(): array {
		$directory = false;
		// dotorg-omit:begin
		$directory = OAuth::directory_client();
		// dotorg-omit:end
		if ( ! $directory || ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$hidden = array();
		foreach ( (array) wp_get_abilities() as $ability ) {
			$meta = method_exists( $ability, 'get_meta' ) ? (array) $ability->get_meta() : array();
			if ( isset( $meta['zinn']['directory'] ) && false === $meta['zinn']['directory'] ) {
				$hidden[] = str_replace( '/', '-', (string) $ability->get_name() );
			}
		}
		return $hidden;
	}

	/**
	 * Filter `mcp_adapter_tools_list`: a directory app's list leaves out the tools it may not use.
	 *
	 * @param mixed $tools Tool DTOs.
	 * @return mixed
	 */
	public static function directory_tools( $tools ) {
		$hidden = self::directory_hidden();
		if ( array() === $hidden || ! is_array( $tools ) ) {
			return $tools;
		}
		return array_values(
			array_filter(
				$tools,
				static fn( $tool ): bool => ! ( is_object( $tool ) && method_exists( $tool, 'getName' ) && in_array( $tool->getName(), $hidden, true ) )
			)
		);
	}

	/**
	 * Filter `mcp_adapter_pre_tool_call`: such a tool answers as unknown to a directory app.
	 *
	 * @param mixed  $args      Arguments.
	 * @param string $tool_name Tool name.
	 * @return mixed
	 */
	public static function directory_call( $args, $tool_name = '' ) {
		if ( in_array( (string) $tool_name, self::directory_hidden(), true ) ) {
			return new \WP_Error( 'zinn_mcp_unknown_tool', __( 'Unknown tool.', 'zinn-reseller' ) );
		}
		return $args;
	}

	/**
	 * A tool's result as an MCP `structuredContent` OBJECT.
	 *
	 * MCP (2025-06-18) requires `structuredContent` to be a JSON object, and the adapter returns
	 * whatever the ability returned — so a list (`pbsw/list-forms`, `tranzly/list-jobs`) or an empty
	 * result went out as a JSON ARRAY, and a spec-following client refuses the whole call: the
	 * official TypeScript SDK answers "expected record, received array" (measured 2026-10-02 on
	 * the review site, lane MCP-STORE: 5 tools across PBS and Tranzly). A list becomes
	 * `{"items": [...]}`; an object, a WP_Error or anything else passes through unchanged, so
	 * running this once per plugin on the same site is harmless. REST (`…/run`) is untouched.
	 *
	 * @param mixed $result The tool's raw result.
	 * @return mixed
	 */
	public static function object_result( $result ) {
		// ⛔ Not array_is_list(): WordPress before 6.5 on PHP before 8.1 has no such function, and
		// Plugin Check refuses it at a 6.4 floor (doc 986 §3). An empty array is a list too.
		if ( is_array( $result ) && ( array() === $result || array_keys( $result ) === range( 0, count( $result ) - 1 ) ) ) {
			return array( 'items' => $result );
		}
		return $result;
	}

	/**
	 * Is the site owner's switch on? Read when the kit boots, so turning it off takes effect on
	 * the next request.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		if ( Adapter::killed() ) {
			return false;
		}
		$enabled = self::$config['enabled'] ?? null;

		return is_callable( $enabled ) && true === (bool) $enabled();
	}

	/**
	 * Register the plugin's ability category.
	 *
	 * @return void
	 */
	public static function register_category(): void {
		$category = (array) self::$config['category'];
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				(string) $category['slug'],
				array(
					'label'       => self::text( $category['label'] ),
					'description' => self::text( $category['description'] ),
				)
			);
		}
	}

	/**
	 * The plugin's abilities (the ones in its category), by name.
	 *
	 * @param string $type `tool`, `prompt`, or '' for both.
	 * @return array<int, string>
	 */
	public static function ability_names( string $type = '' ): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$slug  = (string) ( (array) self::$config['category'] )['slug'];
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			$kind = (string) ( $ability->get_meta()['mcp']['type'] ?? 'tool' );
			if ( $ability->get_category() === $slug && ( '' === $type || $kind === $type ) ) {
				$names[] = $ability->get_name();
			}
		}
		sort( $names );

		return $names;
	}

	/**
	 * Create the server on the adapter.
	 *
	 * @param object $adapter The adapter (`WP\MCP\Core\McpAdapter`).
	 * @return void
	 */
	public static function create( $adapter ): void {
		$config     = self::$config;
		$capability = (string) $config['capability'];
		$transport  = '\\WP\\MCP\\Transport\\HttpTransport';
		$errors     = '\\WP\\MCP\\Infrastructure\\ErrorHandling\\NullMcpErrorHandler';
		$metrics    = '\\WP\\MCP\\Infrastructure\\Observability\\NullMcpObservabilityHandler';
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			return;
		}
		$adapter->create_server(
			(string) $config['id'],
			(string) $config['rest_namespace'],
			'mcp',
			self::text( $config['name'] ),
			self::text( $config['description'] ),
			(string) $config['version'],
			array( ltrim( $transport, '\\' ) ),
			ltrim( $errors, '\\' ),
			ltrim( $metrics, '\\' ),
			self::ability_names( 'tool' ),
			array(),
			self::ability_names( 'prompt' ),
			static fn(): bool => is_user_logged_in() && current_user_can( $capability ) // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the host names a core capability.
		);
	}

	/**
	 * A configured text: a string, or a callable returning one. Translated texts are passed as
	 * callables because the kit boots while the plugin file loads, before WordPress may load a
	 * translation (`_load_textdomain_just_in_time` notice since 6.7).
	 *
	 * @param mixed $value String or callable.
	 * @return string
	 */
	private static function text( $value ): string {
		return is_callable( $value ) ? (string) $value() : (string) $value;
	}

	/**
	 * The settings screen's AI-app sign-in block (a Pro feature), as HTML escaped where it is
	 * rendered, for the PHP panel below and js/McpPanel.js alike. The WordPress.org build has no
	 * sign-in (Application Passwords only), so there it is always '' and the screen shows nothing.
	 *
	 * @return string
	 */
	private static function sign_in(): string {
		$html = '';
		// dotorg-omit:begin
		// The OAuth 2.1 sign-in and the apps connected through it (class-oauth.php).
		ob_start();
		OAuth::render_panel( OAuth::describe() );
		$html = (string) ob_get_clean();
		// dotorg-omit:end
		return $html;
	}

	/**
	 * What the settings screen shows: the switch, where to connect, and the tools.
	 *
	 * @return array<string, mixed>
	 */
	public static function describe(): array {
		$config = self::$config;
		$route  = (string) ( $config['rest_namespace'] ?? '' ) . '/mcp';

		return array(
			'enabled'   => self::enabled(),
			'available' => function_exists( 'wp_register_ability' ),
			'endpoint'  => rest_url( $route ),
			'server'    => (string) ( $config['id'] ?? '' ),
			'abilities' => self::enabled() ? self::ability_names() : array(),
			'passwords' => admin_url( 'profile.php#application-passwords-section' ),
			'sign_in'   => self::sign_in(),
			'docs'      => array(
				'guide'      => esc_url_raw( (string) ( $config['docs']['guide'] ?? '' ) ),
				'developers' => esc_url_raw( (string) ( $config['docs']['developers'] ?? '' ) ),
			),
		);
	}

	/**
	 * The same panel as js/McpPanel.js, rendered by PHP for a plugin whose settings screens are PHP.
	 *
	 * Prints a fieldset. With `$input_name` it carries the switch for the host's own settings form
	 * (a checkbox, value 1, posted with the rest of that form; the host saves it to the setting
	 * `enabled` reads). Without one the host draws the switch itself (a settings field of its own)
	 * and this shows the rest: the address, the client configuration, the tools and the docs.
	 *
	 * @param string $input_name The checkbox's form field name, or '' when the host draws it.
	 * @return void
	 */
	public static function render_panel( string $input_name = '' ): void {
		Rest_Bridge::allow(); // This screen lists every tool, the bridged ones included.
		$mcp    = self::describe();
		$server = (string) ( self::$config['id'] ?? '' );
		$config = (string) wp_json_encode(
			array(
				'mcpServers' => array(
					$server => array(
						'command' => 'npx',
						'args'    => array( '-y', '@automattic/mcp-wordpress-remote@latest' ),
						'env'     => array(
							'WP_API_URL'      => $mcp['endpoint'],
							'WP_API_USERNAME' => 'your-username',
							'WP_API_PASSWORD' => 'your-application-password',
						),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);
		?>
		<fieldset class="zd-mcp-panel">
			<legend><strong><?php esc_html_e( 'AI agents (MCP)', 'zinn-reseller' ); ?></strong></legend>
			<?php if ( '' !== $mcp['sign_in'] ) : ?>
			<p><?php esc_html_e( 'Let AI assistants such as Claude, Cursor or VS Code work on this site for you through MCP (Model Context Protocol). They sign in as a WordPress user (Claude and ChatGPT by approving them here, others with an application password) and can do only what that user is allowed to do.', 'zinn-reseller' ); ?></p>
			<?php else : // A build without the sign-in block takes application passwords only, and says so. ?>
			<p><?php esc_html_e( 'Let AI assistants such as Claude, Cursor or VS Code work on this site for you through MCP (Model Context Protocol). They sign in as a WordPress user with an application password and can do only what that user is allowed to do.', 'zinn-reseller' ); ?></p>
			<?php endif; ?>
			<?php if ( ! $mcp['available'] ) : ?>
				<p><?php esc_html_e( 'AI agents need WordPress 6.9 or later. Update WordPress to use them.', 'zinn-reseller' ); ?></p>
			<?php else : ?>
				<?php if ( '' !== $input_name ) : ?>
				<p>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( $input_name ); ?>" value="1" <?php checked( $mcp['enabled'] ); ?> />
						<?php esc_html_e( 'Allow AI agents (MCP)', 'zinn-reseller' ); ?>
					</label>
					<br /><span class="description"><?php esc_html_e( 'When this is off, AI agents cannot use any tool of this plugin on this site.', 'zinn-reseller' ); ?></span>
				</p>
				<?php endif; ?>
				<?php if ( $mcp['enabled'] ) : ?>
					<p>
						<?php esc_html_e( 'Connection address (MCP endpoint)', 'zinn-reseller' ); ?><br />
						<code dir="ltr"><?php echo esc_html( $mcp['endpoint'] ); ?></code>
					</p>
					<?php
					echo $mcp['sign_in']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped field by field where Server::sign_in() renders it.
					?>
					<p><a href="<?php echo esc_url( $mcp['passwords'] ); ?>"><?php esc_html_e( 'Create an application password for your user', 'zinn-reseller' ); ?></a></p>
					<p><?php esc_html_e( 'Add this to your AI app’s MCP settings, with your username and that password:', 'zinn-reseller' ); ?></p>
					<pre class="zd-mcp-panel__config" dir="ltr"><?php echo esc_html( $config ); ?></pre>
					<p class="description"><?php esc_html_e( 'VS Code: put the same entry under "servers" in .vscode/mcp.json, not under "mcpServers".', 'zinn-reseller' ); ?></p>
					<p>
						<?php
						/* translators: %d: how many tools an AI agent can use. */
						echo esc_html( sprintf( __( 'Tools an AI agent can use here (%d):', 'zinn-reseller' ), count( $mcp['abilities'] ) ) );
						?>
					</p>
					<ul class="zd-mcp-panel__tools" dir="ltr">
						<?php foreach ( $mcp['abilities'] as $name ) : ?>
							<li><code><?php echo esc_html( $name ); ?></code></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( '' !== $mcp['docs']['guide'] ) : ?>
				<p><a href="<?php echo esc_url( $mcp['docs']['guide'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'User guide: AI agents and MCP', 'zinn-reseller' ); ?></a></p>
			<?php endif; ?>
			<?php if ( '' !== $mcp['docs']['developers'] ) : ?>
				<p><a href="<?php echo esc_url( $mcp['docs']['developers'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Developer docs: abilities, REST and MCP', 'zinn-reseller' ); ?></a></p>
			<?php endif; ?>
		</fieldset>
		<?php
	}

	/**
	 * The panel without its switch, as markup that survives `wp_kses_post` (for a settings screen
	 * that prints declared HTML fields through it, as the shared admin UI does).
	 *
	 * @return string
	 */
	public static function panel_html(): string {
		ob_start();
		self::render_panel();
		return (string) ob_get_clean();
	}
}
