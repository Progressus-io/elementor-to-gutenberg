<?php
/**
 * Main admin settings class for Elementor to Gutenberg conversion.
 *
 * @package Progressus\BlockShift
 */

namespace Progressus\BlockShift\Admin;

use Progressus\BlockShift\Admin\Helper\Block_Builder;
use Progressus\BlockShift\Admin\Layout\Container_Classifier;
use Progressus\BlockShift\Admin\Helper\Style_Parser;
use Progressus\BlockShift\Admin\Helper\Alignment_Helper;
use Progressus\BlockShift\Admin\Helper\External_CSS_Service;
use Progressus\BlockShift\Admin\Helper\External_Style_Collector;
use Progressus\BlockShift\Admin\Helper\Visibility_Helper;
use Progressus\BlockShift\Admin\Helper\Anchor_Helper;
use Progressus\BlockShift\Admin\Helper\Content_Extractor;
use Progressus\BlockShift\Admin\Widget\Atomic_Widget_Handler;
use Progressus\BlockShift\Admin\Widget\Fallback_Widget_Handler;
use Progressus\BlockShift\Admin\Widget\Form_Widget_Handler;
use Progressus\BlockShift\Admin\Widget\Html_Widget_Handler;
use Progressus\BlockShift\Admin\Conversion_Log;
use Progressus\BlockShift\Admin\Conversion_Log_Admin;

use function esc_html;
use function esc_html__;
use function get_option;
use function sanitize_key;
use function current_time;
use function update_option;
use function sanitize_text_field;
use function wp_strip_all_tags;
use function wp_unslash;
use function esc_attr;
use function wp_json_encode;
use function wp_update_post;
use function add_menu_page;
use function add_submenu_page;
use function add_filter;
use function admin_url;
use function sprintf;

defined( 'ABSPATH' ) || exit;

/**
 * Main admin settings class for Elementor to Gutenberg conversion.
 */
class Admin_Settings {
	/**
	 * Singleton instance.
	 *
	 * @var Admin_Settings|null
	 */
	private static $instance = null;

	/**
	 * @var External_Style_Collector|null
	 */
	private $external_css_collector = null;

	/**
	 * Page wrapper placeholder token.
	 */
	private const PAGE_WRAPPER_TOKEN = 'ETG_PAGE_ID_PLACEHOLDER';

	/**
	 * Option key storing the section content width (in pixels) applied to converted
	 * top-level Elementor sections. Matches Elementor's default kit container width
	 * (typically 1140px for Hello / SaaSland kits).
	 */
	private const OPTION_SECTION_CONTENT_WIDTH = 'blockshift_section_content_width';

	/**
	 * Default content width (in pixels) when the user hasn't configured one. 1140px
	 * matches Elementor Hello theme defaults, which most SaaS/marketing kits inherit.
	 */
	private const DEFAULT_SECTION_CONTENT_WIDTH = 1140;

	/**
	 * Option key storing global conversion preferences (currently: copy meta + featured image).
	 */
	private const OPTION_CONVERSION_PREFERENCES = 'blockshift_conversion_preferences';

	/**
	 * Option key for the conversion logging toggle.
	 */
	private const OPTION_CONVERSION_LOGGING = 'blockshift_conversion_logging';

	/**
	 * Active per-conversion log collector (reset before each conversion run).
	 *
	 * @var Conversion_Log|null
	 */
	private ?Conversion_Log $conversion_log = null;

	/**
	 * How deep Template widgets may nest before the conversion stops following them.
	 */
	private const MAX_TEMPLATE_DEPTH = 5;

	/**
	 * Page meta keys that hold a theme's per-page layout settings.
	 *
	 * Astra, GeneratePress, Kadence, OceanWP, Neve and Blocksy.
	 */
	private const THEME_LAYOUT_META_KEYS = array(
		'site-content-layout',
		'ast-site-content-layout',
		'site-content-style',
		'site-sidebar-layout',
		'site-sidebar-style',
		'site-post-title',
		'ast-title-bar-display',
		'ast-featured-img',
		'ast-breadcrumbs-content',
		'ast-main-header-display',
		'ast-hfb-above-header-display',
		'ast-hfb-below-header-display',
		'ast-hfb-mobile-header-display',
		'footer-sml-layout',
		'footer-adv-display',
		'theme-transparent-header-meta',
		'stick-header-meta',
		'_astra_content_layout_flag',
		'_generate-sidebar-layout-meta',
		'_generate-full-width-content',
		'_generate-disable-headline',
		'_generate-disable-post-title',
		'_kad_post_layout',
		'_kad_post_title',
		'_kad_post_transparent',
		'_kad_post_content_style',
		'_kad_post_vertical_padding',
		'_kad_post_feature',
		'ocean_post_layout',
		'ocean_disable_title',
		'ocean_display_header',
		'neve_meta_disable_title',
		'neve_meta_container',
		'blocksy_post_meta_options',
		'blocksy_page_title',
		'page_structure_type',
	);

	/**
	 * Menu Anchor waiting for the next converted block.
	 *
	 * @var string
	 */
	private string $pending_anchor = '';

	/**
	 * IDs of the templates currently being converted in place, outermost first.
	 *
	 * @var array<int, int>
	 */
	private array $template_stack = array();

	/**
	 * Get global conversion preferences with defaults applied.
	 *
	 * @return array{copy_meta_and_featured_image: bool}
	 */
	public static function get_conversion_preferences(): array {
		$raw = get_option( self::OPTION_CONVERSION_PREFERENCES, array() );
		$raw = is_array( $raw ) ? $raw : array();

		return array(
			'copy_meta_and_featured_image' => ! empty( $raw['copy_meta_and_featured_image'] ),
		);
	}

	/**
	 * Whether the global "Copy metadata and featured image" preference is enabled.
	 */
	public static function is_copy_meta_enabled(): bool {
		$prefs = self::get_conversion_preferences();

		return ! empty( $prefs['copy_meta_and_featured_image'] );
	}

	/**
	 * Whether conversion logging is enabled.
	 *
	 * Opt-in. The diagnostic log records the titles and IDs of every converted
	 * item, including drafts and private posts, so it is not written until an
	 * administrator asks for it on the settings screen. An explicit saved
	 * choice - on or off - is always honoured; only the never-saved case
	 * changed, and it now means off.
	 */
	public static function is_logging_enabled(): bool {
		return (bool) get_option( self::OPTION_CONVERSION_LOGGING, false );
	}

	/**
	 * Return the Conversion_Log instance from the most recent conversion run.
	 * Returns null if logging is disabled or no conversion has run yet.
	 */
	public function get_conversion_log(): ?Conversion_Log {
		return $this->conversion_log;
	}

	/**
	 * Get the singleton instance.
	 *
	 * @return Admin_Settings
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_filter( 'plugin_action_links_' . BLOCKSHIFT_BASENAME, array( $this, 'add_plugin_action_links' ) );
		add_filter( 'page_row_actions', array( $this, 'blockshift_add_convert_button' ), 10, 2 );
		add_action( 'admin_post_blockshift_convert_page', array( $this, 'blockshift_handle_convert_page' ) );
		add_action( 'admin_post_blockshift_save_settings', array( $this, 'save_all_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'blockshift_settings_sections', array( $this, 'render_integrations_section' ) );
		add_action( 'blockshift_settings_save', array( $this, 'save_integrations_settings' ) );
	}

	/**
	 * Enqueue the Progressus design-system stylesheet + inline icon engine
	 * on the Settings screen so its .pgs markup is styled and its
	 * <i data-icon> placeholders are replaced with inline SVG.
	 */
	public function enqueue_assets(): void {
		if ( empty( $_GET['page'] ) || 'blockshift-settings' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check on an enqueue hook; nothing is written, so a nonce would be meaningless here.
			return;
		}

		$css_path  = BLOCKSHIFT_DIR_PATH . '/assets/css/batch-wizard.css';
		$icons_path = BLOCKSHIFT_DIR_PATH . '/assets/js/pgs-icons.js';

		wp_enqueue_style(
			'blockshift-pgs-admin',
			plugins_url( 'assets/css/batch-wizard.css', BLOCKSHIFT_MAIN_FILE ),
			array(),
			BLOCKSHIFT_DEBUG && file_exists( $css_path ) ? (string) filemtime( $css_path ) : BLOCKSHIFT_VERSION
		);

		wp_enqueue_script(
			'blockshift-pgs-icons',
			plugins_url( 'assets/js/pgs-icons.js', BLOCKSHIFT_MAIN_FILE ),
			array(),
			BLOCKSHIFT_DEBUG && file_exists( $icons_path ) ? (string) filemtime( $icons_path ) : BLOCKSHIFT_VERSION,
			true
		);
	}

