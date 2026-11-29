<?php
/**
 * The main class of the Migrate Off Elementor plugin.
 *
 * @package Progressus\BlockShift
 */

namespace Progressus\BlockShift;

defined( 'ABSPATH' ) || exit;

use Progressus\BlockShift\Admin\Admin_Settings;
use Progressus\BlockShift\Admin\Batch_Convert_Wizard;
use Progressus\BlockShift\Admin\Conversion_Log_Admin;
use Progressus\BlockShift\Admin\Data_Migration;
use Progressus\BlockShift\Admin\Helper\External_CSS_Service;
use Progressus\BlockShift\Admin\Helper\Elementor_Fonts_Service;
use Progressus\BlockShift\Admin\Helper\Style_Parser;
use Progressus\BlockShift\Admin\Widget\Form_Widget_Handler;
use Progressus\BlockShift\Admin\Widget\Video_Widget_Handler;

/**
 * Class Gutenberg
 *
 * @package Progressus\BlockShift
 */
class Gutenberg {
	public const FULL_WIDTH_TEMPLATE_ID = 'progressus-blockshift//full-width-page';

	/**
	 * Slug used as the value of `_wp_page_template` for converted pages on
	 * classic themes. Matches the file name of templates/blockshift-full-width-page.php.
	 */
	public const FULL_WIDTH_PAGE_TEMPLATE_SLUG = 'templates/blockshift-full-width-page.php';

	/**
	 * CSS handle for the global stylesheet that styles the template.
	 */
	public const FULL_WIDTH_CSS_HANDLE = 'blockshift-full-width-page';

	/**
	 * Option mapping each form key to the IDs of the posts whose content declares
	 * that form. Kept up to date whenever a post is saved, and read by the
	 * submission handler so it never has to trust the shape of the request.
	 */
	private const OPTION_FORM_REGISTRY = 'blockshift_form_registry';

	/**
	 * Form name used when a form block does not set one. Matches the default in
	 * src/blocks/form/block.json.
	 */
	private const DEFAULT_FORM_NAME = 'contact-form';

	/**
	 * Fields declared by src/blocks/form/block.json for a form block that has
	 * never had its field list customised.
	 */
	private const DEFAULT_FORM_FIELDS = array(
		array(
			'customId'   => 'name',
			'fieldType'  => 'text',
			'required'   => true,
			'fieldLabel' => 'Name',
		),
		array(
			'customId'   => 'email',
			'fieldType'  => 'email',
			'required'   => true,
			'fieldLabel' => 'Email',
		),
		array(
			'customId'   => 'message',
			'fieldType'  => 'textarea',
			'required'   => true,
			'fieldLabel' => 'Message',
		),
	);

	/**
	 * Form submissions one IP address may make per throttle window.
	 */
	private const FORM_SUBMISSION_LIMIT = 5;

	/**
	 * Length of the form submission throttle window, in seconds.
	 */
	private const FORM_SUBMISSION_WINDOW = 600;

	/**
	 * Classes conversion adds that mark a block as this plugin's output.
	 *
	 * The converted-page wrapper is matched separately by its
	 * `blockshift-page-` prefix, since its suffix is the post ID.
	 */
	private const PLUGIN_CONTENT_CLASSES = array( 'blockshift-full-width-section', 'blockshift-unsupported-widget', 'blockshift-video', 'blockshift-video-overlay' );


	/**
	 * Instance to call certain functions globally within the plugin
	 *
	 * @var self|null _instance
	 */
	protected static ?Gutenberg $instance = null;


	/**
	 * Runtime registry to prevent duplicate font enqueues.
	 *
	 * @var array<string, bool>
	 */
	private array $enqueued_font_handles = array();

	/**
	 * Construct the plugin.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'load_plugin' ), 0 );
		add_action( 'blockshift_activated', array( $this, 'activation_hooks' ) );
		add_action( 'blockshift_deactivated', array( $this, 'deactivation_hooks' ) );
		add_action( 'init', array( $this, 'register_blocks' ) );

		add_filter( 'theme_page_templates', array( $this, 'register_classic_page_template' ), 10, 4 );
		add_filter( 'template_include', array( $this, 'load_classic_page_template' ), 999 );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_full_width_page_css' ), 999 );

		add_filter( 'body_class', array( $this, 'add_full_width_page_body_class' ), 999 );
	}

	/**
	 * Append our template to the Page Attributes "Template" dropdown for
	 * classic themes. Block themes use register_block_template() instead.
	 *
	 * @param array  $templates  Existing template list.
	 * @param mixed  $theme      WP_Theme instance.
	 * @param mixed  $post       WP_Post or null.
	 * @param string $post_type  Post type for the listing.
	 *
	 * @return array
	 */
	public function register_classic_page_template( $templates, $theme = null, $post = null, $post_type = '' ) {
		if ( ! is_array( $templates ) ) {
			$templates = array();
		}

		if ( '' !== $post_type && 'page' !== $post_type ) {
			return $templates;
		}

		$templates[ self::FULL_WIDTH_PAGE_TEMPLATE_SLUG ] = __( 'Full Width Page', 'migrate-off-elementor' );

		return $templates;
	}

	/**
	 * Resolve a request for our classic-theme template to the file shipped
	 * inside the plugin (instead of the active theme folder).
	 *
	 * @param string $template Path resolved by core.
	 *
	 * @return string
	 */
	public function load_classic_page_template( $template ) {
		if ( ! is_singular( 'page' ) ) {
			return $template;
		}

		$assigned = (string) get_page_template_slug( get_queried_object_id() );
		if ( self::FULL_WIDTH_PAGE_TEMPLATE_SLUG !== $assigned ) {
			return $template;
		}

		$plugin_template = trailingslashit( BLOCKSHIFT_DIR_PATH ) . self::FULL_WIDTH_PAGE_TEMPLATE_SLUG;
		if ( file_exists( $plugin_template ) ) {
			return $plugin_template;
		}

		return $template;
	}

	/**
	 * Add a body class when the Full Width Page template is in effect.
	 *
	 * @param array $classes Existing body classes.
	 *
	 * @return array
	 */
	public function add_full_width_page_body_class( $classes ): array {
		if ( ! is_array( $classes ) ) {
			$classes = array();
		}

		if ( ! is_singular( 'page' ) ) {
			return $classes;
		}

		if ( $this->is_full_width_template_active( get_queried_object_id() ) ) {
			$classes[] = 'blockshift-full-width-page-active';
		}

		return $classes;
	}