	/**
	 * Save every setting on the Migration Tool page in a single round-trip.
	 *
	 * Why: the page renders one form with all sections so users hit one button.
	 */
	public function save_all_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change plugin settings.', 'migrate-off-elementor' ) );
		}

		check_admin_referer( 'blockshift_save_settings' );

		$prefs_raw = self::read_posted_settings_group( 'blockshift_conversion_preferences' );
		update_option(
			self::OPTION_CONVERSION_PREFERENCES,
			array(
				'copy_meta_and_featured_image' => ! empty( $prefs_raw['copy_meta_and_featured_image'] ),
			),
			false
		);

		$logging_raw = self::read_posted_settings_group( 'blockshift_logging_settings' );
		update_option( self::OPTION_CONVERSION_LOGGING, ! empty( $logging_raw['enabled'] ), false );

		$layout_raw = self::read_posted_settings_group( 'blockshift_layout_settings' );
		$width      = isset( $layout_raw['section_content_width'] ) ? (int) $layout_raw['section_content_width'] : self::DEFAULT_SECTION_CONTENT_WIDTH;
		if ( $width < 320 ) {
			$width = 320;
		}
		if ( $width > 2560 ) {
			$width = 2560;
		}
		update_option( self::OPTION_SECTION_CONTENT_WIDTH, $width, false );

		/**
		 * Fires after the core settings are saved, so add-ons can persist the
		 * fields they rendered via 'blockshift_settings_sections'. The nonce and
		 * capability have already been verified above.
		 *
		 * @since 1.0.0
		 */
		do_action( 'blockshift_settings_save' );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'               => 'blockshift-settings',
					'blockshift_settings_saved' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Read one grouped settings field out of the current POST.
	 *
	 * Every value is run through sanitize_text_field() before it is looked at,
	 * so nothing untrusted survives even as a string; the callers then narrow
	 * each value further to a boolean or a clamped integer.
	 *
	 * The caller is responsible for the capability check and the nonce, both of
	 * which save_all_settings() performs before reaching here - which is what
	 * the annotation below records.
	 *
	 * @param string $field Name of the posted field group.
	 *
	 * @return array<string,mixed>
	 */
	private static function read_posted_settings_group( string $field ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Both the manage_options check and check_admin_referer( 'blockshift_save_settings' ) run in save_all_settings() before this is called.
		if ( ! isset( $_POST[ $field ] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above; the nonce is verified by the caller.
		$raw = map_deep( wp_unslash( $_POST[ $field ] ), 'sanitize_text_field' );

		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Add a Gutenberg conversion action to page row actions.
	 *
	 * @param array<string, mixed> $actions Existing row actions.
	 * @param \WP_Post $post Current post object.
	 *
	 * @return array<string, mixed>
	 */
	public function blockshift_add_convert_button( $actions, $post ) {
		if ( $post->post_type === 'page' ) {
			$json_data = get_post_meta( $post->ID, '_elementor_data', true );
			if ( empty( $json_data ) ) {
				return $actions;
			}
			// Do not mint a nonce for a user the handler will refuse anyway.
			if ( ! self::current_user_can_convert_post( (int) $post->ID ) ) {
				return $actions;
			}
			$url                             = wp_nonce_url(
				admin_url( 'admin-post.php?action=blockshift_convert_page&page_id=' . $post->ID ),
				'blockshift_convert_page_' . $post->ID
			);
			$actions['convert_to_gutenberg'] = '<a href="' . esc_url( $url ) . '">Convert to Gutenberg</a>';
		}

		return $actions;
	}


	/**
	 * Handle the admin convert page action.
	 *
	 * Authorization is two-sided and both sides are required: the caller must be
	 * able to edit the specific source post (which also denies anyone who cannot
	 * read a private or draft source), and must hold the capability that lets
	 * them publish the page this handler creates. A nonce proves intent, not
	 * authority, so it is checked in addition to - never instead of - these.
	 *
	 * The nonce is verified first, before any request input is trusted or acted
	 * on. The only value read ahead of it is the page_id the nonce is scoped to,
	 * which the check itself then binds the request to.
	 *
	 * @return void
	 */
	public function blockshift_handle_convert_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only used to build the page-scoped nonce action verified on the next line; no state is read or changed before check_admin_referer().
		if ( ! isset( $_GET['page_id'] ) ) {
			wp_die( esc_html__( 'Page ID missing.', 'migrate-off-elementor' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same as above; validated by the check_admin_referer() call immediately below.
		$page_id = absint( wp_unslash( $_GET['page_id'] ) );

		// Verify the request originated from the row-action link before trusting
		// any of its input. The nonce action is page-scoped, so this also binds
		// the request to this exact page_id.
		check_admin_referer( 'blockshift_convert_page_' . $page_id );

		if ( ! self::current_user_can_convert_post( $page_id ) ) {
			wp_die(
				esc_html__( 'You do not have permission to convert this page.', 'migrate-off-elementor' ),
				'',
				array( 'response' => 403 )
			);
		}

		// Get JSON template stored in post meta.
		$json_data = get_post_meta( $page_id, '_elementor_data', true );
		if ( empty( $json_data ) ) {
			wp_die( esc_html__( 'No template JSON found for this page.', 'migrate-off-elementor' ) );
		}

		$data['content'] = json_decode( $json_data, true );
		// Convert JSON → Gutenberg blocks
		$blocks = $this->convert_json_to_gutenberg_content( $data );

		// Create new page with blocks
		$new_page_id = $this->insert_new_page( $page_id, $blocks );
		if ( $new_page_id ) {
			$this->finalize_converted_post( (int) $new_page_id, (string) $blocks, true );
			if ( self::source_wants_full_width_template( (int) $page_id ) ) {
				$this->assign_blockshift_full_width_template( (int) $new_page_id );
			}
		}

		if ( $new_page_id ) {
			wp_safe_redirect( admin_url( 'post.php?post=' . $new_page_id . '&action=edit' ) );
			exit;
		}

		wp_die( esc_html__( 'Failed to create Gutenberg page.', 'migrate-off-elementor' ) );
	}

	/**
	 * Whether the current user may convert a specific source post.
	 *
	 * Two checks, both required:
	 *
	 * 1. `edit_post` on the source. This is the meta capability, so it resolves
	 *    against the source's own post type, its author and its status - which
	 *    is what stops a user who cannot read a draft or private post from
	 *    republishing its contents through a conversion.
	 * 2. The `publish_posts` capability of the post type the conversion writes
	 *    into, because the conversion creates a published post.
	 *
	 * @param int    $source_id        Source post ID.
	 * @param string $target_post_type Post type the conversion will create.
	 *
	 * @return bool
	 */
	public static function current_user_can_convert_post( int $source_id, string $target_post_type = 'page' ): bool {
		if ( $source_id <= 0 ) {
			return false;
		}

		if ( ! get_post( $source_id ) instanceof \WP_Post ) {
			return false;
		}

		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			return false;
		}

		$target_type = get_post_type_object( $target_post_type );
		if ( ! $target_type instanceof \WP_Post_Type ) {
			return false;
		}

		return current_user_can( $target_type->cap->publish_posts );
	}

	/**
	 * Detect whether the source page is using one of Elementor's full-width
	 * page templates (Elementor Canvas, Elementor Full Width, Elementor
	 * Header/Footer) or has an explicit full-width Elementor page setting.
	 *
	 * Same logic the batch wizard uses, lifted into a small static helper so
	 * the row-action convert path can reuse it without spinning up the
	 * wizard class.
	 *
	 * @param int $source_id Source Elementor page ID.
	 */
	public static function source_uses_elementor_full_width_template( int $source_id ): bool {
		if ( $source_id <= 0 ) {
			return false;
		}

		$template_slug = (string) get_page_template_slug( $source_id );
		$elementor_templates = array( 'elementor_canvas', 'elementor_full_width', 'elementor_header_footer' );
		if ( in_array( $template_slug, $elementor_templates, true ) ) {
			return true;
		}
		if ( '' !== $template_slug && 0 === strpos( $template_slug, 'elementor' ) ) {
			return true;
		}

		$page_settings = get_post_meta( $source_id, '_elementor_page_settings', true );
		if ( is_array( $page_settings ) ) {
			$page_layout = isset( $page_settings['page_layout'] ) ? (string) $page_settings['page_layout'] : '';
			$template    = isset( $page_settings['template'] ) ? (string) $page_settings['template'] : '';

			if ( '' !== $page_layout && false !== strpos( $page_layout, 'elementor' ) ) {
				return true;
			}
			if ( '' !== $template && false !== strpos( $template, 'elementor' ) ) {
				return true;
			}
			if ( in_array( $page_layout, array( 'canvas', 'full_width', 'elementor_canvas', 'elementor_full_width' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Decide whether the converted page should get the plugin's Full Width
	 * Page template.
	 *
	 * True for a source built on one of Elementor's own full-width templates,
	 * and also for one that reaches the same result through the theme - a kit
	 * page that stays on the default template but switches the theme's own
	 * page title and container off. Both render as a bare canvas in Elementor,
	 * so a converted copy left on the theme's default template suddenly grew a
	 * page title above a design that already has its own heading.
	 *
	 * @param int $source_id Source Elementor page ID.
	 */
	public static function source_wants_full_width_template( int $source_id ): bool {
		if ( self::source_uses_elementor_full_width_template( $source_id ) ) {
			return true;
		}

		return ! self::theme_reads_page_layout_meta() && self::source_hides_theme_page_chrome( $source_id );
	}

	/**
	 * Whether the active theme lays pages out from its own page meta.
	 *
	 * True on a classic theme. The converted page gets the source's layout meta,
	 * so the theme hides the title and container itself and keeps its own content
	 * wrapper. A block theme ignores that meta and needs the plugin's template.
	 */
	public static function theme_reads_page_layout_meta(): bool {
		return ! ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() );
	}

	/**
	 * Detect a source page that turned off the theme's page title or container.
	 *
	 * Themes keep this in their own post meta, so the keys are listed per theme
	 * rather than guessed. `blockshift_theme_page_chrome_meta` lets a site add
	 * the keys for a theme that is not covered here.
	 *
	 * @param int $source_id Source page ID.
	 */
	public static function source_hides_theme_page_chrome( int $source_id ): bool {
		if ( $source_id <= 0 ) {
			return false;
		}

		$keys = array(
			// Astra.
			'site-post-title'              => array( 'disabled' ),
			'ast-title-bar-display'        => array( 'disabled' ),
			'site-content-layout'          => array( 'page-builder', 'plain-container' ),
			// GeneratePress.
			'_generate-disable-post-title' => array( 'true', '1' ),
			'_generate-full-width-content' => array( 'true', '1' ),
			// OceanWP.
			'ocean_disable_title'          => array( 'on', 'enable', '1' ),
			'ocean_post_layout'            => array( 'full-width', 'full-screen' ),
			// Kadence.
			'_kad_post_title'              => array( 'hide', 'disable' ),
			'_kad_post_layout'             => array( 'fullwidth' ),
			// Neve.
			'neve_meta_disable_title'      => array( 'on', '1' ),
			'neve_meta_container'          => array( 'full-width' ),
			// Blocksy.
			'blocksy_page_title'           => array( 'hidden', 'no' ),
			'page_structure_type'          => array( 'type-4' ),
		);

		/**
		 * Filter the post meta that marks a page as rendering without the theme's
		 * title and container.
		 *
		 * @param array<string, array<int, string>> $keys      Meta key => values that mean "hidden".
		 * @param int                               $source_id Source page ID.
		 */
		$keys = (array) apply_filters( 'blockshift_theme_page_chrome_meta', $keys, $source_id );

		foreach ( $keys as $key => $values ) {
			$stored = get_post_meta( $source_id, (string) $key, true );
			if ( ! is_scalar( $stored ) || '' === (string) $stored ) {
				continue;
			}

			if ( in_array( strtolower( (string) $stored ), array_map( 'strtolower', (array) $values ), true ) ) {
				return true;
			}
		}

		return false;
	}
	/**
	 * Assign the Full Width Page template to the converted page.
	 *
	 * Always stores the classic-template path slug (`templates/blockshift-full-width-page.php`)
	 * — the `template_include` filter in class-gutenberg.php intercepts the
	 * request and loads the plugin's template file regardless of whether the
	 * active theme is classic or block-based. Storing the same slug for both
	 * theme types avoids the previous block-theme lookup miss where the slug
	 * `full-width-page` was unrecognized because the block template was
	 * registered under the `progressus-blockshift` namespace rather than the active
	 * theme.
	 *
	 * @param int $target_id Converted page ID.
	 */
	private function assign_blockshift_full_width_template( int $target_id ): void {
		self::assign_full_width_template( $target_id );
	}

	/**
	 * Give a converted page a template that renders its content and nothing else.
	 *
	 * The plugin's PHP template does that on a classic theme. On a block theme it
	 * would take the page out of the block template system altogether, losing the
	 * theme's - or the conversion's own - header and footer parts, so a block
	 * template is created instead: the same header and footer around bare post
	 * content, and no post title above a design that already has its own heading.
	 *
	 * @param int $target_id Converted page ID.
	 */
	public static function assign_full_width_template( int $target_id ): void {
		if ( $target_id <= 0 ) {
			return;
		}

		$slug = '';

		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			$slug = self::ensure_block_full_width_template();
		}

		if ( '' === $slug ) {
			$slug = \Progressus\BlockShift\Gutenberg::FULL_WIDTH_PAGE_TEMPLATE_SLUG;
		}

		update_post_meta( $target_id, '_wp_page_template', $slug );
		delete_post_meta( $target_id, 'wp_template' );
		clean_post_cache( $target_id );
	}

	/**
	 * Create, or refresh, the block template converted pages use.
	 *
	 * @return string Template slug, or an empty string when it could not be saved.
	 */
	private static function ensure_block_full_width_template(): string {
		$theme = get_stylesheet();
		$slug  = 'page-blockshift-full-width';

		$content = implode(
			"\n",
			array(
				sprintf( '<!-- wp:template-part {"slug":"header","theme":"%s","tagName":"header"} /-->', $theme ),
				'<!-- wp:post-content /-->',
				sprintf( '<!-- wp:template-part {"slug":"footer","theme":"%s","tagName":"footer"} /-->', $theme ),
			)
		);

		$existing = get_posts(
			array(
				'post_type'      => 'wp_template',
				'post_status'    => 'any',
				'name'           => $slug,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => $theme,
					),
				),
			)
		);

		$postarr = array(
			'post_title'   => __( 'Converted Page: Full Width', 'migrate-off-elementor' ),
			'post_name'    => $slug,
			'post_content' => wp_slash( $content ),
			'post_status'  => 'publish',
			'post_type'    => 'wp_template',
		);

		if ( ! empty( $existing ) ) {
			$postarr['ID'] = (int) $existing[0];
			$saved         = wp_update_post( $postarr, true );
		} else {
			$saved = wp_insert_post( $postarr, true );
		}

		if ( is_wp_error( $saved ) || ! $saved ) {
			return '';
		}

		wp_set_post_terms( (int) $saved, array( $theme ), 'wp_theme', false );

		return $slug;
	}

	/**
	 * Insert new page with Gutenberg blocks.
	 *
	 * @param int $page_id Page ID.
	 * @param array $blocks Gutenberg blocks.
	 *
	 * @return int New page ID.
	 */
	public function insert_new_page( $page_id, $blocks ): int {
		$source = get_post( $page_id );
		if ( ! $source instanceof \WP_Post ) {
			return 0;
		}

		$new_page_id = wp_insert_post(
			array_merge(
				array(
					'post_title'   => get_the_title( $page_id ) . ' (Gutenberg)',
					'post_type'    => 'page',
					'post_content' => wp_slash( $blocks ),
				),
				self::get_source_visibility_fields( $source )
			)
		);

		if ( ! $new_page_id || is_wp_error( $new_page_id ) ) {
			return 0;
		}

		if ( self::is_copy_meta_enabled() ) {
			self::copy_source_post_meta( (int) $page_id, (int) $new_page_id );
		} else {
			self::copy_theme_layout_meta( (int) $page_id, (int) $new_page_id );
		}

		return (int) $new_page_id;
	}

	/**
	 * Get the fields that decide who can see a post, so a converted copy is never more visible than its source.
	 *
	 * Covers the status, password, publish date (a scheduled source stays scheduled)
	 * and parent. The values are slashed for wp_insert_post().
	 *
	 * @param \WP_Post $source The source post.
	 *
	 * @return array Post fields for wp_insert_post().
	 */
	public static function get_source_visibility_fields( \WP_Post $source ): array {
		return array(
			'post_status'   => $source->post_status,
			'post_password' => wp_slash( $source->post_password ),
			'post_date'     => $source->post_date,
			'post_date_gmt' => $source->post_date_gmt,
			'post_parent'   => (int) $source->post_parent,
		);
	}

	/**
	 * Get the fields that hide an existing copy whose source has become less visible since it was converted.
	 *
	 * Rewriting a copy puts the source's current content into it, so a published
	 * copy must not keep showing a source that is now private, unpublished or
	 * behind a password. A copy is only ever made less visible here: one the user
	 * unpublished or protected stays as it is.
	 *
	 * @param \WP_Post $source The source post.
	 * @param \WP_Post $copy   The existing converted copy.
	 *
	 * @return array Post fields for wp_update_post(), empty when nothing needs to change.
	 */
	public static function get_visibility_downgrade_fields( \WP_Post $source, \WP_Post $copy ): array {
		$fields = array();

		if ( 'publish' === $copy->post_status && in_array( $source->post_status, array( 'draft', 'pending', 'private', 'future' ), true ) ) {
			$fields['post_status'] = $source->post_status;

			if ( 'future' === $source->post_status ) {
				$fields['post_date']     = $source->post_date;
				$fields['post_date_gmt'] = $source->post_date_gmt;
				$fields['edit_date']     = true;
			}
		}

		if ( '' !== $source->post_password && '' === $copy->post_password ) {
			$fields['post_password'] = wp_slash( $source->post_password );
		}

		return $fields;
	}

	/**
	 * Copy the source page's non-Elementor meta onto the converted page.
	 *
	 * Page layout lives in post meta for most themes - Astra stores
	 * `site-content-layout`, `site-sidebar-layout` and the title/featured-image
	 * toggles there, and other themes use their own keys - so a converted page
	 * created without that meta falls back to the theme's boxed default and
	 * renders narrower than the Elementor original even though the blocks are
	 * correct. Elementor's own meta and the plugin's bookkeeping are skipped,
	 * and `_wp_page_template` is left to the caller, which decides between the
	 * source template and the plugin's full-width one.
	 *
	 * @param int  $source_id   Source post ID.
	 * @param int  $target_id   Target post ID.
	 * @param bool $update_mode Whether the conversion is overwriting the source post.
	 */
	public static function copy_source_post_meta( int $source_id, int $target_id, bool $update_mode = false ): void {
		if ( $source_id <= 0 || $target_id <= 0 ) {
			return;
		}

		if ( $update_mode ) {
			$thumbnail_id = get_post_thumbnail_id( $source_id );
			if ( $thumbnail_id ) {
				set_post_thumbnail( $target_id, $thumbnail_id );
			}

			return;
		}

		$meta = get_post_meta( $source_id );

		if ( ! empty( $meta ) ) {
			$skip_keys = array( '_edit_lock', '_edit_last', '_elementor_data', '_wp_page_template', 'wp_template', '_thumbnail_id' );

			// Elementor's data, the plugin's bookkeeping and third-party caches built from the Elementor layout.
			$skip_prefixes = array( '_elementor_', '_blockshift_', '_uag_', '_astra_sites_' );

			foreach ( $meta as $key => $values ) {
				foreach ( $skip_prefixes as $skip_prefix ) {
					if ( 0 === strpos( $key, $skip_prefix ) ) {
						continue 2;
					}
				}
				if ( in_array( $key, $skip_keys, true ) ) {
					continue;
				}

				delete_post_meta( $target_id, $key );

				foreach ( (array) $values as $value ) {
					add_post_meta( $target_id, $key, maybe_unserialize( $value ) );
				}
			}
		}

		$thumbnail_id = get_post_thumbnail_id( $source_id );
		if ( $thumbnail_id ) {
			set_post_thumbnail( $target_id, $thumbnail_id );
		}
	}

	/**
	 * Copy only the theme's page layout meta onto the converted page.
	 *
	 * Runs when the full meta copy is off, so a converted page keeps the source's
	 * layout (full width, no sidebar, transparent header, hidden title) instead of
	 * falling back to the theme's boxed default.
	 *
	 * @param int $source_id Source post ID.
	 * @param int $target_id Target post ID.
	 */
	public static function copy_theme_layout_meta( int $source_id, int $target_id ): void {
		if ( $source_id <= 0 || $target_id <= 0 || $source_id === $target_id ) {
			return;
		}

		/**
		 * Filters the page meta keys that hold a theme's per-page layout settings.
		 *
		 * @since 1.2.2
		 *
		 * @param string[] $keys Meta keys copied from the Elementor page to its converted copy.
		 */
		$keys = (array) apply_filters( 'blockshift_theme_layout_meta_keys', self::THEME_LAYOUT_META_KEYS );

		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( '' === $key || ! metadata_exists( 'post', $source_id, $key ) ) {
				continue;
			}

			delete_post_meta( $target_id, $key );
			foreach ( get_post_meta( $source_id, $key, false ) as $value ) {
				add_post_meta( $target_id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Register the plugin's top-level admin menu and its Settings submenu.
	 *
	 * Why: the user wants the plugin promoted out of "Tools" into the main
	 * dashboard sidebar so it sits alongside other site-wide tools.
	 */
	public function add_admin_menu(): void {
		add_menu_page(
			esc_html__( 'Migrate Off Elementor', 'migrate-off-elementor' ),
			esc_html__( 'Migrate Off Elementor', 'migrate-off-elementor' ),
			'manage_options',
			'blockshift-settings',
			array( $this, 'settings_page_content' ),
			$this->get_menu_icon(),
			76
		);

		add_submenu_page(
			'blockshift-settings',
			esc_html__( 'Settings', 'migrate-off-elementor' ),
			esc_html__( 'Settings', 'migrate-off-elementor' ),
			'manage_options',
			'blockshift-settings',
			array( $this, 'settings_page_content' )
		);

		add_action( 'admin_menu', array( $this, 'reorder_submenu' ), 999 );
	}

	/**
	 * Build the admin-menu icon as a data URI from the bundled BlockShift mark.
	 *
	 * Why: shows the real brand logo in the sidebar (like Elementor) instead of
	 * a generic dashicon. Falls back to the dashicon if the asset is missing.
	 */
	private function get_menu_icon(): string {
		$path = BLOCKSHIFT_DIR_PATH . '/assets/images/blockshift-mark.svg';
		if ( ! file_exists( $path ) ) {
			return 'dashicons-migrate';
		}
		$svg = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a small bundled SVG to build a menu-icon data URI; no remote access.
		if ( ! is_string( $svg ) || '' === $svg ) {
			return 'dashicons-migrate';
		}
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data-URI encoding for a menu icon, not code obfuscation.
	}

	/**
	 * Move Conversion Wizard above Settings in the submenu.
	 */
	public function reorder_submenu(): void {
		global $submenu;
		if ( ! isset( $submenu['blockshift-settings'] ) || ! is_array( $submenu['blockshift-settings'] ) ) {
			return;
		}

		$desired = array(
			Batch_Convert_Wizard::MENU_SLUG,
			Conversion_Log_Admin::MENU_SLUG,
			'blockshift-settings',
		);

		$indexed   = array();
		$remaining = array();
		foreach ( $submenu['blockshift-settings'] as $item ) {
			$slug = isset( $item[2] ) ? (string) $item[2] : '';
			$pos  = array_search( $slug, $desired, true );
			if ( false !== $pos ) {
				$indexed[ (int) $pos ] = $item;
			} else {
				$remaining[] = $item;
			}
		}

		ksort( $indexed );
		$submenu['blockshift-settings'] = array_values( array_merge( $indexed, $remaining ) );
	}

	/**
	 * Add quick links on the Plugins screen.
	 *
	 * @param array<string, string> $links Existing links.
	 *
	 * @return array<string, string>
	 */
	public function add_plugin_action_links( array $links ): array {
		return $links;
	}

	/**
	 * Get direct URL to the migration wizard.
	 */
	private function get_wizard_url(): string {
		return admin_url( 'admin.php?page=' . Batch_Convert_Wizard::MENU_SLUG );
	}

	/**
	 * Render settings page content.
	 */
	public function settings_page_content(): void {
		$copy_meta_enabled = self::is_copy_meta_enabled();
		$current_width    = $this->get_section_content_width_px();
		?>
        <div class="wrap pgs">
        <div class="pgs-screen" data-screen-label="Settings">

            <header class="pgs-pluginhead">
                <span class="pgs-pluginhead__brand"><img class="pgs-pluginhead__logo" src="<?php echo esc_url( BLOCKSHIFT_DIR_URL . '/assets/images/blockshift-logo-full.svg' ); ?>" alt="<?php esc_attr_e( 'BlockShift — Migrate Off Elementor', 'migrate-off-elementor' ); ?>" width="159" height="44" /></span>
            </header>
            <hr class="wp-header-end" style="margin:0;border:0;">

            <div class="pgs-col">
                <div class="pgs-pagetitle">
                    <div>
                        <h1><?php esc_html_e( 'Migrate Off Elementor', 'migrate-off-elementor' ); ?></h1>
                        <p><?php esc_html_e( 'Professional migration tool to convert Elementor layouts into native Gutenberg blocks.', 'migrate-off-elementor' ); ?></p>
                    </div>
                </div>

                <?php if ( isset( $_GET['blockshift_settings_saved'] ) && '1' === $_GET['blockshift_settings_saved'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Post-redirect flag that only decides whether a notice is shown; the save itself is capability- and nonce-checked in save_all_settings(). ?>
                    <div class="pgs-banner pgs-banner--success" role="status">
                        <span class="pgs-banner__icon"><i data-icon="check-circle-2"></i></span>
                        <div class="pgs-banner__body"><span class="pgs-banner__text"><?php esc_html_e( 'Settings saved.', 'migrate-off-elementor' ); ?></span></div>
                    </div>
                <?php endif; ?>

                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'blockshift_save_settings' ); ?>
                    <input type="hidden" name="action" value="blockshift_save_settings" />

                    <div class="pgs-stack" style="gap:var(--gap-section);">

                        <div class="pgs-card">
                            <div class="pgs-card__header">
                                <div>
                                    <div class="pgs-card__eyebrow"><?php esc_html_e( 'Output', 'migrate-off-elementor' ); ?></div>
                                    <div class="pgs-card__title"><?php esc_html_e( 'Layout Settings', 'migrate-off-elementor' ); ?></div>
                                </div>
                            </div>
                            <div class="pgs-card__body">
                                <div class="pgs-setrow">
                                    <div class="pgs-setrow__meta">
                                        <label class="pgs-setrow__label" for="blockshift_section_content_width"><?php esc_html_e( 'Section content width', 'migrate-off-elementor' ); ?></label>
                                        <div class="pgs-setrow__desc"><?php esc_html_e( 'Controls the content width applied to converted top-level Elementor sections. Match this to your Elementor kit\'s container width so converted pages render at the same width as the originals. Typical values: 1140, 1200, 1024. Clamped to 320–2560.', 'migrate-off-elementor' ); ?></div>
                                    </div>
                                    <div class="pgs-setrow__control">
                                        <div class="pgs-field">
                                            <div class="pgs-input">
                                                <input class="pgs-input__el" type="number" id="blockshift_section_content_width" name="blockshift_layout_settings[section_content_width]" value="<?php echo esc_attr( (string) $current_width ); ?>" min="320" max="2560" step="10" />
                                                <span class="pgs-input__affix">px</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="pgs-card">
                            <div class="pgs-card__header">
                                <div>
                                    <div class="pgs-card__eyebrow"><?php esc_html_e( 'Defaults', 'migrate-off-elementor' ); ?></div>
                                    <div class="pgs-card__title"><?php esc_html_e( 'Conversion Preferences', 'migrate-off-elementor' ); ?></div>
                                </div>
                            </div>
                            <div class="pgs-card__body">
                                <div class="pgs-setrow">
                                    <div class="pgs-setrow__meta">
                                        <div class="pgs-setrow__label"><?php esc_html_e( 'Metadata', 'migrate-off-elementor' ); ?></div>
                                        <div class="pgs-setrow__desc"><?php esc_html_e( 'When enabled, every converted page automatically copies post meta fields and the featured image from the source Elementor page. When disabled, the wizard skips this step entirely.', 'migrate-off-elementor' ); ?></div>
                                    </div>
                                    <div class="pgs-setrow__control">
                                        <label class="pgs-check">
                                            <input type="checkbox" class="pgs-check__input" name="blockshift_conversion_preferences[copy_meta_and_featured_image]" value="1" <?php checked( $copy_meta_enabled ); ?> />
                                            <span class="pgs-check__box" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg></span>
                                            <span class="pgs-check__text"><span class="pgs-check__label"><?php esc_html_e( 'Copy metadata and featured image', 'migrate-off-elementor' ); ?></span></span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="pgs-card">
                            <div class="pgs-card__header">
                                <div>
                                    <div class="pgs-card__eyebrow"><?php esc_html_e( 'Visibility', 'migrate-off-elementor' ); ?></div>
                                    <div class="pgs-card__title"><?php esc_html_e( 'Logging', 'migrate-off-elementor' ); ?></div>
                                </div>
                            </div>
                            <div class="pgs-card__body">
                                <div class="pgs-setrow">
                                    <div class="pgs-setrow__meta">
                                        <div class="pgs-setrow__label"><?php esc_html_e( 'Conversion logging', 'migrate-off-elementor' ); ?></div>
                                        <div class="pgs-setrow__desc">
                                            <?php
                                            printf(
                                                wp_kses(
                                                    /* translators: %s: URL to Conversion Log page */
                                                    __( 'Off by default. When enabled, each conversion records which widgets were converted, unsupported, or produced empty output, together with the title and ID of every converted item - including drafts and private posts. View the results in the <a href="%s">Conversion Log</a>. The log keeps the last 300 entries, is written to a protected directory that is not served over the web, and does not affect conversion speed.', 'migrate-off-elementor' ),
                                                    array( 'a' => array( 'href' => array() ) )
                                                ),
                                                esc_url( admin_url( 'admin.php?page=blockshift-conversion-log' ) )
                                            );
                                            ?>
                                        </div>
                                    </div>
                                    <div class="pgs-setrow__control">
                                        <label class="pgs-switch">
                                            <input type="checkbox" role="switch" class="pgs-switch__input" name="blockshift_logging_settings[enabled]" value="1" <?php checked( self::is_logging_enabled() ); ?> />
                                            <span class="pgs-switch__track" aria-hidden="true"></span>
                                            <span class="pgs-switch__text"><span class="pgs-switch__label"><?php esc_html_e( 'Enable conversion logging', 'migrate-off-elementor' ); ?></span></span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>


                        <?php
                        /**
                         * Fires inside the Settings form, after the core sections
                         * and before the Save button. Add-ons render their own
                         * settings cards here; the submitted fields are persisted
                         * via the 'blockshift_settings_save' action.
                         *
                         * @since 1.0.0
                         */
                        do_action( 'blockshift_settings_sections' );
                        ?>

                        <div class="pgs-actions-end">
                            <button type="submit" class="pgs-btn pgs-btn--primary pgs-btn--md"><span class="pgs-btn__icon"><i data-icon="save"></i></span><span><?php esc_html_e( 'Save Settings', 'migrate-off-elementor' ); ?></span></button>
                        </div>

                    </div>
                </form>
            </div>

        </div>
        </div>
		<?php
	}

	/**
	 * Convert JSON data to Gutenberg blocks.
	 *
	 * @param array $json_data The JSON data to convert.
	 *
	 * @return string The converted Gutenberg content.
	 */
	public function convert_json_to_gutenberg_content( array $json_data ): string {
		$this->external_css_collector = new External_Style_Collector();
		External_Style_Collector::set_active( $this->external_css_collector );
		Block_Builder::bootstrap( $this->external_css_collector );

		$this->conversion_log = self::is_logging_enabled() ? new Conversion_Log() : null;
		$this->pending_anchor = '';
		$this->template_stack = array();
		Html_Widget_Handler::reset();
		Form_Widget_Handler::take_pending_settings();

		if ( empty( $json_data['content'] ) || ! is_array( $json_data['content'] ) ) {
			return '';
		}

		$content = $this->parse_elementor_elements( $json_data['content'] );
		if ( '' !== $this->pending_anchor ) {
			$content             .= Anchor_Helper::build_anchor_block( $this->pending_anchor );
			$this->pending_anchor = '';
		}

		$content = $this->wrap_converted_content( $content );

		return Html_Widget_Handler::restore( $content );
	}

	/**
	 * Replace the page wrapper token with the actual post ID.
	 *
	 * @param string $content Content containing the wrapper token.
	 * @param int $post_id Post ID to inject.
	 *
	 * @return string
	 */
	public function replace_page_wrapper_token( string $content, int $post_id ): string {
		if ( '' === $content || $post_id <= 0 ) {
			return $content;
		}

		return str_replace( self::PAGE_WRAPPER_TOKEN, (string) $post_id, $content );
	}

	/**
	 * Finalize converted post content and save external CSS.
	 *
	 * @param int $post_id Post ID.
	 * @param string $content Converted content.
	 * @param bool $update_post Whether to update post content.
	 *
	 * @return string
	 */
	public function finalize_converted_post( int $post_id, string $content, bool $update_post = true ): string {
		if ( $post_id <= 0 ) {
			return $content;
		}

		$updated_content = $this->replace_page_wrapper_token( $content, $post_id );

		if ( $update_post && $updated_content !== $content ) {
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( $updated_content ),
				)
			);
		}

		$css = $this->get_external_css();
		if ( '' !== trim( $css ) ) {
			$css = $this->replace_page_wrapper_token( $css, $post_id );
			External_CSS_Service::save_post_css( $post_id, (string) $css );
		}

		$this->persist_post_used_fonts( $post_id );

		$form_settings = Form_Widget_Handler::take_pending_settings();
		if ( empty( $form_settings ) ) {
			delete_post_meta( $post_id, Form_Widget_Handler::SETTINGS_META_KEY );
		} else {
			update_post_meta( $post_id, Form_Widget_Handler::SETTINGS_META_KEY, $form_settings );
		}

		return $updated_content;
	}


	/**
	 * Render the collected external CSS.
	 *
	 * @return string
	 */
	private function get_external_css(): string {
		if ( null === $this->external_css_collector ) {
			return '';
		}

		return $this->external_css_collector->render_css();
	}

	/**
	 * Persist collected converted-font usage for the target post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	private function persist_post_used_fonts( int $post_id ): void {
		if ( $post_id <= 0 || null === $this->external_css_collector ) {
			return;
		}

		$fonts = $this->external_css_collector->get_font_usage();
		if ( empty( $fonts ) ) {
			delete_post_meta( $post_id, '_blockshift_used_fonts' );
			delete_post_meta( $post_id, '_blockshift_used_fonts_hash' );
			return;
		}

		$hash = md5( (string) wp_json_encode( $fonts ) );

		update_post_meta( $post_id, '_blockshift_used_fonts', $fonts );
		update_post_meta( $post_id, '_blockshift_used_fonts_hash', $hash );
	}

	/**
	 * Wrap converted content in a page-level group for typography scoping.
	 *
	 * @param string $content Converted Gutenberg blocks.
	 *
	 * @return string
	 */
	private function wrap_converted_content( string $content ): string {
		$content = trim( (string) $content );
		if ( '' === $content ) {
			return '';
		}

		$page_class  = $this->get_page_wrapper_class();
		$extra_class = $this->collect_page_typography_rules( $page_class );
		$class_name  = trim( $page_class . ' ' . $extra_class );

		// Zero the block-gap so converted sections butt directly together.
		// Elementor sections have no default vertical gap between them; any
		// section that wants explicit space declares its own margin.
		$attributes = array(
			'align'     => 'full',
			'className' => $class_name,
			'layout'    => $this->build_top_level_constrained_layout(),
			'style'     => array(
				'spacing' => array(
					'blockGap' => '0',
				),
			),
		);

		return Block_Builder::build( 'group', $attributes, $content );
	}

	/**
	 * Build a predictable page wrapper class name.
	 *
	 * @return string
	 */
	private function get_page_wrapper_class(): string {
		return 'blockshift-page-' . self::PAGE_WRAPPER_TOKEN;
	}

	/**
	 * Get the page wrapper class name used during conversion.
	 *
	 * @return string
	 */
	public static function get_page_wrapper_class_name(): string {
		return 'blockshift-page-' . self::PAGE_WRAPPER_TOKEN;
	}

	/**
	 * Collect typography rules for the current conversion into external CSS.
	 *
	 * @param string $page_class Base wrapper class.
	 *
	 * @return string Extra class names for wrapper.
	 */
	private function collect_page_typography_rules( string $page_class ): string {
		if ( null === $this->external_css_collector ) {
			return '';
		}

		$page_class = trim( (string) $page_class );
		if ( '' === $page_class ) {
			return '';
		}

		$body_settings    = Style_Parser::get_elementor_kit_typography( 'body' );
		$heading_settings = Style_Parser::get_elementor_kit_typography( 'headings' );

		$body_rules    = Style_Parser::build_typography_declarations( $body_settings );
		$heading_rules = Style_Parser::build_typography_declarations( $heading_settings );

		$this->external_css_collector->add_font_usage(
			(string) ( $body_rules['font-family'] ?? '' ),
			(string) ( $body_rules['font-weight'] ?? '' ),
			(string) ( $body_rules['font-style'] ?? '' )
		);

		$this->external_css_collector->add_font_usage(
			(string) ( $heading_rules['font-family'] ?? '' ),
			(string) ( $heading_rules['font-weight'] ?? '' ),
			(string) ( $heading_rules['font-style'] ?? '' )
		);

		$extra_classes = array();

		if ( isset( $body_rules['font-family'] ) ) {
			$font_slug = Style_Parser::match_font_family_slug( (string) $body_rules['font-family'] );
			if ( null !== $font_slug && '' !== $font_slug ) {
				$extra_classes[] = 'has-' . Style_Parser::clean_class( $font_slug ) . '-font-family';
				unset( $body_rules['font-family'] );
			}
		}

		if ( isset( $heading_rules['font-family'] ) ) {
			$font_slug = Style_Parser::match_font_family_slug( (string) $heading_rules['font-family'] );
			if ( null !== $font_slug && '' !== $font_slug ) {
				$heading_rules['font-family'] = Style_Parser::build_font_family_preset_value( $font_slug );
			}
		}

		$base_selector = '.' . $page_class;

		if ( ! empty( $body_rules ) ) {
			$this->external_css_collector->register_rule( $base_selector, $body_rules, 'kit-typography-body' );
		}

		if ( ! empty( $heading_rules ) && ! empty( $heading_settings['typography_typography'] ) ) {
			$selectors = array(
				$base_selector . ' h1',
				$base_selector . ' h2',
				$base_selector . ' h3',
				$base_selector . ' h4',
				$base_selector . ' h5',
				$base_selector . ' h6',
				$base_selector . ' .wp-block-heading',
			);
			$this->external_css_collector->register_rule( implode( ', ', $selectors ), $heading_rules, 'kit-typography-headings' );
		}

		return implode( ' ', $extra_classes );
	}

	/**
	 * Gutenberg adds `has-background` class automatically when a Group has a background color/gradient.
	 * If our converter does not add it, block validation will warn because the saved HTML differs.
	 *
	 * @param array $attributes Block attributes.
	 *
	 * @return array
	 */
	private function maybe_add_group_has_background_class( array $attributes ): array {
		$has_background = false;

		if (
			isset( $attributes['style']['color']['background'] )
			&& '' !== trim( (string) $attributes['style']['color']['background'] )
		) {
			$has_background = true;
		}

		if (
			isset( $attributes['style']['color']['gradient'] )
			&& '' !== trim( (string) $attributes['style']['color']['gradient'] )
		) {
			$has_background = true;
		}

		if ( ! $has_background ) {
			return $attributes;
		}

		$existing = isset( $attributes['className'] ) ? (string) $attributes['className'] : '';
		$classes  = preg_split( '/\s+/', $existing );
		$classes  = is_array( $classes ) ? array_filter( $classes ) : array();

		if ( ! in_array( 'has-background', $classes, true ) ) {
			$classes[] = 'has-background';
		}

		$attributes['className'] = trim( implode( ' ', $classes ) );

		return $attributes;
	}

	/**
	 * Parse Elementor elements to Gutenberg blocks.
	 *
	 * @param array $elements The Elementor elements array.
	 *
	 * @return string The converted Gutenberg block content.
	 */
	public function parse_elementor_elements( array $elements ): string {
		$blocks = '';
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			$blocks .= $this->render_element( $element, true );
		}

		return $blocks;
	}

	/**
	 * Convert Elementor elements that sit inside a widget, such as the item containers of a nested accordion.
	 *
	 * @param array $elements The Elementor elements array.
	 *
	 * @return string The converted Gutenberg block content.
	 */
	public function parse_nested_elements( array $elements ): string {
		$blocks = '';
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			$blocks .= $this->render_element( $element, false );
		}

		return $blocks;
	}

	/**
	 * Render an Elementor element into block markup, keeping its "hide on device" settings.
	 *
	 * @param array $element      Elementor element.
	 * @param bool  $is_top_level Whether the element sits at the top of the page.
	 *
	 * @return string Block markup.
	 */
	private function render_element( array $element, bool $is_top_level = false ): string {
		$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();

		$anchor               = $this->pending_anchor;
		$this->pending_anchor = '';

		$output = Visibility_Helper::apply( $this->render_element_markup( $element, $is_top_level ), $settings );
		if ( '' === $anchor ) {
			return $output;
		}

		if ( '' !== trim( $output ) ) {
			return Anchor_Helper::apply( $output, $anchor );
		}

		if ( '' === $this->pending_anchor ) {
			$this->pending_anchor = $anchor;

			return $output;
		}

		return Anchor_Helper::build_anchor_block( $anchor );
	}

	/**
	 * Convert the widgets that need the pipeline itself rather than a handler.
	 *
	 * A Menu Anchor is held back for the next block, and a Template widget or a
	 * global widget is replaced by the converted template it points to.
	 *
	 * @param array  $element     Elementor widget element.
	 * @param string $widget_type Elementor widget type.
	 *
	 * @return string|null Block markup, or null when the widget is an ordinary one.
	 */
	private function render_pipeline_widget( array $element, string $widget_type ): ?string {
		$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();

		if ( 'menu-anchor' === $widget_type ) {
			$this->pending_anchor = Anchor_Helper::sanitize( (string) ( $settings['anchor'] ?? '' ) );

			return '';
		}

		$template_id = 0;
		if ( 'template' === $widget_type ) {
			$template_id = (int) ( $settings['template_id'] ?? 0 );
		} elseif ( 'global' === $widget_type || ! empty( $element['templateID'] ) ) {
			$template_id = (int) ( $element['templateID'] ?? 0 );
		}

		if ( $template_id <= 0 ) {
			return 'template' === $widget_type || 'global' === $widget_type ? '' : null;
		}

		return $this->render_template( $template_id, $widget_type );
	}

	/**
	 * Convert the Elementor data of a saved template in place.
	 *
	 * @param int    $template_id Template post ID.
	 * @param string $widget_type Widget type that references the template.
	 *
	 * @return string Block markup, empty when the template is missing, unreadable or already being converted.
	 */
	private function render_template( int $template_id, string $widget_type ): string {
		if ( in_array( $template_id, $this->template_stack, true ) || count( $this->template_stack ) >= self::MAX_TEMPLATE_DEPTH ) {
			if ( null !== $this->conversion_log ) {
				/* translators: %d: Elementor template ID. */
				$this->conversion_log->record_warning( $widget_type, sprintf( __( 'Template %d includes itself, so the nested copy was skipped.', 'migrate-off-elementor' ), $template_id ) );
			}

			return '';
		}

		$template = get_post( $template_id );
		if ( ! $template instanceof \WP_Post || ( 'publish' !== $template->post_status && ! current_user_can( 'edit_post', $template_id ) ) ) {
			if ( null !== $this->conversion_log ) {
				/* translators: %d: Elementor template ID. */
				$this->conversion_log->record_warning( $widget_type, sprintf( __( 'Template %d is missing or cannot be read, so its content was not converted.', 'migrate-off-elementor' ), $template_id ) );
			}

			return '';
		}

		$data = get_post_meta( $template_id, '_elementor_data', true );
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		if ( ! is_array( $data ) || empty( $data ) ) {
			if ( null !== $this->conversion_log ) {
				/* translators: %d: Elementor template ID. */
				$this->conversion_log->record_warning( $widget_type, sprintf( __( 'Template %d has no Elementor content, so nothing was converted from it.', 'migrate-off-elementor' ), $template_id ) );
			}

			return '';
		}

		$this->template_stack[] = $template_id;
		$output                 = $this->parse_nested_elements( $data );
		array_pop( $this->template_stack );

		return $output;
	}

	/**
	 * Convert an Elementor 4 atomic layout element, which nests other elements.
	 *
	 * @param array $element Atomic element such as a div block, flexbox, tabs or accordion.
	 *
	 * @return string Block markup.
	 */
	private function render_atomic_container( array $element ): string {
		$children = is_array( $element['elements'] ?? null ) ? $element['elements'] : array();
		$inner    = trim( $this->parse_nested_elements( $children ) );

		if ( '' === $inner ) {
			$settings = Atomic_Widget_Handler::unwrap( is_array( $element['settings'] ?? null ) ? $element['settings'] : array() );
			$inner    = trim( ( new Fallback_Widget_Handler() )->render_items( Content_Extractor::extract( is_array( $settings ) ? $settings : array() ) ) );
		}

		if ( '' === $inner ) {
			return '';
		}

		$direction = Atomic_Widget_Handler::read_flex_direction( $element );
		if ( 'row' === $direction ) {
			return Block_Builder::build(
				'group',
				array(
					'layout' => array(
						'type'     => 'flex',
						'flexWrap' => 'wrap',
					),
				),
				$inner
			);
		}

		return Block_Builder::build( 'group', array( 'layout' => array( 'type' => 'default' ) ), $inner );
	}

	/**
	 * Record how a widget converted, warning when content it held did not make it into the output.
	 *
	 * @param string $widget_type Elementor widget type.
	 * @param array  $settings    Widget settings.
	 * @param string $output      Block markup produced for the widget.
	 *
	 * @return void
	 */
	private function log_widget_result( string $widget_type, array $settings, string $output ): void {
		if ( null === $this->conversion_log ) {
			return;
		}

		$expected = Content_Extractor::extract_plain_texts( $settings );

		if ( '' === trim( $output ) ) {
			if ( empty( $expected ) ) {
				$this->conversion_log->record_empty_output( $widget_type );
			} else {
				$this->conversion_log->record_content_lost( $widget_type, $expected );
			}

			return;
		}

		// Block comments stay in the haystack because some blocks keep their text in attributes only.
		$haystack = (string) preg_replace_callback(
			'/\\\\u([0-9a-fA-F]{4})/',
			static function ( array $matches ): string {
				return (string) mb_convert_encoding( pack( 'H*', $matches[1] ), 'UTF-8', 'UTF-16BE' );
			},
			str_replace( array( '<!--', '-->' ), ' ', Html_Widget_Handler::restore( $output ) )
		);
		$haystack = Content_Extractor::normalize_text( $haystack );
		$missing  = array();
		foreach ( $expected as $text ) {
			if ( false === strpos( $haystack, $text ) ) {
				$missing[] = $text;
			}
		}

		if ( empty( $missing ) ) {
			$this->conversion_log->record_converted( $widget_type );
		} else {
			$this->conversion_log->record_partial_output( $widget_type, $missing );
		}
	}

	/**
	 * Render an Elementor element into block markup.
	 *
	 * @param array $element      Elementor element.
	 * @param bool  $is_top_level Whether the element sits at the top of the page.
	 *
	 * @return string Block markup.
	 */
	private function render_element_markup( array $element, bool $is_top_level = false ): string {
		$el_type = $element['elType'] ?? '';
		if ( 'container' === $el_type ) {
			return $this->render_container( $element, $is_top_level );
		}

		if ( 'section' === $el_type ) {
			return $this->render_legacy_section( $element, $is_top_level );
		}

		if ( 'column' === $el_type ) {
			return $this->render_legacy_column( $element );
		}

		if ( 'widget' === $el_type || isset( $element['widgetType'] ) ) {
			$widget_type = (string) ( $element['widgetType'] ?? '' );
			$settings    = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();

			$output = $this->render_pipeline_widget( $element, $widget_type );
			if ( null !== $output ) {
				if ( null !== $this->conversion_log ) {
					$this->conversion_log->record_converted( $widget_type );
				}

				return $output;
			}

			if ( 0 === strpos( $widget_type, 'e-' ) ) {
				$settings            = Atomic_Widget_Handler::unwrap( $settings );
				$settings            = is_array( $settings ) ? $settings : array();
				$element['settings'] = $settings;
			}

			$handler = Widget_Handler_Factory::get_handler( $widget_type );
			if ( null !== $handler ) {
				$output = $handler->handle( $element );
				$this->log_widget_result( $widget_type, $settings, $output );

				return $output;
			}

			if ( null !== $this->conversion_log ) {
				$this->conversion_log->record_unsupported( $widget_type );
			}

			return ( new Fallback_Widget_Handler() )->handle( $element );
		}

		if ( is_string( $el_type ) && 0 === strpos( $el_type, 'e-' ) ) {
			return $this->render_atomic_container( $element );
		}

		if ( null !== $this->conversion_log ) {
			$this->conversion_log->record_unsupported( $element['elType'] ?? 'unknown' );
		}
		return $this->render_placeholder_block( $element );
	}

	/**
	 * Render a legacy section element.
	 *
	 * @param array $element Elementor section element.
	 */
	private function render_legacy_section( array $element, bool $is_top_level = false ): string {
		$children = is_array( $element['elements'] ?? null ) ? $element['elements'] : array();
		$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();

		$attributes = Style_Parser::parse_container_styles( $settings );
		$attributes = $this->add_legacy_unique_class( $attributes, $element );

		$column_children = array();
		foreach ( $children as $child ) {
			if ( ! is_array( $child ) || ! isset( $child['elType'] ) || 'column' !== $child['elType'] ) {
				continue;
			}

			$column_children[] = $child;
		}

		if ( count( $column_children ) >= 2 ) {
			$inner_html = '';
			foreach ( $column_children as $column_element ) {
				$content = $this->render_element( $column_element );
				if ( '' === trim( $content ) ) {
					continue;
				}

				$inner_html .= $content;
			}

			if ( '' === trim( $inner_html ) ) {
				return '';
			}

			if ( $is_top_level ) {
				$split           = $this->split_section_attrs_for_wrap( $attributes );
				$inner_attr      = $this->propagate_flex_gap_to_inner( $split['inner'], $settings );
				$columns_block   = Block_Builder::build( 'columns', $inner_attr, $inner_html );

				return $this->wrap_top_level_columns_in_group( $split['outer'], $settings, $columns_block );
			}

			return Block_Builder::build( 'columns', $attributes, $inner_html );
		}

		$inner_html = '';
		foreach ( $children as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}

			$inner_html .= $this->render_element( $child, false );
		}

		if ( '' === trim( $inner_html ) ) {
			return '';
		}

		if ( $is_top_level ) {
			$attributes           = $this->apply_full_width_section_attributes( $attributes, $settings );
			$attributes['layout'] = $this->section_content_layout( $settings );
		}

		return Block_Builder::build( 'group', $attributes, $inner_html );
	}

	/**
	 * Render a legacy column element.
	 *
	 * @param array $element Elementor column element.
	 */
	private function render_legacy_column( array $element ): string {
		$children = is_array( $element['elements'] ?? null ) ? $element['elements'] : array();
		$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();

		$attributes = Style_Parser::parse_container_styles( $settings );
		$attributes = $this->add_legacy_unique_class( $attributes, $element );

		$width_value = null;
		if ( isset( $settings['_inline_size'] ) && is_numeric( $settings['_inline_size'] ) && (float) $settings['_inline_size'] > 0 ) {
			$width_value = (float) $settings['_inline_size'];
		} elseif ( isset( $settings['_column_size'] ) && is_numeric( $settings['_column_size'] ) && (float) $settings['_column_size'] > 0 ) {
			$width_value = (float) $settings['_column_size'];
		}

		if ( null !== $width_value ) {
			$rounded             = round( $width_value, 2 );
			$attributes['width'] = rtrim( rtrim( number_format( $rounded, 2, '.', '' ), '0' ), '.' ) . '%';
		}

		$inner_html = '';
		foreach ( $children as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}

			$inner_html .= $this->render_element( $child );
		}

		if ( null !== $width_value && '' === trim( $inner_html ) && null !== $this->external_css_collector ) {
			$unique_class = Style_Parser::get_element_unique_class( $element );
			if ( '' !== $unique_class ) {
				$this->external_css_collector->register_rule(
					'.' . $unique_class,
					array( 'min-width' => (string) $attributes['width'] ),
					'empty-column-spacer'
				);
			}
		}

		return Block_Builder::build( 'column', $attributes, $inner_html );
	}

	/**
	 * Add legacy element unique class to block attributes.
	 *
	 * @param array $attributes Block attributes.
	 * @param array $element Elementor element.
	 */
	private function add_legacy_unique_class( array $attributes, array $element ): array {
		$unique_class = Style_Parser::get_element_unique_class( $element );
		if ( '' === $unique_class ) {
			return $attributes;
		}

		return $this->add_class_to_attributes( $attributes, $unique_class );
	}

	/**
	 * Render a container element based on layout classification.
	 *
	 * @param array $element Elementor container element.
	 */
	private function render_container( array $element, bool $is_top_level = false ): string {
		$children           = is_array( $element['elements'] ?? null ) ? $element['elements'] : array();
		$container_settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
		$container_attr     = Style_Parser::parse_container_styles( $container_settings );
		$container_attr     = $this->apply_container_background_overlay( $container_attr, $container_settings );
		$container_attr     = $this->apply_container_gap( $container_attr, $container_settings );

		$min_height_setting = $container_settings['min_height'] ?? null;

		$has_min_height = false;
		if ( is_array( $min_height_setting ) ) {
			$has_min_height = isset( $min_height_setting['size'] ) && '' !== $min_height_setting['size'];
		} elseif ( null !== $min_height_setting && '' !== $min_height_setting ) {
			$has_min_height = true;
		}

		$parent_has_background = ! empty( $container_settings['background_image'] )
		                         || ! empty( $container_settings['_background_image'] );

		$propagate_min_height = $has_min_height && ! $parent_has_background;

		$child_blocks = array();
		$child_data   = array();

		foreach ( $children as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}

			if ( $propagate_min_height && isset( $child['elType'] ) && 'container' === $child['elType'] ) {
				$child_settings = is_array( $child['settings'] ?? null ) ? $child['settings'] : array();

				$child_has_background = ! empty( $child_settings['background_image'] )
				                        || ! empty( $child_settings['_background_image'] );

				if ( $child_has_background && empty( $child_settings['min_height'] ) ) {
					$child_settings['min_height'] = $min_height_setting;
					$child['settings']            = $child_settings;
				}
			}

			$child_data[] = array(
				'element' => $child,
				'content' => $this->render_element( $child, false ),
			);
		}

		$child_count       = count( $children );
		$container_classes = Container_Classifier::get_element_classes( $element );

		$container_attr     = $this->apply_container_class_adjustments( $container_attr, $container_classes );
		$justify_content    = $this->detect_container_justify_content( $container_settings );
		$vertical_alignment = $this->detect_container_vertical_alignment( $container_settings );
		if ( null !== $vertical_alignment ) {
			$container_attr['verticalAlignment'] = $vertical_alignment;

			$class = 'are-vertically-aligned-' . sanitize_html_class( $vertical_alignment );
			if ( empty( $container_attr['className'] ) ) {
				$container_attr['className'] = $class;
			} else {
				$container_attr['className'] .= ' ' . $class;
			}
		}

		$child_blocks = ! empty( $child_data )
			? array_map(
				static function ( array $data ): string {
					return $data['content'] ?? '';
				},
				$child_data
			)
			: array();

		$wraps_columns_style = Container_Classifier::is_grid( $element )
			|| Container_Classifier::should_use_columns( $element )
			|| Container_Classifier::is_row( $element, $child_count )
			|| Container_Classifier::is_vertical_stack( $element );

		if ( $is_top_level && $wraps_columns_style ) {
			$split          = $this->split_section_attrs_for_wrap( $container_attr );
			$outer_attr     = $split['outer'];
			$inner_attr     = $this->propagate_flex_gap_to_inner( $split['inner'], $container_settings );

			if ( Container_Classifier::is_grid( $element ) ) {
				$columns     = Container_Classifier::get_grid_column_count( $element, $child_count );
				$inner_block = $this->render_grid_group( $inner_attr, $child_data, $columns );
			} elseif ( Container_Classifier::should_use_columns( $element ) ) {
				$inner_block = $this->render_columns_group( $inner_attr, $child_data, $justify_content );
			} elseif ( Container_Classifier::is_row( $element, $child_count ) ) {
				$inner_block = $this->render_row_group( $inner_attr, $child_blocks, $justify_content, $vertical_alignment );
			} else {
				$inner_block = $this->render_vertical_stack_group( $inner_attr, $child_blocks, $justify_content );
			}

			if ( '' === trim( $inner_block ) ) {
				return '';
			}

			return $this->wrap_top_level_columns_in_group( $outer_attr, $container_settings, $inner_block );
		}

		if ( Container_Classifier::is_grid( $element ) ) {
			$columns = Container_Classifier::get_grid_column_count( $element, $child_count );

			return $this->render_grid_group( $container_attr, $child_data, $columns );
		}

		if ( Container_Classifier::should_use_columns( $element ) ) {
			return $this->render_columns_group( $container_attr, $child_data, $justify_content );
		}

		if ( Container_Classifier::is_row( $element, $child_count ) ) {
			return $this->render_row_group( $container_attr, $child_blocks, $justify_content, $vertical_alignment );
		}

		if ( Container_Classifier::is_vertical_stack( $element ) ) {
			return $this->render_vertical_stack_group( $container_attr, $child_blocks, $justify_content );
		}

		$layout_type = $this->wants_full_width_content( $container_settings, $container_classes ) ? 'default' : 'constrained';

		if ( $is_top_level ) {
			$container_attr           = $this->apply_full_width_section_attributes( $container_attr, $container_settings );
			$container_attr['layout'] = $this->section_content_layout( $container_settings, $container_classes );

			// render_group will set layout from $attributes['layout'] when present.
			return $this->render_group( $container_attr, $child_blocks, $layout_type );
		}

		return $this->render_group( $container_attr, $child_blocks, $layout_type );
	}

	/**
	 * Give a converted container Elementor's own spacing between its children.
	 *
	 * Elementor puts a fixed gap (20px unless the container overrides it) between the
	 * widgets in a container. Left alone, a converted group instead inherits whatever
	 * `blockGap` the active theme happens to use, so the whole page drifts out of its
	 * original vertical rhythm.
	 *
	 * @param array $attributes Gutenberg block attributes.
	 * @param array $settings   Elementor container settings.
	 *
	 * @return array
	 */
	private function apply_container_gap( array $attributes, array $settings ): array {
		if ( isset( $attributes['style']['spacing']['blockGap'] ) ) {
			return $attributes;
		}

		$gap  = '20px';
		$data = $settings['flex_gap'] ?? null;

		if ( is_array( $data ) ) {
			$unit  = isset( $data['unit'] ) && is_string( $data['unit'] ) ? $data['unit'] : 'px';
			$value = null;

			foreach ( array( 'row', 'size', 'column' ) as $key ) {
				if ( isset( $data[ $key ] ) && is_numeric( $data[ $key ] ) ) {
					$value = (string) (float) $data[ $key ];
					break;
				}
			}

			if ( null !== $value && in_array( $unit, array( 'px', 'em', 'rem', '%' ), true ) ) {
				$gap = $value . $unit;
			}
		}

		$attributes['style']['spacing']['blockGap'] = $gap;

		return $attributes;
	}

	/**
	 * Reproduce an Elementor container's background overlay.
	 *
	 * Elementor paints the overlay on a pseudo-element stacked between the container
	 * background and its children. Gutenberg has no equivalent attribute, so without
	 * this a hero that relied on a dark overlay for text contrast converts to the bare
	 * photograph and the copy on top of it becomes hard to read.
	 *
	 * @param array $attributes Gutenberg block attributes.
	 * @param array $settings   Elementor container settings.
	 *
	 * @return array
	 */
	private function apply_container_background_overlay( array $attributes, array $settings ): array {
		$type = $settings['background_overlay_background'] ?? '';
		if ( ! is_string( $type ) || 'classic' !== strtolower( trim( $type ) ) ) {
			return $attributes;
		}

		/*
		 * The colour may be a literal, or a reference into the Elementor kit / theme
		 * palette stored under `__globals__`. Reading only the literal dropped the
		 * overlay entirely on any section that picked its colour from the palette,
		 * which is how most kits are built.
		 */
		$globals   = is_array( $settings['__globals__'] ?? null ) ? $settings['__globals__'] : array();
		$candidates = array(
			$settings['background_overlay_color'] ?? '',
			$globals['background_overlay_color'] ?? '',
		);

		$color = '';
		foreach ( $candidates as $candidate ) {
			if ( '' === $candidate || null === $candidate ) {
				continue;
			}
			$resolved = Style_Parser::resolve_elementor_color_reference( $candidate );
			if ( ! empty( $resolved['color'] ) ) {
				$color = (string) $resolved['color'];
				break;
			}
		}

		if ( '' === $color ) {
			return $attributes;
		}

		// Elementor defaults the overlay opacity to 0.5; an explicit 0 means "no overlay".
		$opacity     = 0.5;
		$raw_opacity = $settings['background_overlay_opacity'] ?? null;
		if ( is_array( $raw_opacity ) && isset( $raw_opacity['size'] ) && is_numeric( $raw_opacity['size'] ) ) {
			$opacity = (float) $raw_opacity['size'];
		} elseif ( is_numeric( $raw_opacity ) ) {
			$opacity = (float) $raw_opacity;
		}

		if ( $opacity <= 0 ) {
			return $attributes;
		}
		$opacity = min( 1.0, $opacity );

		/*
		 * With nothing to sit on top of, the overlay is just a translucent fill - so
		 * express it as the group's own background colour. That renders identically
		 * (same colour, same compositing) while staying a standard core attribute, so
		 * the colour shows up in the editor's background control and stays editable.
		 * A pseudo-element would have rendered the same but been invisible to the editor.
		 */
		if ( ! $this->container_has_background_layer( $settings ) ) {
			$rgba = Style_Parser::to_rgba_string( $color, $opacity );

			if ( '' !== $rgba ) {
				$attributes['style']['color']['background'] = $rgba;

				return $this->maybe_add_group_has_background_class( $attributes );
			}
		}

		$collector = External_Style_Collector::get_active();
		if ( ! $collector instanceof External_Style_Collector ) {
			return $attributes;
		}

		$overlay = array(
			'content'          => '""',
			'position'         => 'absolute',
			'inset'            => '0',
			'pointer-events'   => 'none',
			'background-color' => $color,
			'opacity'          => rtrim( rtrim( number_format( $opacity, 2, '.', '' ), '0' ), '.' ),
		);

		$class = 'blockshift-ovl-' . substr( md5( (string) wp_json_encode( $overlay ) ), 0, 10 );

		$collector->register_rule( '.' . $class, array( 'position' => 'relative' ), 'background-overlay' );
		$collector->register_rule( '.' . $class . '::before', $overlay, 'background-overlay' );
		$collector->register_rule(
			'.' . $class . ' > *',
			array(
				'position' => 'relative',
				'z-index'  => '1',
			),
			'background-overlay'
		);

		return $this->add_class_to_attributes( $attributes, $class );
	}

	/**
	 * Whether a container paints anything the overlay would have to sit on top of.
	 *
	 * Only an image, gradient or video makes the overlay genuinely a *layer*. A plain
	 * background colour beneath it could be flattened, but the two are kept separate
	 * here so an existing colour is never silently overwritten.
	 *
	 * @param array $settings Elementor container settings.
	 *
	 * @return bool
	 */
	private function container_has_background_layer( array $settings ): bool {
		$globals = is_array( $settings['__globals__'] ?? null ) ? $settings['__globals__'] : array();

		$layer_keys = array(
			'background_image',
			'_background_image',
			'background_video_link',
			'background_slideshow_gallery',
		);

		foreach ( $layer_keys as $key ) {
			$value = $settings[ $key ] ?? null;

			if ( is_array( $value ) ) {
				if ( ! empty( $value['url'] ) || ! empty( $value['id'] ) ) {
					return true;
				}
				continue;
			}

			if ( ! empty( $value ) ) {
				return true;
			}
		}

		$type = $settings['background_background'] ?? '';
		if ( is_string( $type ) && in_array( strtolower( trim( $type ) ), array( 'gradient', 'video', 'slideshow' ), true ) ) {
			return true;
		}

		// A colour already on the container would be hidden if we replaced it.
		if ( ! empty( $settings['background_color'] ) || ! empty( $globals['background_color'] ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Apply shared full-width behavior when Elementor section/container is intended to span viewport width.
	 *
	 * @param array $attributes Gutenberg block attributes.
	 * @param array $settings Elementor element settings.
	 */
	private function apply_full_width_section_attributes( array $attributes, array $settings ): array {
		/*
		 * "Boxed" in Elementor caps the width of a container's *content*, not of
		 * the container: the element still spans the viewport and still carries the
		 * background. Treating boxed as a narrow section shrank the background with
		 * it, so a dark header bar ended at the content width instead of running
		 * edge to edge. The content stays capped through the constrained layout
		 * this section is given separately.
		 */
		$attributes['align'] = 'full';
		$attributes          = $this->add_class_to_attributes( $attributes, 'blockshift-full-width-section' );

		$this->register_full_width_section_css();

		return $attributes;
	}

	/**
	 * Register the shared CSS for .blockshift-full-width-section.
	 *
	 * Historically this registered `width:100vw; margin-inline:calc(50% - 50vw)` to
	 * force a full-bleed, but that combines poorly with WP's native `alignfull`:
	 * on pages with a vertical scrollbar 100vw includes the scrollbar gutter while
	 * the parent's 100% does not, producing a horizontal-scroll overflow bug.
	 *
	 * Gutenberg's constrained layout + `align:"full"` already stretches the section
	 * to the viewport edge correctly (and is scrollbar-safe), so we no longer need
	 * a custom rule. The class name is kept as a targetable hook for theme CSS.
	 */
	private function register_full_width_section_css(): void {
		// Intentional no-op; see docblock.
	}

	/**
	 * Wrap a rendered wp:columns block in a full-width constrained wp:group.
	 *
	 * This mirrors Elementor's default visual behavior for top-level sections:
	 * the outer wrapper stretches to the viewport (and carries background/padding),
	 * while the inner columns stay within the theme's content width via
	 * layout: constrained.
	 *
	 * @param array  $section_attributes Attributes that belong to the section as a whole
	 *                                   (background, padding, margin, border, className, etc.).
	 * @param array  $settings           Raw Elementor settings for the section.
	 * @param string $columns_inner_html Already-built wp:columns block markup.
	 */
	private function wrap_top_level_columns_in_group( array $section_attributes, array $settings, string $columns_inner_html ): string {
		$outer_attrs = $section_attributes;
		$outer_attrs = $this->apply_full_width_section_attributes( $outer_attrs, $settings );
		$outer_attrs = $this->maybe_add_group_has_background_class( $outer_attrs );

		// Per-section width mode:
		//   - Sections explicitly marked full_width / stretched / content_width:full
		//     in Elementor want their CONTENT to fill the viewport — no inner cap.
		//     We emit `layout:default` so the wp:group does not constrain children.
		//   - All other sections get the boxed treatment: alignfull background,
		//     constrained inner content at the kit container width.
		$outer_attrs['layout'] = $this->section_content_layout( $settings );

		return Block_Builder::build( 'group', $outer_attrs, $columns_inner_html );
	}

	/**
	 * Pick the layout a converted top-level section should use.
	 *
	 * A section whose Elementor content width is "full" wants its children to
	 * reach the viewport edges; constraining them to the kit width made those
	 * sections visibly narrower than the original. Everything else keeps the
	 * boxed treatment.
	 *
	 * @param array $settings Elementor element settings.
	 * @param array $classes  Classes captured for the element, when available.
	 */
	private function section_content_layout( array $settings, array $classes = array() ): array {
		if ( $this->wants_full_width_content( $settings, $classes ) ) {
			return array( 'type' => 'default' );
		}

		$layout = $this->build_top_level_constrained_layout();

		/*
		 * A boxed Elementor container can narrow its own content (`boxed_width`),
		 * which is how kits build centred hero copy. Falling back to the kit width
		 * let that copy run the full container and changed how the text wrapped.
		 */
		$boxed = $this->read_section_boxed_width( $settings );
		if ( '' !== $boxed ) {
			$layout['contentSize'] = $boxed;
			$layout['wideSize']    = $boxed;
		}

		return $layout;
	}

	/**
	 * Read the width a boxed section pins its own content to.
	 *
	 * Containers store it as `boxed_width`; legacy sections store the same idea
	 * in `content_width`, which is a slider there and a keyword on containers -
	 * hence the array check rather than a plain read.
	 *
	 * @param array $settings Elementor element settings.
	 *
	 * @return string CSS length, or an empty string when the section does not set one.
	 */
	private function read_section_boxed_width( array $settings ): string {
		foreach ( array( 'boxed_width', 'content_width' ) as $key ) {
			$value = $settings[ $key ] ?? null;
			if ( ! is_array( $value ) || ! is_numeric( $value['size'] ?? null ) ) {
				continue;
			}

			$size = (float) $value['size'];
			if ( $size <= 0 ) {
				continue;
			}

			$unit = isset( $value['unit'] ) ? (string) $value['unit'] : 'px';
			if ( ! in_array( $unit, array( 'px', '%', 'em', 'rem', 'vw' ), true ) ) {
				$unit = 'px';
			}

			return ( (float) (int) $size === $size ? (string) (int) $size : (string) $size ) . $unit;
		}

		return '';
	}


	/**
	 * Detect a full-width content width on either a container or a legacy section.
	 *
	 * Containers store it as `content_width: "full"`; a container rendered by
	 * Elementor also carries the `e-con-full` class, which is the only signal
	 * available when the element's classes were captured but its settings were
	 * not.
	 *
	 * @param array $settings Elementor element settings.
	 * @param array $classes  Classes captured for the element.
	 */
	private function wants_full_width_content( array $settings, array $classes = array() ): bool {
		if ( in_array( 'e-con-full', $classes, true ) ) {
			return true;
		}

		return $this->section_wants_full_width_content( $settings );
	}

	/**
	 * Detect whether an Elementor section explicitly opts into full-viewport
	 * content (i.e. its inner content should fill the viewport, not the
	 * 1140-ish content size). True for sections that set any of:
	 *   - `layout: "full_width"`
	 *   - `stretch_section: "section-stretched"` / `"yes"`
	 *   - `content_width: "full_width"` / `"full"`
	 *
	 * Boxed sections (and unset/default) return false — they get the
	 * standard `layout:constrained` inner behavior.
	 *
	 * @param array $settings Elementor element settings.
	 */
	private function section_wants_full_width_content( array $settings ): bool {
		$layout = isset( $settings['layout'] ) ? strtolower( (string) $settings['layout'] ) : '';
		if ( 'full_width' === $layout ) {
			return true;
		}

		$stretch = isset( $settings['stretch_section'] ) ? strtolower( (string) $settings['stretch_section'] ) : '';
		if ( 'section-stretched' === $stretch || 'yes' === $stretch ) {
			return true;
		}

		$content_width = isset( $settings['content_width'] ) ? strtolower( (string) $settings['content_width'] ) : '';
		if ( 'full_width' === $content_width || 'full' === $content_width ) {
			return true;
		}

		return false;
	}

	/**
	 * Split a section's parsed attributes into "outer wrapper" and "inner layout
	 * container" buckets when wrapping a top-level multi-column section.
	 *
	 * The outer wp:group keeps everything that belongs to the section as a whole
	 * (background, padding, margin, border, className). The inner wp:columns picks
	 * up structural pieces that govern the column-row layout itself — chiefly
	 * `style.dimensions.minHeight`, so the column row stretches to the section's
	 * declared height (e.g. Elementor's `min_height: 88vh` hero) and bg-image
	 * spacer columns inside actually fill that height instead of collapsing.
	 *
	 * @param array $section_attributes Original section attributes.
	 * @return array{outer: array, inner: array}
	 */
	private function split_section_attrs_for_wrap( array $section_attributes ): array {
		$outer = $section_attributes;
		$inner = array();

		if ( isset( $outer['style']['dimensions']['minHeight'] ) ) {
			if ( ! isset( $inner['style'] ) || ! is_array( $inner['style'] ) ) {
				$inner['style'] = array();
			}
			if ( ! isset( $inner['style']['dimensions'] ) || ! is_array( $inner['style']['dimensions'] ) ) {
				$inner['style']['dimensions'] = array();
			}

			$inner['style']['dimensions']['minHeight'] = $outer['style']['dimensions']['minHeight'];

			unset( $outer['style']['dimensions']['minHeight'] );
			if ( empty( $outer['style']['dimensions'] ) ) {
				unset( $outer['style']['dimensions'] );
			}
			if ( isset( $outer['style'] ) && empty( $outer['style'] ) ) {
				unset( $outer['style'] );
			}
		}

		return array(
			'outer' => $outer,
			'inner' => $inner,
		);
	}

	/**
	 * Apply Elementor's `flex_gap` setting to inner column/grid attributes as
	 * `style.spacing.blockGap`. This makes converted sections honor the
	 * author's chosen column-to-column gap (Elementor v3 containers expose
	 * this via `flex_gap.column` or `flex_gap.size`).
	 *
	 * Without this, wp:columns falls back to its default ~32px gap, which
	 * does not match sections that authored a different gap (often `0`).
	 *
	 * @param array $inner_attrs Inner wp:columns attributes to mutate.
	 * @param array $settings    Source Elementor settings for the parent section/container.
	 *
	 * @return array Mutated inner attributes.
	 */
	private function propagate_flex_gap_to_inner( array $inner_attrs, array $settings ): array {
		if ( empty( $settings['flex_gap'] ) || ! is_array( $settings['flex_gap'] ) ) {
			return $inner_attrs;
		}

		$gap_data = $settings['flex_gap'];

		// Prefer the explicit column gap; fall back to the linked `size`.
		$value = null;
		foreach ( array( 'column', 'size' ) as $key ) {
			if ( ! isset( $gap_data[ $key ] ) ) {
				continue;
			}
			$candidate = $gap_data[ $key ];
			if ( '' === $candidate || null === $candidate ) {
				continue;
			}
			if ( is_numeric( $candidate ) ) {
				$value = (string) (int) $candidate;
				break;
			}
		}

		if ( null === $value ) {
			return $inner_attrs;
		}

		$unit = isset( $gap_data['unit'] ) && '' !== $gap_data['unit'] ? (string) $gap_data['unit'] : 'px';

		// Only known absolute/relative CSS units we trust here.
		if ( ! in_array( $unit, array( 'px', 'em', 'rem', '%' ), true ) ) {
			$unit = 'px';
		}

		$css = $value . $unit;

		if ( ! isset( $inner_attrs['style'] ) || ! is_array( $inner_attrs['style'] ) ) {
			$inner_attrs['style'] = array();
		}
		if ( ! isset( $inner_attrs['style']['spacing'] ) || ! is_array( $inner_attrs['style']['spacing'] ) ) {
			$inner_attrs['style']['spacing'] = array();
		}

		$inner_attrs['style']['spacing']['blockGap'] = $css;

		return $inner_attrs;
	}

	/**
	 * Build the layout attribute for a top-level constrained group.
	 *
	 * Declaring contentSize/wideSize explicitly frees the converted page from
	 * inheriting the theme's global content width — every converted section matches
	 * the Elementor kit width the user configured, without needing a theme.json edit.
	 *
	 * @return array
	 */
	private function build_top_level_constrained_layout(): array {
		$width = $this->get_section_content_width_css();

		return array(
			'type'        => 'constrained',
			'contentSize' => $width,
			'wideSize'    => $width,
		);
	}

	/**
	 * Get the configured section content width as a CSS length (e.g. "1140px").
	 */
	private function get_section_content_width_css(): string {
		return $this->get_section_content_width_px() . 'px';
	}

	/**
	 * Get the configured section content width in pixels. Clamped to [320, 2560] to
	 * avoid accidental zero/negative values breaking every converted page.
	 *
	 * Resolution order (first non-empty wins):
	 *   1. Plugin option `blockshift_section_content_width` (user override).
	 *   2. Elementor's active kit `container_width` setting (auto-detected).
	 *   3. The hard-coded plugin default (1140 — Hello / SaaSland baseline).
	 *
	 * Auto-detect lets users get pixel-correct conversion without ever opening
	 * the plugin Settings page if their Elementor kit already declares a
	 * container width.
	 */
	private function get_section_content_width_px(): int {
		$raw    = get_option( self::OPTION_SECTION_CONTENT_WIDTH, '' );
		$option = is_numeric( $raw ) ? (int) $raw : 0;

		if ( $option > 0 ) {
			return $this->clamp_content_width( $option );
		}

		$kit_width = $this->read_elementor_kit_container_width();
		if ( $kit_width > 0 ) {
			return $this->clamp_content_width( $kit_width );
		}

		return self::DEFAULT_SECTION_CONTENT_WIDTH;
	}

	/**
	 * Clamp a content-width value to a sane range so a corrupt setting
	 * cannot zero-out every converted page.
	 */
	private function clamp_content_width( int $value ): int {
		if ( $value < 320 ) {
			return 320;
		}
		if ( $value > 2560 ) {
			return 2560;
		}

		return $value;
	}

	/**
	 * Read the active Elementor kit's `container_width` setting (in px).
	 *
	 * Elementor stores per-site layout defaults on a "kit" post whose ID
	 * lives in the `elementor_active_kit` option. The kit's
	 * `_elementor_page_settings` meta carries `container_width` which is the
	 * value Elementor uses for boxed-layout sections. Reading it lets us
	 * default to whatever the user already set in Elementor → Site Settings.
	 *
	 * @return int Width in pixels, or 0 if unavailable.
	 */
	private function read_elementor_kit_container_width(): int {
		$kit_id = (int) get_option( 'elementor_active_kit', 0 );
		if ( $kit_id <= 0 ) {
			return 0;
		}

		$settings = get_post_meta( $kit_id, '_elementor_page_settings', true );
		if ( ! is_array( $settings ) ) {
			return 0;
		}

		$container = $settings['container_width'] ?? null;

		if ( is_array( $container ) ) {
			$size = $container['size'] ?? null;
			$unit = isset( $container['unit'] ) ? (string) $container['unit'] : 'px';

			if ( null === $size || '' === $size || 'px' !== $unit ) {
				return 0;
			}

			$numeric = is_numeric( $size ) ? (int) $size : 0;

			return max( 0, $numeric );
		}

		if ( is_numeric( $container ) ) {
			return max( 0, (int) $container );
		}

		return 0;
	}

	/**
	 * Render a Gutenberg group with constrained layout.
	 *
	 * @param array $attributes Block attributes.
	 * @param array $child_blocks Rendered child blocks.
	 */
	private function render_group( array $attributes, array $child_blocks, string $layout_type = 'constrained' ): string {
		if ( ! isset( $attributes['layout'] ) || ! is_array( $attributes['layout'] ) || empty( $attributes['layout'] ) ) {
			$attributes['layout'] = array( 'type' => $layout_type );
		} elseif ( ! isset( $attributes['layout']['type'] ) ) {
			$attributes['layout']['type'] = $layout_type;
		}

		$attributes = $this->maybe_add_group_has_background_class( $attributes );

		if ( null !== $this->external_css_collector ) {
			$attributes = $this->external_css_collector->externalize_attrs( 'group', $attributes );
		}

		$inner_html = implode( '', $child_blocks );

		$inner_html = trim( (string) $inner_html );
		if ( '' === $inner_html ) {
			return '';
		}

		return Block_Builder::build( 'group', $attributes, $inner_html );
	}

	/**
	 * Render a Gutenberg group with flex layout for row containers.
	 *
	 * @param array       $attributes         Block attributes.
	 * @param array       $child_blocks       Rendered child blocks.
	 * @param string|null $justify_content    Optional content justification.
	 * @param string|null $vertical_alignment Optional cross-axis alignment (top/center/bottom).
	 */
	private function render_row_group( array $attributes, array $child_blocks, ?string $justify_content = null, ?string $vertical_alignment = null ): string {
		if ( null === $justify_content || '' === $justify_content ) {
			$justify_content = 'space-between';
		}

		$attributes['layout'] = array(
			'type'           => 'flex',
			'justifyContent' => $justify_content,
			'flexWrap'       => 'wrap',
		);

		/*
		 * In a row, Elementor's vertical alignment is align-items, which the flex layout
		 * expresses natively. The are-vertically-aligned-* class means a column container
		 * to layout-fixes.css, which turns any group carrying it into a flex column and
		 * stacked the row's children on top of each other.
		 */
		if ( null !== $vertical_alignment ) {
			$attributes['layout']['verticalAlignment'] = $vertical_alignment;
		}
		unset( $attributes['verticalAlignment'] );
		if ( isset( $attributes['className'] ) ) {
			$attributes['className'] = trim( (string) preg_replace( '/(^|\s)are-vertically-aligned-\S+/', '', $attributes['className'] ) );
			if ( '' === $attributes['className'] ) {
				unset( $attributes['className'] );
			}
		}

		$attributes = $this->maybe_add_group_has_background_class( $attributes );

		$inner_html = implode( '', $child_blocks );

		$inner_html = trim( (string) $inner_html );
		if ( '' === $inner_html ) {
			return '';
		}

		return Block_Builder::build( 'group', $attributes, implode( '', $child_blocks ) );
	}

	/**
	 * Render a Gutenberg group for vertical flex stacks (Elementor column-direction containers).
	 *
	 * @param array $attributes Block attributes.
	 * @param array $child_blocks Rendered child blocks.
	 * @param string|null $justify_content Optional content justification (left/center/right/space-between).
	 */
	private function render_vertical_stack_group( array $attributes, array $child_blocks, ?string $justify_content = null ): string {
		if ( null === $justify_content || '' === $justify_content ) {
			/*
			 * Elementor stretches a column container's children across its full width,
			 * so each child's own alignment decides where its content sits. Falling back
			 * to a flex layout here instead shrink-wrapped every child and pinned it to
			 * the left, which knocked centred images and text out of position.
			 */
			$attributes = $this->maybe_add_group_has_background_class( $attributes );
			$inner_html = trim( implode( '', $child_blocks ) );

			if ( '' === $inner_html ) {
				return '';
			}

			return Block_Builder::build( 'group', $attributes, $inner_html );
		}

		$attributes['layout'] = array(
			'type'           => 'flex',
			'orientation'    => 'vertical',
			'justifyContent' => $justify_content,
		);
		$attributes           = $this->maybe_add_group_has_background_class( $attributes );

		$inner_html = implode( '', $child_blocks );

		$inner_html = trim( (string) $inner_html );
		if ( '' === $inner_html ) {
			return '';
		}

		return Block_Builder::build( 'group', $attributes, implode( '', $child_blocks ) );
	}

	/**
	 * Render a Gutenberg grid layout group.
	 *
	 * @param array $attributes Block attributes.
	 * @param array $child_blocks Rendered child blocks.
	 * @param int $columns Number of columns.
	 */
	private function render_grid_group( array $attributes, array $child_data, int $columns ): string {
		$attributes['layout'] = array(
			'type'        => 'grid',
			'columnCount' => max( 1, $columns ),
		);
		$attributes           = $this->maybe_add_group_has_background_class( $attributes );

		$inner_html = '';
		foreach ( $child_data as $child ) {
			$content = $child['content'] ?? '';
			$content = trim( (string) $content );
			if ( '' === $content ) {
				continue;
			}

			$cell_attributes = array( 'layout' => array( 'type' => 'constrained' ) );
			$hide_classes    = Visibility_Helper::get_class_name( is_array( $child['element']['settings'] ?? null ) ? $child['element']['settings'] : array() );
			if ( '' !== $hide_classes ) {
				$cell_attributes['className'] = $hide_classes;
			}

			$inner_html .= Block_Builder::build( 'group', $cell_attributes, $content );
		}

		$inner_html = trim( (string) $inner_html );
		if ( '' === $inner_html ) {
			return '';
		}

		return Block_Builder::build( 'group', $attributes, $inner_html );
	}

	/**
	 * Render a Gutenberg columns block for typical three/four card rows.
	 *
	 * @param array $attributes Block attributes for core/columns.
	 * @param array $child_data Child element data with rendered content.
	 * @param string|null $justify_content Optional content justification (left/center/right/space-between).
	 */
	private function render_columns_group( array $attributes, array $child_data, ?string $justify_content = null ): string {
		$inner_html         = '';
		$columns_alignments = array();

		foreach ( $child_data as $child ) {
			$element = isset( $child['element'] ) && is_array( $child['element'] ) ? $child['element'] : array();
			$content = isset( $child['content'] ) ? $child['content'] : '';

			if (
				isset( $element['elType'] ) && 'container' === $element['elType']
				&& empty( $element['elements'] )
			) {
				$settings       = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
				$container_attr = Style_Parser::parse_container_styles( $settings );

				if ( ! empty( $container_attr['style']['background']['image'] ) ) {
					if ( ! isset( $container_attr['style']['dimensions'] ) ) {
						$container_attr['style']['dimensions'] = array();
					}
					$container_attr['style']['dimensions']['minHeight'] = '100%';

					$content = Block_Builder::build( 'group', $container_attr, '' );
				}
			}

			if ( '' === $content ) {
				$is_spacer_container = isset( $element['elType'] )
					&& 'container' === $element['elType']
					&& null !== $this->get_column_width( $element );

				if ( ! $is_spacer_container ) {
					continue;
				}
			}

			$width    = $this->get_column_width( $element );
			$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();

			// Compute vertical alignment for this column.
			$computed_styles = Style_Parser::get_computed_styles( $element );
			$vertical_align  = null;

			// 1. First, respect explicit align-self if present.
			if ( isset( $computed_styles['align-self'] ) ) {
				$vertical_align = $this->map_align_self_to_vertical_alignment( $computed_styles['align-self'] );
			}

			// 2. Fallback: infer from container direction + justify/align options.
			if ( null === $vertical_align && ! empty( $settings ) ) {
				$direction = isset( $settings['flex_direction'] ) ? (string) $settings['flex_direction'] : '';

				// For flex-direction: column, Elementor uses flex_justify_content for vertical alignment.
				if ( 'column' === $direction || '' === $direction ) {
					$keys = array(
						'flex_justify_content',
						'content_position',
						'vertical_align',
						'v_align',
					);
				} else {
					// For rows, vertical axis is align-items / vertical_align.
					$keys = array(
						'flex_align_items',
						'content_position',
						'vertical_align',
						'v_align',
					);
				}

				$alignment = Alignment_Helper::detect_alignment( $settings, $keys );

				if ( '' !== $alignment ) {
					$alignment = strtolower( trim( (string) $alignment ) );

					switch ( $alignment ) {
						case 'center':
						case 'middle':
							$vertical_align = 'center';
							break;
						case 'bottom':
						case 'end':
							$vertical_align = 'bottom';
							break;
						case 'top':
						case 'start':
							$vertical_align = 'top';
							break;
						default:
							$vertical_align = null;
							break;
					}
				}
			}

			$column_attrs = array();

			if ( null !== $width ) {
				$column_attrs['width'] = $width;
			}

			if ( null !== $vertical_align ) {
				$column_attrs['verticalAlignment'] = $vertical_align;
				$columns_alignments[]              = $vertical_align;
			}

			$hide_classes = Visibility_Helper::get_class_name( $settings );
			if ( '' !== $hide_classes ) {
				$column_attrs['className'] = $hide_classes;
			}

			$attrs_json = '';
			if ( ! empty( $column_attrs ) ) {
				$attrs_json = ' ' . serialize_block_attributes( $column_attrs );
			}

			$style_attr  = '';
			$class_names = array( 'wp-block-column' );

			if ( null !== $width ) {
				$style_attr = ' style="flex-basis:' . esc_attr( $width ) . '"';
			}

			if ( null !== $vertical_align ) {
				$class_names[] = 'is-vertically-aligned-' . sanitize_html_class( $vertical_align );
			}

			if ( '' !== $hide_classes ) {
				$class_names[] = $hide_classes;
			}

			$inner_html .= sprintf(
				'<!-- wp:column%s --><div class="%s"%s>%s</div><!-- /wp:column -->',
				$attrs_json,
				esc_attr( implode( ' ', $class_names ) ),
				$style_attr,
				$content
			);
		}

		if ( '' === $inner_html ) {
			return '';
		}

		// If all columns share the same vertical alignment, mirror it on the parent columns block.
		if ( ! empty( $columns_alignments ) ) {
			$unique = array_unique( $columns_alignments );
			if ( 1 === count( $unique ) ) {
				$alignment                       = reset( $unique ); // top/center/bottom.
				$attributes['verticalAlignment'] = $alignment;

				$class = 'are-vertically-aligned-' . sanitize_html_class( $alignment );
				if ( empty( $attributes['className'] ) ) {
					$attributes['className'] = $class;
				} else {
					$attributes['className'] .= ' ' . $class;
				}
			}
		}

		// Use layout support for horizontal justification instead of hard-coding the class.
		if ( null !== $justify_content && '' !== $justify_content ) {
			if ( ! isset( $attributes['layout'] ) || ! is_array( $attributes['layout'] ) ) {
				$attributes['layout'] = array();
			}

			if ( empty( $attributes['layout']['type'] ) ) {
				$attributes['layout']['type'] = 'flex';
			}

			$attributes['layout']['justifyContent'] = $justify_content;
		}

		return Block_Builder::build( 'columns', $attributes, $inner_html );
	}


	/**
	 * Infer a core/column width attribute from an Elementor container element.
	 *
	 * Returns values like "33.33%" when possible.
	 *
	 * @param array $element Elementor container element.
	 *
	 * @return string|null
	 */
	private function get_column_width( array $element ): ?string {
		$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
		if ( empty( $settings ) ) {
			return null;
		}


		if ( isset( $settings['_inline_size'] ) && is_numeric( $settings['_inline_size'] ) ) {
			$inline = (float) $settings['_inline_size'];
			if ( $inline > 0 ) {
				$rounded = round( $inline, 2 );

				return rtrim( rtrim( number_format( $rounded, 2, '.', '' ), '0' ), '.' ) . '%';
			}
		}

		// `width` next — handle below in the structured-candidate loop.
		$candidates = array( 'width', 'column_width', 'container_width' );

		foreach ( $candidates as $key ) {
			if ( ! isset( $settings[ $key ] ) ) {
				continue;
			}

			$value = $settings[ $key ];

			if ( is_array( $value ) ) {
				$size = isset( $value['size'] ) ? $value['size'] : ( isset( $value['value'] ) ? $value['value'] : null );
				$unit = isset( $value['unit'] ) ? (string) $value['unit'] : '%';

				if ( null === $size || '' === $size ) {
					continue;
				}

				$size = trim( (string) $size );
				if ( '' === $size || ! is_numeric( $size ) ) {
					continue;
				}

				if ( '' === $unit ) {
					$unit = '%';
				}

				// For now we only trust percentage widths. Other units are ignored.
				if ( '%' !== $unit ) {
					continue;
				}

				return $size . $unit;
			}

			$string_value = trim( (string) $value );
			if ( '' === $string_value ) {
				continue;
			}

			if ( false !== strpos( $string_value, '%' ) ) {
				return $string_value;
			}

			if ( is_numeric( $string_value ) ) {
				return $string_value . '%';
			}
		}

		if ( isset( $settings['_column_size'] ) && is_numeric( $settings['_column_size'] ) ) {
			$column_size = (float) $settings['_column_size'];
			if ( $column_size > 0 ) {
				$rounded = round( $column_size, 2 );

				return rtrim( rtrim( number_format( $rounded, 2, '.', '' ), '0' ), '.' ) . '%';
			}
		}

		return null;
	}

	/**
	 * Apply Elementor container class adjustments (full/boxed) to block attributes.
	 *
	 * @param array $attributes Block attributes.
	 * @param array $classes Elementor class list.
	 */
	private function apply_container_class_adjustments( array $attributes, array $classes ): array {
		if ( in_array( 'e-con-boxed', $classes, true ) ) {
			$attributes = $this->add_class_to_attributes( $attributes, 'has-global-padding' );
		}

		if ( in_array( 'e-con-full', $classes, true ) ) {
			$attributes = $this->remove_class_from_attributes( $attributes, 'has-global-padding' );
		}

		return $attributes;
	}

	/**
	 * Add a className entry to block attributes.
	 *
	 * @param array $attributes Block attributes.
	 * @param string $class Class to add.
	 */
	private function add_class_to_attributes( array $attributes, string $class ): array {
		$sanitized = Style_Parser::clean_class( $class );
		if ( '' === $sanitized ) {
			return $attributes;
		}

		$existing   = isset( $attributes['className'] ) ? preg_split( '/\s+/', $attributes['className'] ) : array();
		$existing   = is_array( $existing ) ? array_filter( $existing ) : array();
		$existing[] = $sanitized;

		$unique = array();
		foreach ( $existing as $item ) {
			$item = Style_Parser::clean_class( $item );
			if ( '' === $item ) {
				continue;
			}
			$unique[ $item ] = true;
		}

		if ( empty( $unique ) ) {
			unset( $attributes['className'] );

			return $attributes;
		}

		$attributes['className'] = implode( ' ', array_keys( $unique ) );

		return $attributes;
	}

	/**
	 * Map CSS align-self to Gutenberg verticalAlignment value.
	 *
	 * @param string $align_self
	 *
	 * @return string|null
	 */
	private function map_align_self_to_vertical_alignment( string $align_self ): ?string {
		$align_self = strtolower( trim( $align_self ) );

		switch ( $align_self ) {
			case 'flex-start':
			case 'start':
				return 'top';
			case 'center':
				return 'center';
			case 'flex-end':
			case 'end':
				return 'bottom';
			default:
				return null;
		}
	}

	/**
	 * Remove a class from block attributes if present.
	 *
	 * @param array $attributes Block attributes.
	 * @param string $class Class to remove.
	 */
	private function remove_class_from_attributes( array $attributes, string $class ): array {
		if ( empty( $attributes['className'] ) ) {
			return $attributes;
		}

		$target    = Style_Parser::clean_class( $class );
		$classlist = preg_split( '/\s+/', (string) $attributes['className'] );
		$classlist = is_array( $classlist ) ? array_filter( $classlist ) : array();

		$filtered = array();
		foreach ( $classlist as $item ) {
			$item = Style_Parser::clean_class( $item );
			if ( '' === $item || $item === $target ) {
				continue;
			}
			$filtered[ $item ] = true;
		}

		if ( empty( $filtered ) ) {
			unset( $attributes['className'] );
		} else {
			$attributes['className'] = implode( ' ', array_keys( $filtered ) );
		}

		return $attributes;
	}

	/**
	 * Render a placeholder for unknown widgets.
	 *
	 * @param string $type Widget type.
	 */
	private function render_unknown_widget( string $type ): string {
		$element = array(
			'widgetType' => $type,
			'elType'     => 'widget',
		);

		return $this->render_placeholder_block( $element );
	}

	/**
	 * Render a placeholder block for unsupported widgets.
	 *
	 * @param array<string, mixed> $element Elementor element data.
	 *
	 * @return string
	 */
	private function render_placeholder_block( array $element ): string {
		// Detect widget name (best-effort).
		$widget_name = '';
		if ( isset( $element['widgetType'] ) ) {
			$widget_name = (string) $element['widgetType'];
		} elseif ( isset( $element['elType'] ) ) {
			$widget_name = (string) $element['elType'];
		}

		$widget_name = trim( $widget_name );
		if ( '' === $widget_name ) {
			$widget_name = 'unknown';
		}
		// Visible notice text (plain text, no HTML).
		$notice_text = sprintf( 'Unsupported widget: %s', $widget_name );
		$notice_text = esc_html( $notice_text );

		// core/paragraph canonical markup.
		$inner_html = '<p class="blockshift-unsupported-widget">' . $notice_text . '</p>';

		$block = array(
			'blockName'    => 'core/paragraph',
			'attrs'        => array(
				'className' => 'blockshift-unsupported-widget',
			),
			'innerBlocks'  => array(),
			'innerHTML'    => $inner_html,
			'innerContent' => array( $inner_html ),
		);

		return serialize_block( $block ) . "\n";
	}

	/**
	 * Detect a flex-like justify-content value for a container and map it
	 * to a Gutenberg-friendly value (left/center/right/space-between).
	 *
	 * @param array $settings Elementor settings.
	 *
	 * @return string|null
	 */
	private function detect_container_justify_content( array $settings ): ?string {
		if ( empty( $settings ) ) {
			return null;
		}

		$direction = isset( $settings['flex_direction'] ) ? (string) $settings['flex_direction'] : '';
		$is_column = in_array( $direction, array( 'column', 'column-reverse', '' ), true );

		/*
		 * Which control drives the horizontal axis depends on the direction. In a column
		 * container - Elementor's default - `flex_justify_content` distributes children
		 * *vertically*, and the horizontal axis is `flex_align_items`. Reading
		 * justify-content here regardless of direction horizontally centred content that
		 * Elementor had only centred top-to-bottom.
		 */
		$keys = $is_column
			? array( 'flex_align_items', 'horizontal_align' )
			: array( 'flex_justify_content', 'justify_content', 'horizontal_align', 'content_position' );

		// Priority keys for flex justify on containers.
		$alignment = Alignment_Helper::detect_alignment( $settings, $keys );

		if ( '' === $alignment ) {
			return null;
		}

		switch ( $alignment ) {
			case 'center':
				return 'center';
			case 'right':
			case 'end':
				return 'right';
			case 'justify':
				return 'space-between';
			case 'left':
			case 'start':
			default:
				return 'left';
		}
	}

	/**
	 * Detect a verticalAlignment value (top/center/bottom) for a container.
	 *
	 * @param array $settings Elementor settings.
	 *
	 * @return string|null
	 */
	private function detect_container_vertical_alignment( array $settings ): ?string {
		if ( empty( $settings ) ) {
			return null;
		}

		$direction = isset( $settings['flex_direction'] ) ? (string) $settings['flex_direction'] : '';

		// For column direction, vertical axis is justify-content.
		if ( 'column' === $direction || '' === $direction ) {
			$keys = array(
				'flex_justify_content',
				'content_position',
				'flex_align_items',
				'vertical_align',
				'v_align',
			);
		} else {
			// For row direction, vertical axis is align-items.
			$keys = array(
				'content_position',
				'flex_align_items',
				'vertical_align',
				'v_align',
			);
		}

		$alignment = Alignment_Helper::detect_alignment( $settings, $keys );

		if ( '' === $alignment ) {
			return null;
		}

		$alignment = strtolower( trim( (string) $alignment ) );

		switch ( $alignment ) {
			case 'center':
			case 'middle':
				return 'center';
			case 'bottom':
			case 'end':
				return 'bottom';
			case 'top':
			case 'start':
			default:
				return 'top';
		}
	}

	/* ---------------------------------------------------------------------
	 * Integrations: optional Google Maps API key.
	 * ------------------------------------------------------------------ */

	/**
	 * Option key holding the optional Google Maps API key.
	 *
	 * Optional by design: with no key stored, converted Map blocks keep rendering
	 * the keyless maps.google.com embed they were converted to, exactly as
	 * before. A key only ever upgrades that embed to the Maps Embed API.
	 */
	private const OPTION_GOOGLE_MAPS_API_KEY = 'blockshift_google_maps_api_key';

	/**
	 * The stored Google Maps API key, or an empty string when none is set.
	 */
	public static function get_google_maps_api_key(): string {
		$key = get_option( self::OPTION_GOOGLE_MAPS_API_KEY, '' );

		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * Reduce a submitted API key to the character set Google issues keys from.
	 *
	 * Keys are opaque tokens of unreserved URL characters, so anything else is
	 * dropped rather than escaped: the value ends up inside an iframe URL, and a
	 * value that cannot contain a delimiter cannot break out of one.
	 *
	 * @param mixed $value Raw submitted value.
	 */
	public static function sanitize_google_maps_api_key( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = trim( wp_strip_all_tags( $value ) );
		$value = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value );

		return substr( $value, 0, 120 );
	}

	/**
	 * Render the Integrations card on the Settings screen.
	 *
	 * Hooked to 'blockshift_settings_sections', which fires inside the settings
	 * form after the core sections, so this card is submitted and saved with the
	 * same nonce and capability check as the rest of the screen.
	 */
	public function render_integrations_section(): void {
		$api_key = self::get_google_maps_api_key();
		?>
		<div class="pgs-card">
			<div class="pgs-card__header">
				<div>
					<div class="pgs-card__eyebrow"><?php esc_html_e( 'Integrations', 'migrate-off-elementor' ); ?></div>
					<div class="pgs-card__title"><?php esc_html_e( 'Google Maps', 'migrate-off-elementor' ); ?></div>
				</div>
			</div>
			<div class="pgs-card__body">
				<div class="pgs-setrow">
					<div class="pgs-setrow__meta">
						<label class="pgs-setrow__label" for="blockshift_google_maps_api_key"><?php esc_html_e( 'Google Maps API key (optional)', 'migrate-off-elementor' ); ?></label>
						<div class="pgs-setrow__desc">
							<?php
							printf(
								wp_kses(
									/* translators: %s: URL of Google's "get an API key" documentation for the Maps Embed API */
									__( 'Leave this empty and Map blocks keep using the keyless Google Maps embed they were converted to - nothing changes. Enter a key and Map blocks switch to the Google <a href="%s" target="_blank" rel="noopener noreferrer">Maps Embed API</a> instead, which gives a cleaner embed and puts the usage on your own Google account. The key is applied when a page is rendered, so changing or clearing it takes effect on every Map block at once, with no need to re-save any page.', 'migrate-off-elementor' ),
									array(
										'a' => array(
											'href'   => array(),
											'target' => array(),
											'rel'    => array(),
										),
									)
								),
								'https://developers.google.com/maps/documentation/embed/get-api-key'
							);
							?>
						</div>
					</div>
					<div class="pgs-setrow__control">
						<div class="pgs-field">
							<div class="pgs-input">
								<input class="pgs-input__el" type="password" id="blockshift_google_maps_api_key" name="blockshift_integrations_settings[google_maps_api_key]" value="<?php echo esc_attr( $api_key ); ?>" autocomplete="off" spellcheck="false" />
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Persist the Integrations card.
	 *
	 * Hooked to 'blockshift_settings_save', which save_all_settings() fires only
	 * after check_admin_referer() and the manage_options check. The capability is
	 * re-asserted here so the method is safe if the action is ever fired from
	 * somewhere else.
	 */
	public function save_integrations_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( 'blockshift_save_settings' );

		$submitted = '';
		if ( isset( $_POST['blockshift_integrations_settings']['google_maps_api_key'] )
			&& is_string( $_POST['blockshift_integrations_settings']['google_maps_api_key'] ) ) {
			$submitted = sanitize_text_field( wp_unslash( $_POST['blockshift_integrations_settings']['google_maps_api_key'] ) );
		}

		$api_key = self::sanitize_google_maps_api_key( $submitted );

		update_option( self::OPTION_GOOGLE_MAPS_API_KEY, $api_key, false );
	}
}