	/**
	 * Front-end: enqueue the global stylesheet only when our template is
	 * being rendered (classic-theme slug match OR block-theme template ID match).
	 */
	public function enqueue_full_width_page_css(): void {
		if ( ! is_singular( 'page' ) ) {
			return;
		}

		if ( ! $this->is_full_width_template_active( get_queried_object_id() ) ) {
			return;
		}

		wp_enqueue_style(
			self::FULL_WIDTH_CSS_HANDLE,
			trailingslashit( BLOCKSHIFT_DIR_URL ) . 'assets/css/blockshift-full-width-page.css',
			array(),
			defined( 'BLOCKSHIFT_VERSION' ) ? BLOCKSHIFT_VERSION : null
		);
	}

	/**
	 * True when the given page is using the Full Width Page template
	 * (either the classic-theme PHP template or the block-theme registered
	 * template).
	 *
	 * @param int $post_id Post ID.
	 */
	public function is_full_width_template_active( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		$assigned = (string) get_page_template_slug( $post_id );
		if ( self::FULL_WIDTH_PAGE_TEMPLATE_SLUG === $assigned ) {
			return true;
		}

		$block_template_id = self::FULL_WIDTH_TEMPLATE_ID;
		if ( $assigned === $block_template_id ) {
			return true;
		}
		$slug_only = $assigned;
		if ( false !== strpos( $assigned, '//' ) ) {
			$parts     = explode( '//', $assigned, 2 );
			$slug_only = isset( $parts[1] ) ? (string) $parts[1] : $assigned;
		}
		if ( false !== strpos( $block_template_id, '//' ) ) {
			$parts       = explode( '//', $block_template_id, 2 );
			$theirs_slug = isset( $parts[1] ) ? (string) $parts[1] : '';
			if ( '' !== $theirs_slug && $slug_only === $theirs_slug ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Registers blocks from the build folder.
	 */
	public function register_blocks() {
		// auto-register all blocks inside build/blocks:
		$blocks_dir = BLOCKSHIFT_DIR_PATH . '/build/blocks';
		foreach ( glob( $blocks_dir . '/*', GLOB_ONLYDIR ) as $block_dir ) {
			register_block_type( $block_dir );
		}
	}

	/**
	 * Gutenberg Customization.
	 *
	 * Ensures only one instance is loaded or can be loaded.
	 *
	 * @static
	 * @return Gutenberg|null Gutenberg instance.
	 */
	public static function instance(): ?Gutenberg {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Plugin activation hooks.
	 */
	public function activation_hooks() {
	}

	/**
	 * Plugin activation hooks.
	 */
	public function deactivation_hooks() {
	}

	/**
	 * Determine which plugin to load.
	 */
	public function load_plugin(): void {
		$this->init_hooks();
	}

	/**
	 * Collection of hooks.
	 */
	public function init_hooks(): void {
		add_action( 'init', array( $this, 'init' ), 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_filter( 'render_block', array( $this, 'enqueue_assets_for_rendered_block' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'fontawesome_icon_block_enqueue_fontawesome' ) );
		add_action( 'wp_ajax_blockshift_form_submit', array( $this, 'handle_form_submission' ) );
		add_action( 'wp_ajax_nopriv_blockshift_form_submit', array( $this, 'handle_form_submission' ) );
		add_action( 'wp_after_insert_post', array( $this, 'register_post_forms' ), 10, 2 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ), 9999 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_converted_page_css' ), 9999 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_converted_page_css' ), 9999 );
		add_filter( 'wp_theme_json_data_default', array( $this, 'inject_elementor_typography_theme_json' ) );
		add_filter( 'wp_resource_hints', array( $this, 'add_font_resource_hints' ), 10, 2 );
		add_filter( 'render_block_blockshift/google-map', array( $this, 'apply_google_maps_api_key' ), 10, 2 );
		add_filter( 'render_block_core/embed', array( $this, 'apply_video_embed_options' ), 10, 2 );
	}

	/**
	 * Carry the player options of a converted video onto its embed iframe.
	 *
	 * The core/embed block has no autoplay, mute, loop, controls or end-time attributes, so
	 * the conversion keeps them as query arguments of the block URL and this
	 * copies the supported ones to the iframe the provider returned.
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $block         Parsed block, including its attributes.
	 *
	 * @return string
	 */
	public function apply_video_embed_options( $block_content, $block ): string {
		$block_content = (string) $block_content;
		$class_name    = isset( $block['attrs']['className'] ) ? (string) $block['attrs']['className'] : '';
		$url           = isset( $block['attrs']['url'] ) ? (string) $block['attrs']['url'] : '';

		if ( '' === $url || ! in_array( Video_Widget_Handler::EMBED_CLASS, preg_split( '/\s+/', $class_name ), true ) ) {
			return $block_content;
		}

		$query = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$options = array();
		foreach ( array( 'start', 'end', 'autoplay', 'mute', 'muted', 'loop', 'controls' ) as $key ) {
			if ( isset( $query[ $key ] ) && is_numeric( $query[ $key ] ) ) {
				$options[ $key ] = (int) $query[ $key ];
			}
		}

		if ( ! empty( $options['loop'] ) && ! empty( $query['v'] ) && is_string( $query['v'] ) ) {
			$options['playlist'] = preg_replace( '/[^a-zA-Z0-9_-]/', '', $query['v'] );
		}

		$fragment = (string) wp_parse_url( $url, PHP_URL_FRAGMENT );
		if ( ! preg_match( '/^t=\d+s$/', $fragment ) ) {
			$fragment = '';
		}

		if ( empty( $options ) && '' === $fragment ) {
			return $block_content;
		}

		$processor = new \WP_HTML_Tag_Processor( $block_content );
		if ( ! $processor->next_tag( 'iframe' ) ) {
			return $block_content;
		}

		$src = (string) $processor->get_attribute( 'src' );
		if ( '' === $src ) {
			return $block_content;
		}

		$src = add_query_arg( $options, strtok( $src, '#' ) );
		$processor->set_attribute( 'src', '' === $fragment ? $src : $src . '#' . $fragment );
		if ( ! empty( $options['autoplay'] ) ) {
			$processor->set_attribute( 'allow', 'autoplay; fullscreen; picture-in-picture; encrypted-media' );
		}

		return $processor->get_updated_html();
	}

	/**
	 * Swap a Map block's keyless embed for the Google Maps Embed API when the
	 * site owner has stored an API key.
	 *
	 * The key is applied here, at render time, and never written into post
	 * content: saved markup stays byte-identical, every already-converted page
	 * picks the key up at once, and clearing the key restores the keyless embed
	 * without touching a single post. With no key stored this returns the block
	 * exactly as it was saved.
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $block         Parsed block, including its attributes.
	 *
	 * @return string
	 */
	public function apply_google_maps_api_key( $block_content, $block ): string {
		$block_content = (string) $block_content;

		$api_key = Admin_Settings::get_google_maps_api_key();
		if ( '' === $api_key ) {
			return $block_content;
		}

		$attributes = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

		$src = self::build_google_maps_embed_src( $attributes, $api_key );
		if ( '' === $src ) {
			return $block_content;
		}

		$replaced = preg_replace_callback(
			'#(<iframe\b[^>]*\ssrc=")https://maps\.google\.com/maps\?[^"]*(")#i',
			static function ( $matches ) use ( $src ) {
				return $matches[1] . esc_url( $src ) . $matches[2];
			},
			$block_content,
			1
		);

		return null === $replaced ? $block_content : $replaced;
	}

	/**
	 * Build a Maps Embed API URL from a Map block's attributes.
	 *
	 * Mirrors the attribute precedence in src/blocks/google-map/save.js: the
	 * `location` object wins over the legacy flat attributes, and coordinates win
	 * over the address.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $api_key    Google Maps API key.
	 *
	 * @return string Embed URL, or an empty string when the block has no location.
	 */
	private static function build_google_maps_embed_src( array $attributes, string $api_key ): string {
		$location = isset( $attributes['location'] ) && is_array( $attributes['location'] ) ? $attributes['location'] : array();

		$address = '';
		if ( isset( $location['address'] ) && '' !== $location['address'] ) {
			$address = (string) $location['address'];
		} elseif ( isset( $attributes['address'] ) ) {
			$address = (string) $attributes['address'];
		}

		$lat = null;
		if ( isset( $location['lat'] ) && null !== $location['lat'] && '' !== $location['lat'] ) {
			$lat = (float) $location['lat'];
		} elseif ( isset( $attributes['lat'] ) && null !== $attributes['lat'] && '' !== $attributes['lat'] ) {
			$lat = (float) $attributes['lat'];
		}

		$lng = null;
		if ( isset( $location['lng'] ) && null !== $location['lng'] && '' !== $location['lng'] ) {
			$lng = (float) $location['lng'];
		} elseif ( isset( $attributes['lng'] ) && null !== $attributes['lng'] && '' !== $attributes['lng'] ) {
			$lng = (float) $attributes['lng'];
		}

		$zoom = isset( $attributes['zoom'] ) ? (int) $attributes['zoom'] : 14;
		if ( $zoom < 1 || $zoom > 21 ) {
			$zoom = 14;
		}

		if ( null !== $lat && null !== $lng ) {
			$query = $lat . ',' . $lng;
		} elseif ( '' !== $address ) {
			$query = $address;
		} else {
			return '';
		}

		return 'https://www.google.com/maps/embed/v1/place?key=' . rawurlencode( $api_key )
			. '&q=' . rawurlencode( $query )
			. '&zoom=' . $zoom;
	}

	/**
	 * Version string for one of the plugin's own asset files.
	 *
	 * The plugin version alone leaves a stylesheet cached across every change
	 * made within a release, so a fix to the CSS never reaches a browser that
	 * already has the file. The file's own modification time does.
	 *
	 * @param string $relative_path Path inside the plugin, e.g. `assets/css/layout-fixes.css`.
	 */
	private function asset_version( string $relative_path ): string {
		$file = trailingslashit( BLOCKSHIFT_DIR_PATH ) . ltrim( $relative_path, '/' );

		if ( is_readable( $file ) ) {
			$modified = filemtime( $file );
			if ( $modified ) {
				return BLOCKSHIFT_VERSION . '.' . $modified;
			}
		}

		return BLOCKSHIFT_VERSION;
	}

	/**
	 * Enqueue styles for the block editor.
	 */
	public function enqueue_editor_assets(): void {
		wp_enqueue_style(
			'blockshift-layout-fixes',
			BLOCKSHIFT_DIR_URL . '/assets/css/layout-fixes.css',
			array(),
			$this->asset_version( 'assets/css/layout-fixes.css' )
		);

		$this->expose_google_maps_api_key_to_editor();

		$this->enqueue_converted_post_fonts( $this->detect_editor_post_id() );
	}

	/**
	 * Make the optional Google Maps API key readable by the Map block's editor
	 * component, so the editor preview matches what the front end will render.
	 *
	 * The key is not part of any block attribute and is never written into post
	 * content; it only reaches users who can already edit content.
	 */
	private function expose_google_maps_api_key_to_editor(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		if ( ! wp_script_is( 'wp-blocks', 'registered' ) ) {
			return;
		}

		wp_add_inline_script(
			'wp-blocks',
			'window.blockshiftGoogleMap = ' . wp_json_encode(
				array(
					'apiKey'      => Admin_Settings::get_google_maps_api_key(),
					'settingsUrl' => admin_url( 'admin.php?page=blockshift-settings' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Enqueue styles for admin screens.
	 *
	 * Scoped to the screens that need them: this plugin's own screens, which use
	 * the icon font in their UI, and the block editor, where the icon blocks
	 * render. Every other screen in wp-admin - core's and other plugins' - used
	 * to load 102 KB of icon CSS and its webfonts for nothing.
	 */
	public function fontawesome_icon_block_enqueue_fontawesome() {
		if ( ! $this->is_plugin_admin_screen() ) {
			return;
		}

		wp_enqueue_style(
			'font-awesome-custom',
			BLOCKSHIFT_DIR_URL . '/assets/vendor/fontawesome/css/all.min.css',
			array(),
			'6.5.0'
		);

		wp_enqueue_style(
			'blockshift-layout-fixes-admin',
			BLOCKSHIFT_DIR_URL . '/assets/css/layout-fixes.css',
			array(),
			$this->asset_version( 'assets/css/layout-fixes.css' )
		);
	}

	/**
	 * Whether the current admin screen is one of this plugin's own screens, or a
	 * block editor screen where this plugin's blocks can be rendered.
	 */
	private function is_plugin_admin_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the screen slug to decide whether to enqueue an asset; no state changes.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		$plugin_pages = array(
			'blockshift-settings',
			Batch_Convert_Wizard::MENU_SLUG,
			Conversion_Log_Admin::MENU_SLUG,
		);

		if ( '' !== $page && in_array( $page, $plugin_pages, true ) ) {
			return true;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( is_object( $screen ) && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether the post being served carries any of this plugin's content.
	 *
	 * A post the wizard wrote is recognised by its source meta. Anything else
	 * has to contain one of this plugin's blocks or a block carrying one of the
	 * classes conversion adds - matching the word "blockshift" anywhere in the
	 * content also caught posts that merely mention it, such as a link to a
	 * site whose domain contains it.
	 */
	private function current_post_has_plugin_content(): bool {
		if ( ! is_singular() ) {
			return false;
		}

		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 ) {
			return false;
		}

		if ( '' !== (string) get_post_meta( $post_id, '_blockshift_source_id', true ) ) {
			return true;
		}

		$content = (string) get_post_field( 'post_content', $post_id );
		if ( '' === $content || false === strpos( $content, 'blockshift' ) ) {
			return false;
		}

		return self::blocks_contain_plugin_content( parse_blocks( $content ) );
	}

	/**
	 * Whether any block in a parsed tree, at any depth, is plugin content.
	 *
	 * @param array<int, array<string, mixed>> $blocks Blocks as returned by parse_blocks().
	 *
	 * @return bool
	 */
	private static function blocks_contain_plugin_content( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( self::is_plugin_block( $block ) ) {
				return true;
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && self::blocks_contain_plugin_content( $block['innerBlocks'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a single block is one of this plugin's blocks or carries a class
	 * that conversion adds.
	 *
	 * Every converted page, post and header/footer part is wrapped in a group
	 * whose class starts with `blockshift-page-`, so the wrapper alone marks
	 * converted output; the other classes cover sections copied out of it.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 *
	 * @return bool
	 */
	private static function is_plugin_block( array $block ): bool {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( 0 === strpos( $name, 'blockshift/' ) ) {
			return true;
		}

		$class_name = $block['attrs']['className'] ?? '';
		if ( ! is_string( $class_name ) || false === strpos( $class_name, 'blockshift-' ) ) {
			return false;
		}

		foreach ( preg_split( '/\s+/', trim( $class_name ) ) as $token ) {
			if ( 0 === strpos( $token, 'blockshift-page-' ) || in_array( $token, self::PLUGIN_CONTENT_CLASSES, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Load the plugin's front-end assets when a block it styles is rendered.
	 *
	 * The per-post check only sees the queried post. A converted header or
	 * footer part, a synced pattern or a converted post shown in a loop renders
	 * this plugin's markup on pages whose own content has none of it. Block
	 * themes render the whole template before wp_head(), so the assets still
	 * land in the head; on classic themes they print in the footer.
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $block         Parsed block.
	 *
	 * @return string Unchanged block HTML.
	 */
	public function enqueue_assets_for_rendered_block( $block_content, $block ) {
		if ( ! is_admin() && is_array( $block ) && self::is_plugin_block( $block ) ) {
			$this->enqueue_plugin_content_assets();
		}

		return $block_content;
	}

	/**
	 * Enqueue scripts and styles.
	 *
	 * The converted-page fonts and the WooCommerce widget styles decide for
	 * themselves, per post, whether they are needed. Everything else here belongs
	 * to this plugin's own markup, so it is skipped entirely on pages that carry
	 * none of it - which used to be every page on the site.
	 */
	public function enqueue_scripts(): void {
		$this->enqueue_converted_post_fonts();
		$this->enqueue_woocommerce_widget_styles();

		if ( ! $this->current_post_has_plugin_content() ) {
			return;
		}

		$this->enqueue_plugin_content_assets();

		if ( has_block( 'blockshift/icon' ) ) {
			wp_enqueue_style( 'dashicons' );
		}

		if ( has_block( 'blockshift/testimonials' ) ) {
			wp_enqueue_style(
				'swiper-css',
				BLOCKSHIFT_DIR_URL . '/assets/vendor/swiper/swiper-bundle.min.css',
				array(),
				'11.0.0'
			);

			wp_enqueue_script(
				'swiper-js',
				BLOCKSHIFT_DIR_URL . '/assets/vendor/swiper/swiper-bundle.min.js',
				array(),
				'11.0.0',
				true
			);
		}
	}

	/**
	 * Enqueue the assets every piece of this plugin's markup relies on.
	 *
	 * Safe to call more than once per request. The queue is checked rather
	 * than a flag because WordPress dequeues assets enqueued while rendering a
	 * block whose output turns out empty, so an earlier enqueue may have been
	 * undone by the time wp_enqueue_scripts runs.
	 */
	private function enqueue_plugin_content_assets(): void {
		if ( wp_style_is( 'blockshift-layout-fixes', 'enqueued' ) || wp_style_is( 'blockshift-layout-fixes', 'done' ) ) {
			return;
		}

		wp_enqueue_style(
			'font-awesome-custom',
			BLOCKSHIFT_DIR_URL . '/assets/vendor/fontawesome/css/all.min.css',
			array(),
			'6.5.0'
		);

		wp_enqueue_style(
			'blockshift-layout-fixes',
			BLOCKSHIFT_DIR_URL . '/assets/css/layout-fixes.css',
			array(),
			$this->asset_version( 'assets/css/layout-fixes.css' )
		);

		/*
		 * Conversion leaves a note in place of a widget it had no block for.
		 * That note is for whoever edits the page, not for visitors, so the
		 * front end hides it - the editor loads the same stylesheet without
		 * this rule and keeps showing it.
		 */
		if ( empty( wp_styles()->get_data( 'blockshift-layout-fixes', 'after' ) ) ) {
			wp_add_inline_style( 'blockshift-layout-fixes', '.blockshift-unsupported-widget{display:none;}' );
		}

		wp_enqueue_script(
			'blockshift-scripts',
			BLOCKSHIFT_DIR_URL . '/assets/js/scripts.js',
			array( 'jquery' ),
			$this->asset_version( 'assets/js/scripts.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// A form can sit in a template part, so its submission data ships with every converted page.
		wp_localize_script(
			'blockshift-scripts',
			'blockshiftFormData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			)
		);
	}

	/**
	 * Keep the form registry in step with the form blocks a saved post holds.
	 *
	 * The registry maps each form key to the posts that declare it, which is how
	 * the submission handler finds a form's block - on a page or in a template
	 * part - without trusting anything in the request.
	 *
	 * @param int      $post_id Saved post ID.
	 * @param \WP_Post $post    Saved post.
	 *
	 * @return void
	 */
	public function register_post_forms( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || 'revision' === $post->post_type ) {
			return;
		}

		$post_id  = (int) $post_id;
		$keys     = array_keys( self::collect_declared_forms( (string) $post->post_content ) );
		$registry = get_option( self::OPTION_FORM_REGISTRY, array() );
		$registry = is_array( $registry ) ? $registry : array();
		$updated  = $registry;

		foreach ( $updated as $key => $post_ids ) {
			$post_ids = array_values( array_diff( array_map( 'intval', (array) $post_ids ), array( $post_id ) ) );
			if ( empty( $post_ids ) ) {
				unset( $updated[ $key ] );
			} else {
				$updated[ $key ] = $post_ids;
			}
		}

		foreach ( $keys as $key ) {
			$updated[ $key ]   = isset( $updated[ $key ] ) ? $updated[ $key ] : array();
			$updated[ $key ][] = $post_id;
		}

		if ( $updated !== $registry ) {
			update_option( self::OPTION_FORM_REGISTRY, $updated, false );
		}
	}

	/**
	 * The key a form block is submitted under: its ID, or its name when it has none.
	 *
	 * @param array<string, mixed> $attrs Form block attributes.
	 *
	 * @return string
	 */
	private static function get_form_key( array $attrs ): string {
		$form_id = isset( $attrs['formId'] ) ? sanitize_key( (string) $attrs['formId'] ) : '';
		if ( '' !== $form_id ) {
			return $form_id;
		}

		$form_name = isset( $attrs['formName'] ) ? sanitize_text_field( (string) $attrs['formName'] ) : '';

		return '' === $form_name ? self::DEFAULT_FORM_NAME : $form_name;
	}

	/**
	 * Map of form key => block attributes, read out of the form blocks in a piece of post content.
	 *
	 * @param string $content Post content.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function collect_declared_forms( string $content ): array {
		$map = array();

		if ( '' === $content || false === strpos( $content, 'wp:blockshift/form' ) ) {
			return $map;
		}

		self::walk_blocks_for_forms( parse_blocks( $content ), $map );

		return $map;
	}

	/**
	 * Recursive worker for collect_declared_forms().
	 *
	 * @param array<int, array<string, mixed>>    $blocks Parsed blocks.
	 * @param array<string, array<string, mixed>> $map    Accumulator, by reference.
	 */
	private static function walk_blocks_for_forms( array $blocks, array &$map ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( isset( $block['blockName'] ) && 'blockshift/form' === $block['blockName'] ) {
				$attrs                               = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
				$map[ self::get_form_key( $attrs ) ] = $attrs;
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::walk_blocks_for_forms( $block['innerBlocks'], $map );
			}
		}
	}

	/**
	 * Find the block a submission belongs to, on a post that still declares it.
	 *
	 * The page the submission came from is tried first, then the registry, which
	 * covers a form that lives in a template part or a synced pattern. A form on a
	 * page saved before the registry existed is recorded once it is found.
	 *
	 * @param string $form_key Submitted form ID, or form name for a form without one.
	 * @param string $page_url URL of the page the form was submitted from.
	 *
	 * @return array{post_id: int, attrs: array<string, mixed>}|null The declaring post and block attributes, or null.
	 */
	private function find_declared_form( string $form_key, string $page_url ): ?array {
		$registry = get_option( self::OPTION_FORM_REGISTRY, array() );

		// The page the form was sent from goes first: a form key is only unique within one post.
		$candidates = array();
		foreach ( array( $page_url, (string) wp_get_referer() ) as $url ) {
			$candidates[] = '' === $url ? 0 : (int) url_to_postid( $url );
		}

		if ( is_array( $registry ) && isset( $registry[ $form_key ] ) ) {
			$candidates = array_merge( $candidates, array_map( 'intval', (array) $registry[ $form_key ] ) );
		}

		foreach ( array_unique( array_filter( $candidates ) ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
				continue;
			}

			$declared = self::collect_declared_forms( (string) $post->post_content );
			if ( isset( $declared[ $form_key ] ) ) {
				if ( ! is_array( $registry ) || ! in_array( $post_id, (array) ( $registry[ $form_key ] ?? array() ), true ) ) {
					$this->register_post_forms( $post_id, $post );
				}

				return array(
					'post_id' => $post_id,
					'attrs'   => $declared[ $form_key ],
				);
			}
		}

		return null;
	}

	/**
	 * The field definitions of a form block, falling back to the block.json defaults.
	 *
	 * @param array<string, mixed> $attrs Form block attributes.
	 *
	 * @return array<int, array<string, mixed>> Field definitions with a sanitized `customId`.
	 */
	private static function get_form_fields( array $attrs ): array {
		if ( ! isset( $attrs['formFields'] ) || ! is_array( $attrs['formFields'] ) ) {
			return self::DEFAULT_FORM_FIELDS;
		}

		$fields = array();
		foreach ( $attrs['formFields'] as $field ) {
			$key = is_array( $field ) && isset( $field['customId'] ) ? sanitize_key( (string) $field['customId'] ) : '';
			if ( '' === $key ) {
				continue;
			}

			$field['customId']  = $key;
			$field['fieldType'] = isset( $field['fieldType'] ) ? (string) $field['fieldType'] : 'text';
			$fields[]           = $field;
		}

		return $fields;
	}

	/**
	 * Read one submitted field, cleaned according to the type its block declares.
	 *
	 * Choice fields only keep values the block lists as options.
	 *
	 * @param array<string, mixed> $field Field definition.
	 *
	 * @return string The cleaned value, with several choices joined by commas.
	 */
	private static function read_submitted_field( array $field ): string {
		$key = $field['customId'];
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public form on cached pages; see handle_form_submission().
		if ( ! isset( $_POST[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public form on cached pages; every branch below sanitizes the value for its field type.
		$raw = wp_unslash( $_POST[ $key ] );

		if ( in_array( $field['fieldType'], array( 'select', 'radio', 'checkbox' ), true ) ) {
			$allowed = array();
			foreach ( isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array() as $option ) {
				if ( is_array( $option ) && isset( $option['value'] ) ) {
					$allowed[] = (string) $option['value'];
				}
			}

			// A choice field written by an earlier release lists no options and renders as a plain input.
			$is_legacy = empty( $allowed );

			$values = array();
			foreach ( (array) $raw as $value ) {
				if ( is_scalar( $value ) && '' !== (string) $value && ( $is_legacy || in_array( (string) $value, $allowed, true ) ) ) {
					$values[] = sanitize_text_field( (string) $value );
				}
			}

			return implode( ', ', $values );
		}

		if ( ! is_scalar( $raw ) ) {
			return '';
		}

		switch ( $field['fieldType'] ) {
			case 'email':
				return sanitize_email( (string) $raw );
			case 'url':
				return esc_url_raw( (string) $raw );
			case 'textarea':
				return sanitize_textarea_field( (string) $raw );
			case 'acceptance':
				return '' === (string) $raw ? '' : __( 'Yes', 'migrate-off-elementor' );
			default:
				return sanitize_text_field( (string) $raw );
		}
	}

	/**
	 * The transient that counts the submissions accepted from the sender's address.
	 *
	 * @return string Transient name.
	 */
	private static function get_form_throttle_key(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return 'blockshift_form_rl_' . md5( wp_hash( $address ) );
	}

	/**
	 * Report whether the sender's address is over the submission limit.
	 *
	 * @return bool True when this address has submitted too often in the current window.
	 */
	private function is_form_submission_throttled(): bool {
		/**
		 * Filters how many form submissions one IP address may make per throttle window.
		 *
		 * @param int $limit Submissions allowed per window.
		 */
		$limit = (int) apply_filters( 'blockshift_form_submission_limit', self::FORM_SUBMISSION_LIMIT );

		return (int) get_transient( self::get_form_throttle_key() ) >= $limit;
	}

	/**
	 * Count a submission that passed validation against the sender's address.
	 *
	 * A rejected submission is not counted, so a visitor correcting a field is not locked out.
	 */
	private function count_form_submission(): void {
		$key = self::get_form_throttle_key();

		set_transient( $key, (int) get_transient( $key ) + 1, self::FORM_SUBMISSION_WINDOW );
	}

	/**
	 * Enqueue converted post fonts.
	 *
	 * @param int|null $post_id Optional post ID.
	 *
	 * @return void
	 */
	private function enqueue_converted_post_fonts( ?int $post_id = null ): void {
		if ( null === $post_id ) {
			if ( ! is_singular() ) {
				return;
			}
			$post_id = (int) get_queried_object_id();
		}

		if ( $post_id <= 0 ) {
			return;
		}

		$url = Elementor_Fonts_Service::get_post_fonts_url( $post_id );
		if ( '' === $url ) {
			return;
		}

		$handle = 'blockshift-google-fonts-' . md5( $url );
		if ( isset( $this->enqueued_font_handles[ $handle ] ) ) {
			return;
		}

		wp_enqueue_style( $handle, $url, array(), BLOCKSHIFT_VERSION );
		$this->enqueued_font_handles[ $handle ] = true;
	}

	/**
	 * Add Google Fonts preconnect hints.
	 *
	 * @param array  $urls Existing hint entries.
	 * @param string $relation_type Relation type.
	 *
	 * @return array
	 */
	public function add_font_resource_hints( array $urls, string $relation_type ): array {
		if ( 'preconnect' !== $relation_type ) {
			return $urls;
		}

		// Only hint at hosts this response is actually going to use. The font
		// stylesheet is enqueued conditionally, on wp_enqueue_scripts, which runs
		// before wp_resource_hints - so if nothing was enqueued for this request,
		// there is nothing to preconnect to, and a page with no converted fonts
		// must not open a connection to Google.
		if ( empty( $this->enqueued_font_handles ) ) {
			return $urls;
		}

		$urls[] = 'https://fonts.googleapis.com';
		$urls[] = array(
			'href'        => 'https://fonts.gstatic.com',
			'crossorigin' => 'anonymous',
		);

		return $urls;
	}

	/**
	 * Detect current edited post ID in block editor.
	 *
	 * @return int
	 */
	private function detect_editor_post_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['post'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return (int) $_GET['post'];
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( is_object( $screen ) && isset( $screen->post_id ) ) {
			return (int) $screen->post_id;
		}

		global $post;
		if ( is_object( $post ) && isset( $post->ID ) ) {
			return (int) $post->ID;
		}

		return 0;
	}


	/**
	 * Initialize the plugin.
	 */
	public function init(): void {
		Data_Migration::maybe_run();
		$this->register_full_width_page_template();
		Admin_Settings::instance();
		Batch_Convert_Wizard::instance();
		Conversion_Log_Admin::instance();
	}

	/**
	 * Register a reusable full-width page block template for converted pages.
	 */
	public function register_full_width_page_template(): void {
		if ( ! function_exists( 'register_block_template' ) ) {
			return;
		}

		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return;
		}

		if ( ! function_exists( 'register_block_template' ) ) {
			return;
		}

		register_block_template(
			self::FULL_WIDTH_TEMPLATE_ID,
			array(
				'title'       => __( 'Full Width Page', 'migrate-off-elementor' ),
				'description' => __( 'Template for converted full width pages that keeps the active theme header and footer without forcing constrained page layout.', 'migrate-off-elementor' ),
				'post_types'  => array( 'page' ),
				'content'     => sprintf(
					'<!-- wp:template-part {"slug":"header","theme":"%1$s","tagName":"header"} /-->' . "\n\n" .
					'<!-- wp:group {"tagName":"main","className":"blockshift-full-width-page"} -->' . "\n" .
					'<main class="wp-block-group blockshift-full-width-page"><!-- wp:post-content /--></main>' . "\n" .
					'<!-- /wp:group -->' . "\n\n" .
					'<!-- wp:template-part {"slug":"footer","theme":"%1$s","tagName":"footer"} /-->',
					get_stylesheet()
				),
			)
		);
	}

	/**
	 * Handle form submission via AJAX.
	 *
	 * Only a form whose block is declared on a published post is accepted. The
	 * recipient and subject come from what the conversion stored for that post,
	 * never from the request.
	 */
	public function handle_form_submission() {
		/*
		 * No nonce: converted pages are often served from a page cache, and a nonce
		 * baked into the cached HTML expires while the page is still served, so every
		 * submission would then fail. The registry check, the honeypot and the per-IP
		 * throttle below are what protect the form.
		 */
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( $this->is_form_submission_throttled() ) {
			wp_send_json_error(
				array(
					'message' => __( 'Too many submissions. Please try again in a few minutes.', 'migrate-off-elementor' ),
				),
				429
			);
		}

		$form_key = isset( $_POST['form_id'] ) ? sanitize_key( wp_unslash( $_POST['form_id'] ) ) : '';
		if ( '' === $form_key ) {
			$form_key = isset( $_POST['form_name'] ) ? sanitize_text_field( wp_unslash( $_POST['form_name'] ) ) : '';
		}

		$page_url = isset( $_POST['page_url'] ) && is_string( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '';
		$form     = '' === $form_key ? null : $this->find_declared_form( $form_key, $page_url );
		if ( null === $form ) {
			wp_send_json_error(
				array(
					'message' => __( 'This form is not available.', 'migrate-off-elementor' ),
				),
				400
			);
		}

		$attrs           = $form['attrs'];
		$fields          = self::get_form_fields( $attrs );
		$success_message = isset( $attrs['successMessage'] ) && '' !== $attrs['successMessage'] ? sanitize_text_field( (string) $attrs['successMessage'] ) : __( 'Your submission was successful.', 'migrate-off-elementor' );
		$error_message   = isset( $attrs['errorMessage'] ) && '' !== $attrs['errorMessage'] ? sanitize_text_field( (string) $attrs['errorMessage'] ) : __( 'Your submission failed because of an error.', 'migrate-off-elementor' );
		$success         = array(
			'message'  => $success_message,
			'redirect' => isset( $attrs['redirectUrl'] ) ? esc_url_raw( (string) $attrs['redirectUrl'] ) : '',
		);

		// A filled honeypot is a bot: answer as if the mail went out and send nothing.
		$is_bot = ! empty( $_POST['blockshift_hp'] );

		$form_data = array();
		foreach ( $fields as $field ) {
			if ( in_array( $field['fieldType'], array( 'html', 'step' ), true ) ) {
				continue;
			}

			$value = self::read_submitted_field( $field );

			if ( 'honeypot' === $field['fieldType'] ) {
				$is_bot = $is_bot || '' !== $value;
				continue;
			}

			if ( '' === $value && ! empty( $field['required'] ) ) {
				wp_send_json_error(
					array(
						'message' => isset( $attrs['requiredFieldMessage'] ) && '' !== $attrs['requiredFieldMessage'] ? sanitize_text_field( (string) $attrs['requiredFieldMessage'] ) : __( 'This field is required.', 'migrate-off-elementor' ),
						'field'   => $field['customId'],
					),
					400
				);
			}

			$label               = isset( $field['fieldLabel'] ) && '' !== trim( (string) $field['fieldLabel'] ) ? sanitize_text_field( (string) $field['fieldLabel'] ) : ucfirst( str_replace( array( '_', '-' ), ' ', $field['customId'] ) );
			$form_data[ $label ] = $value;
		}

		$this->count_form_submission();

		if ( $is_bot ) {
			wp_send_json_success( $success );
		}

		$stored   = get_post_meta( $form['post_id'], Form_Widget_Handler::SETTINGS_META_KEY, true );
		$settings = is_array( $stored ) && isset( $stored[ $form_key ] ) && is_array( $stored[ $form_key ] ) ? $stored[ $form_key ] : array();

		$recipients = array();
		foreach ( isset( $settings['email_to'] ) && is_array( $settings['email_to'] ) ? $settings['email_to'] : array() as $recipient ) {
			$recipient = sanitize_email( (string) $recipient );
			if ( is_email( $recipient ) ) {
				$recipients[] = $recipient;
			}
		}
		if ( empty( $recipients ) ) {
			$recipients[] = get_option( 'admin_email' );
		}

		$subject = isset( $settings['subject'] ) ? trim( (string) preg_replace( '/[\r\n]+/', ' ', sanitize_text_field( (string) $settings['subject'] ) ) ) : '';
		if ( '' === $subject ) {
			/* translators: %s: name of the WordPress site */
			$subject = sprintf( __( 'New form submission from %s', 'migrate-off-elementor' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		}

		/* translators: %s: name of the WordPress site */
		$message = sprintf( __( "You have received a new form submission from %s:\n\n", 'migrate-off-elementor' ), get_bloginfo( 'name' ) );

		foreach ( $form_data as $label => $value ) {
			$message .= sprintf( "%s: %s\n", $label, $value );
		}

		/* translators: %s: date and time of form submission */
		$message .= sprintf( "\n\n" . __( 'Submitted at: %s', 'migrate-off-elementor' ), current_time( 'mysql' ) );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );

		// Reply-To is only ever an address that passed is_email(), so it cannot carry a second header.
		$reply_to_field = isset( $settings['reply_to_field'] ) ? sanitize_key( (string) $settings['reply_to_field'] ) : '';
		foreach ( $fields as $field ) {
			if ( '' !== $reply_to_field && $field['customId'] === $reply_to_field && 'email' === $field['fieldType'] ) {
				$reply_to = self::read_submitted_field( $field );
				if ( is_email( $reply_to ) ) {
					$headers[] = 'Reply-To: ' . $reply_to;
				}
			}
		}

		if ( wp_mail( $recipients, $subject, $message, $headers ) ) {
			wp_send_json_success( $success );
		}

		wp_send_json_error(
			array(
				'message' => $error_message,
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Enqueue per-post converted CSS when present.
	 *
	 * enqueue_block_assets runs in both frontend and block editor contexts.
	 *
	 * @return void
	 */
	public function enqueue_converted_page_css(): void {
		External_CSS_Service::enqueue_current_post_css();
	}

	/**
	 * Enqueue WooCommerce widget styles based on Elementor widget markers in content.
	 *
	 * @return void
	 */
	private function enqueue_woocommerce_widget_styles(): void {
		if ( ! is_singular() ) {
			return;
		}

		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return;
		}

		$content = (string) get_post_field( 'post_content', $post_id );
		if ( '' === $content ) {
			return;
		}

		$required_handles = $this->get_required_woocommerce_style_handles( $content );
		if ( empty( $required_handles ) ) {
			return;
		}

		$base_url = plugins_url( 'assets/css/woocommerce/', BLOCKSHIFT_FILE );
		foreach ( $required_handles as $handle => $file ) {
			wp_enqueue_style(
				$handle,
				$base_url . $file,
				array(),
				BLOCKSHIFT_VERSION
			);
		}
	}

	/**
	 * Determine WooCommerce widget style handles required for the given content.
	 *
	 * @param string $content Post content to inspect.
	 *
	 * @return array<string, string> Map of handle => file name.
	 */
	private function get_required_woocommerce_style_handles( string $content ): array {

		$required      = array();
		$handle_prefix = 'blockshift-wc-';

		if ( has_block( 'woocommerce/product-button', get_the_ID() )
			|| has_block( 'woocommerce/add-to-cart-form', get_the_ID() )
		) {
			$required[ $handle_prefix . 'add-to-cart' ] = 'widget-wc-product-add-to-cart.css';
		}

		if ( has_block( 'woocommerce/product-price', get_the_ID() ) ) {
			$required[ $handle_prefix . 'price' ] = 'widget-wc-product-price.css';
		}

		if ( has_block( 'woocommerce/product-image', get_the_ID() ) ) {
			$required[ $handle_prefix . 'images' ] = 'widget-wc-product-images.css';
		}

		if ( has_block( 'woocommerce/product-collection', get_the_ID() ) ) {
			$required[ $handle_prefix . 'products' ] = 'widget-wc-products.css';
		}

		if ( has_block( 'woocommerce/product-categories', get_the_ID() ) ) {
			$required[ $handle_prefix . 'archive' ] = 'widget-wc-products-archive.css';
		}

		if (
			strpos( $content, 'woocommerce-tabs' ) !== false
			|| strpos( $content, 'wc-tabs' ) !== false
		) {
			$required[ $handle_prefix . 'tabs' ] = 'widget-wc-product-data-tabs.css';
		}

		if (
			strpos( $content, 'product_meta' ) !== false
		) {
			$required[ $handle_prefix . 'meta' ] = 'widget-wc-product-meta.css';
		}

		if (
			strpos( $content, 'woocommerce-notices-wrapper' ) !== false
			|| strpos( $content, 'wc-block-components-notice-banner' ) !== false
		) {
			$required[ $handle_prefix . 'notices' ] = 'widget-wc-notices.css';
		}

		return $required;
	}


	/**
	 * Inject Elementor kit typography into theme.json defaults.
	 *
	 * @param object $theme_json Theme JSON data object.
	 *
	 * @return object
	 */
	public function inject_elementor_typography_theme_json( $theme_json ) {
		if ( ! is_object( $theme_json ) || ! method_exists( $theme_json, 'get_data' ) ) {
			return $theme_json;
		}

		$data = $theme_json->get_data();
		if ( ! is_array( $data ) ) {
			return $theme_json;
		}

		$body_settings    = Style_Parser::get_elementor_kit_typography( 'body' );
		$heading_settings = Style_Parser::get_elementor_kit_typography( 'headings' );

		$body_rules    = Style_Parser::build_typography_declarations( $body_settings );
		$heading_rules = Style_Parser::build_typography_declarations( $heading_settings );

		$body_typography    = $this->map_typography_rules_to_theme_json( $body_rules );
		$heading_typography = $this->map_typography_rules_to_theme_json( $heading_rules );

		if ( ! empty( $body_typography ) ) {
			$data['styles']['elements']['body']['typography'] = array_merge(
				$data['styles']['elements']['body']['typography'] ?? array(),
				$body_typography
			);
		}

		if ( ! empty( $heading_typography ) ) {
			$data['styles']['elements']['heading']['typography'] = array_merge(
				$data['styles']['elements']['heading']['typography'] ?? array(),
				$heading_typography
			);
		}

		$font_requirements = Elementor_Fonts_Service::get_font_requirements();
		if ( ! empty( $font_requirements ) ) {
			$data['settings']['typography']['fontFamilies'] = $this->merge_theme_json_fonts(
				$data['settings']['typography']['fontFamilies'] ?? array(),
				$font_requirements
			);
		}

		if ( class_exists( '\WP_Theme_JSON_Data' ) ) {
			return new \WP_Theme_JSON_Data( $data, 'default' );
		}

		return $theme_json;
	}

	/**
	 * Convert CSS typography declarations into theme.json typography keys.
	 *
	 * @param array<string, string> $rules CSS rules.
	 *
	 * @return array<string, string>
	 */
	private function map_typography_rules_to_theme_json( array $rules ): array {
		$map = array(
			'font-family'    => 'fontFamily',
			'font-size'      => 'fontSize',
			'font-weight'    => 'fontWeight',
			'line-height'    => 'lineHeight',
			'letter-spacing' => 'letterSpacing',
			'text-transform' => 'textTransform',
			'font-style'     => 'fontStyle',
		);

		$output = array();
		foreach ( $map as $css_key => $json_key ) {
			if ( isset( $rules[ $css_key ] ) && '' !== trim( (string) $rules[ $css_key ] ) ) {
				$output[ $json_key ] = trim( (string) $rules[ $css_key ] );
			}
		}

		return $output;
	}

	/**
	 * Merge font families into theme.json settings without overriding existing ones.
	 *
	 * @param array<int, array<string, string>> $existing Existing font families.
	 * @param array<string, array<int, string>> $requirements Font requirements.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function merge_theme_json_fonts( array $existing, array $requirements ): array {
		$slugs = array();
		foreach ( $existing as $item ) {
			if ( ! is_array( $item ) || empty( $item['slug'] ) ) {
				continue;
			}
			$slugs[ (string) $item['slug'] ] = true;
		}

		foreach ( $requirements as $family => $weights ) {
			$family = trim( (string) $family );
			if ( '' === $family ) {
				continue;
			}

			$slug = Style_Parser::clean_class( $family );
			if ( '' === $slug || isset( $slugs[ $slug ] ) ) {
				continue;
			}

			$existing[]     = array(
				'fontFamily' => $family,
				'name'       => $family,
				'slug'       => $slug,
			);
			$slugs[ $slug ] = true;
		}

		return $existing;
	}
}
