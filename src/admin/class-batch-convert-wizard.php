<?php
/**
 * Modern batch conversion wizard for Elementor to Gutenberg.
 *
 * @package Progressus\BlockShift
 */

namespace Progressus\BlockShift\Admin;

defined( 'ABSPATH' ) || exit;

use Progressus\BlockShift\Admin\Admin_Settings;
use Progressus\BlockShift\Admin\Conversion_Log_Admin;
use Progressus\BlockShift\Admin\Diagnostic_Logger;
use Progressus\BlockShift\Gutenberg;
use WP_Error;
use WP_Post;
use WP_Query;

use Progressus\BlockShift\Admin\Helper\External_CSS_Service;

use function absint;
use function add_submenu_page;
use function admin_url;
use function check_ajax_referer;
use function current_user_can;
use function date_i18n;
use function delete_user_meta;
use function esc_html__;
use function get_current_user_id;
use function get_bloginfo;
use function get_edit_post_link;
use function get_post_thumbnail_id;
use function get_option;
use function get_permalink;
use function get_post;
use function get_post_meta;
use function get_post_field;
use function get_post_status;
use function get_post_type;
use function get_posts;
use function get_the_title;
use function get_user_meta;
use function get_stylesheet;
use function wp_get_theme;
use function is_array;
use function maybe_unserialize;
use function plugins_url;
use function sanitize_key;
use function sanitize_text_field;
use function sanitize_title;
use function set_post_thumbnail;
use function set_transient;
use function time;
use function uniqid;
use function update_user_meta;
use function update_post_meta;
use function add_post_meta;
use function wp_create_nonce;
use function wp_die;
use function delete_post_meta;
use function wp_enqueue_script;
use function wp_enqueue_style;
use function wp_get_custom_css;
use function wp_get_themes;
use function wp_localize_script;
use function wp_set_post_terms;
use function wp_reset_postdata;
use function wp_update_custom_css_post;
use function wp_send_json_error;
use function wp_send_json_success;
use function wp_slash;
use function wp_unslash;
use function strtotime;
use function switch_theme;
use function wp_insert_post;
use function wp_ajax_install_theme;
use function wp_update_post;
use function is_wp_error;
use function delete_transient;
use function wp_is_block_theme;

use const HOUR_IN_SECONDS;

/**
 * Class Batch_Convert_Wizard
 */
class Batch_Convert_Wizard {
	public const MENU_SLUG = 'blockshift-batch-convert';

	private const NONCE_ACTION = 'blockshift_batch_convert';

	private const NONCE_NAME = 'nonce';

	private const FEEDBACK_NONCE_ACTION = 'blockshift_feedback_nonce';

	private const JOB_TRANSIENT_PREFIX = 'blockshift_job_';

	private const JOB_TRANSIENT_TTL = 6 * HOUR_IN_SECONDS;

	private const ITEMS_PER_QUERY = 250;

	private const TEMPLATE_SOURCE_ELEMENTOR_PRO = 'elementor_pro';

	private const TEMPLATE_SOURCE_HEADER_FOOTER = 'header_footer_elementor';

	/**
	 * Version of the block markup the converter writes. Raise it whenever a release
	 * changes that markup in a way older converted pages only pick up by converting again.
	 */
	public const MARKUP_VERSION = 2;

	/**
	 * Post meta holding the markup version a source and its converted copy were last converted with.
	 */
	public const MARKUP_VERSION_META = '_blockshift_markup_version';

	private const TEMPLATE_ROLE_DEFAULT_HEADER = 'default_header';

	private const TEMPLATE_ROLE_DEFAULT_FOOTER = 'default_footer';

	private const TEMPLATE_ROLE_EXTRA = 'extra';

	/**
	 * The conflict policies a job may carry. Anything else falls back to the
	 * non-destructive one.
	 *
	 * @var string[]
	 */
	private const CONFLICT_POLICIES = array( 'skip', 'overwrite', 'duplicate' );

	private const SUGGESTED_BLOCK_THEMES = array(
		array(
			'slug' => 'twentytwentyfive',
			'name' => 'Twenty Twenty-Five',
		),
		array(
			'slug' => 'twentytwentyfour',
			'name' => 'Twenty Twenty-Four',
		),
	);

	/**
	 * Singleton instance.
	 *
	 * @var Batch_Convert_Wizard|null
	 */
	private static $instance = null;

	/**
	 * Cached header/footer template detection.
	 *
	 * @var array|null
	 */
	private $cached_templates = null;

	/**
	 * Cached list of post types eligible for conversion.
	 *
	 * @var array<int,string>|null
	 */
	private $cached_convertible_post_types = null;

	/**
	 * Post types that have their own dedicated flow and must not appear as regular content.
	 */
	private const EXCLUDED_POST_TYPES = array(
		'elementor_library',
		'elementor-hf',
		'wp_template',
		'wp_template_part',
		'wp_block',
		'attachment',
		'revision',
		'nav_menu_item',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_navigation',
	);

	/**
	 * Get singleton instance.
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
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_blockshift_pages', array( $this, 'ajax_get_pages' ) );
		add_action( 'wp_ajax_blockshift_theme_screenshots', array( $this, 'ajax_get_theme_screenshots' ) );
		add_action( 'wp_ajax_blockshift_start_job', array( $this, 'ajax_start_job' ) );
		add_action( 'wp_ajax_blockshift_poll_job', array( $this, 'ajax_poll_job' ) );
		add_action( 'wp_ajax_blockshift_cancel_job', array( $this, 'ajax_cancel_job' ) );
		add_action( 'wp_ajax_blockshift_submit_feedback', array( $this, 'ajax_submit_feedback' ) );
	}

	/**
	 * Register admin menu.
	 */
	public function register_menu(): void {
		add_submenu_page(
			'blockshift-settings',
			esc_html__( 'Conversion Wizard', 'migrate-off-elementor' ),
			esc_html__( 'Conversion Wizard', 'migrate-off-elementor' ),
			'edit_pages',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue assets for the wizard page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( string $_hook ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( empty( $_GET['page'] ) || self::MENU_SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$css_path = BLOCKSHIFT_DIR_PATH . '/assets/css/batch-wizard.css';
		$js_path  = BLOCKSHIFT_DIR_PATH . '/assets/js/batch-convert-wizard.js';

		wp_enqueue_style(
			'blockshift-batch-wizard',
			plugins_url( 'assets/css/batch-wizard.css', BLOCKSHIFT_MAIN_FILE ),
			array(),
			BLOCKSHIFT_DEBUG && file_exists( $css_path ) ? (string) filemtime( $css_path ) : BLOCKSHIFT_VERSION
		);

		wp_enqueue_script(
			'blockshift-batch-wizard',
			plugins_url( 'assets/js/batch-convert-wizard.js', BLOCKSHIFT_MAIN_FILE ),
			array(),
			BLOCKSHIFT_DEBUG && file_exists( $js_path ) ? (string) filemtime( $js_path ) : BLOCKSHIFT_VERSION,
			true
		);

		$pages_data      = $this->get_elementor_pages_data();
		$can_switch      = self::current_user_can_switch_theme();
		$can_manage_tpls = self::current_user_can_manage_template_parts();

		wp_localize_script(
			'blockshift-batch-wizard',
			'blockshiftBatchWizard',
			array(
				'ajaxUrl'                    => admin_url( 'admin-ajax.php' ),
				'nonce'                      => wp_create_nonce( self::NONCE_ACTION ),
				'pages'                      => $pages_data,
				'postTypes'                  => $this->get_post_types_descriptor( $pages_data ),
				'strings'                    => $this->get_strings(),
				// The theme picker and the header/footer picker drive operations
				// the server now refuses without these capabilities, so the data
				// behind them is not shipped to a browser that cannot use it.
				'templates'                  => $can_manage_tpls ? $this->get_header_footer_templates_data() : $this->empty_templates_data(),
				'themes'                     => $can_switch ? $this->get_theme_compatibility_data() : array(),
				'activeJob'                  => $this->get_active_job_for_user(),
				'userCanEdit'                => current_user_can( 'edit_pages' ),
				'userCanSwitchTheme'         => $can_switch,
				'userCanManageTemplateParts' => $can_manage_tpls,
				'maxBatchSize'               => 1,
				'preflight'                  => $this->build_preflight_summary(),
				'feedbackNonce'              => wp_create_nonce( self::FEEDBACK_NONCE_ACTION ),
				'feedbackEnabled'            => true,
			)
		);
	}

	/**
	 * The shape `get_header_footer_templates_data()` returns, with nothing in it.
	 *
	 * Used when the current user may not manage template parts, so the wizard
	 * script sees a well-formed but empty payload rather than a missing key.
	 */
	private function empty_templates_data(): array {
		return array(
			'headers'  => array(),
			'footers'  => array(),
			'defaults' => array(
				'header' => 0,
				'footer' => 0,
			),
			'counts'   => array(
				'headers' => 0,
				'footers' => 0,
			),
		);
	}

	/**
	 * Render wizard page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'migrate-off-elementor' ) );
		}

		?>
		<div class="wrap pgs" style="margin-bottom:0;">
			<header class="pgs-pluginhead">
				<span class="pgs-pluginhead__brand"><img class="pgs-pluginhead__logo" src="<?php echo esc_url( BLOCKSHIFT_DIR_URL . '/assets/images/blockshift-logo-full.svg' ); ?>" alt="<?php esc_attr_e( 'BlockShift — Migrate Off Elementor', 'migrate-off-elementor' ); ?>" width="159" height="44" /></span>
			</header>
			<hr class="wp-header-end" style="margin:0;border:0;">
		</div>
		<div class="wrap blockshift-wizard-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Gutenberg Conversion Wizard', 'migrate-off-elementor' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Convert Elementor pages to Gutenberg blocks.', 'migrate-off-elementor' ); ?></p>
			<div id="blockshift-batch-convert-root" class="blockshift-wizard-root" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Handle AJAX request for Elementor pages data.
	 */
	public function ajax_get_pages(): void {
		$this->verify_ajax_request();

		$pages_data = $this->get_elementor_pages_data();

		wp_send_json_success(
			array(
				'pages'     => $pages_data,
				'postTypes' => $this->get_post_types_descriptor( $pages_data ),
				'templates' => self::current_user_can_manage_template_parts()
					? $this->get_header_footer_templates_data()
					: $this->empty_templates_data(),
				'preflight' => $this->build_preflight_summary(),
			)
		);
	}

	/**
	 * Return the screenshots of the suggested themes that are not installed.
	 *
	 * The WordPress.org lookup runs here, after the wizard has loaded, so a slow
	 * or blocked connection never delays the wizard page itself.
	 *
	 * @return void
	 */
	public function ajax_get_theme_screenshots(): void {
		$this->verify_ajax_request();

		$installed   = wp_get_themes();
		$screenshots = array();
		foreach ( self::SUGGESTED_BLOCK_THEMES as $theme ) {
			if ( ! isset( $installed[ $theme['slug'] ] ) ) {
				$screenshots[ $theme['slug'] ] = $this->get_remote_theme_screenshot( (string) $theme['slug'], true );
			}
		}

		wp_send_json_success( array( 'screenshots' => $screenshots ) );
	}

	private function build_preflight_summary(): array {
		$pages           = $this->get_elementor_pages_data();
		$eligible_count  = 0;
		$converted_count = 0;
		foreach ( $pages as $page ) {
			if ( 'converted' !== $page['conversionStatus'] ) {
				++$eligible_count;
			} else {
				++$converted_count;
			}
		}
		$templates_data = $this->get_header_footer_templates_data();
		return array(
			'eligibleCount'  => $eligible_count,
			'convertedCount' => $converted_count,
			'headersCount'   => $templates_data['counts']['headers'],
			'footersCount'   => $templates_data['counts']['footers'],
		);
	}

	/**
	 * Start a conversion job via AJAX.
	 */
	public function ajax_start_job(): void {
		$this->verify_ajax_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_ajax_request()
		$mode            = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'auto';
		$conflict_policy = isset( $_POST['conflictPolicy'] ) ? sanitize_key( wp_unslash( $_POST['conflictPolicy'] ) ) : 'skip';
		$skip_converted  = ! empty( $_POST['skipConverted'] );
		$reconvert_old   = ! empty( $_POST['reconvertOutdated'] );

		$raw_pages       = isset( $_POST['pages'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['pages'] ) ) : array();
		$raw_headers     = isset( $_POST['headerTemplates'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['headerTemplates'] ) ) : array();
		$raw_footers     = isset( $_POST['footerTemplates'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['footerTemplates'] ) ) : array();
		$default_header  = isset( $_POST['defaultHeader'] ) ? absint( wp_unslash( $_POST['defaultHeader'] ) ) : 0;
		$default_footer  = isset( $_POST['defaultFooter'] ) ? absint( wp_unslash( $_POST['defaultFooter'] ) ) : 0;
		$change_theme    = ! empty( $_POST['changeTheme'] );
		$new_theme       = isset( $_POST['newTheme'] ) ? sanitize_text_field( wp_unslash( $_POST['newTheme'] ) ) : '';
		$copy_custom_css = ! empty( $_POST['copyCustomCss'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$selected_page_ids = array_map( 'absint', (array) $raw_pages );
		$selected_headers  = $this->normalize_template_selection( $raw_headers );
		$selected_footers  = $this->normalize_template_selection( $raw_footers );

		// A request that asks for a site-wide appearance change is refused
		// outright unless the caller holds the capability core requires for it.
		// Converting pages needs no such capability and keeps working.
		if ( $change_theme && ! self::current_user_can_switch_theme() ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'You do not have permission to change the site theme.', 'migrate-off-elementor' ),
				),
				403
			);
		}

		$requested_template_work = ! empty( $selected_headers )
			|| ! empty( $selected_footers )
			|| $default_header > 0
			|| $default_footer > 0;

		if ( $requested_template_work && ! self::current_user_can_manage_template_parts() ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'You do not have permission to manage template parts.', 'migrate-off-elementor' ),
				),
				403
			);
		}

		if ( 'auto' === $mode ) {
			$all_pages         = $this->get_elementor_pages_data();
			$selected_page_ids = array_map(
				static function ( array $page ): int {
					return (int) $page['id'];
				},
				$all_pages
			);
			$skip_converted    = true;
		}

		// `skip` skips. It used to be rewritten to `overwrite` here for every
		// mode except auto, which meant a re-run silently replaced a converted
		// page the user had since hand-edited - the opposite of what the option
		// says. The skip branch is implemented downstream in
		// process_single_post(), so honouring the request needs no other change.
		$conflict_policy = in_array( $conflict_policy, self::CONFLICT_POLICIES, true ) ? $conflict_policy : 'skip';

		$selected_page_ids = array_values( array_unique( array_filter( $selected_page_ids ) ) );

		if ( $change_theme && '' === $new_theme ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Select a theme before starting the conversion.', 'migrate-off-elementor' ),
				)
			);
		}

		$pages     = $this->prepare_job_pages( $selected_page_ids );
		$templates = $this->prepare_job_templates(
			$mode,
			$selected_headers,
			$selected_footers,
			$default_header,
			$default_footer
		);

		// Validate the selection before the theme step, so a rejected run never installs or switches a theme.
		if ( empty( $pages ) && empty( $templates['headers'] ) && empty( $templates['footers'] ) ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Select at least one page or template before starting a conversion.', 'migrate-off-elementor' ),
				)
			);
		}

		$theme_result = $this->maybe_switch_theme( $change_theme, $new_theme, $copy_custom_css, $mode );
		$warnings     = array();
		if ( is_wp_error( $theme_result ) ) {
			$warnings[] = $this->build_theme_warning_from_error( $theme_result );
		}

		$options                       = $this->build_job_options( $mode, $conflict_policy, $skip_converted );
		$options['reconvert_outdated'] = $reconvert_old;

		// Taking over the theme's header and footer is opt-in. Left unsaid, it follows the theme choice:
		// on when the run switches theme, off when the current theme is kept.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in verify_ajax_request()
		$options['replace_theme_parts'] = isset( $_POST['replaceThemeParts'] ) ? ! empty( $_POST['replaceThemeParts'] ) : $change_theme;

		$job_id = uniqid( 'blockshift_', true );

		$job = array(
			'id'              => $job_id,
			'user_id'         => get_current_user_id(),
			'mode'            => $mode,
			'conflict_policy' => $conflict_policy,
			'status'          => 'queued',
			'created_at'      => time(),
			'started_at'      => 0,
			'completed_at'    => 0,
			'processed'       => 0,
			'pages'           => $pages,
			'templates'       => $templates,
			'options'         => $options,
			'counts'          => array(
				'success' => 0,
				'skipped' => 0,
				'error'   => 0,
				'partial' => 0,
			),
			'warnings'        => $warnings,
			'results'         => array(),
			'run_id'          => Diagnostic_Logger::generate_run_id(),
			'jsonl_stats'     => array(
				'success_count'               => 0,
				'success_with_warnings_count' => 0,
				'partial_count'               => 0,
				'failed_count'                => 0,
				'skipped_count'               => 0,
				'widgets_total'               => 0,
				'widgets_converted'           => 0,
				'widgets_failed'              => 0,
				'blocks_generated'            => 0,
				'validation_warnings_count'   => 0,
				'unsupported_widgets_summary' => array(),
				'fallback_widgets_summary'    => array(),
			),
		);

		$this->store_job( $job );

		update_user_meta( get_current_user_id(), '_blockshift_job', $job_id );

		wp_send_json_success(
			array(
				'job' => $this->format_job_for_response( $job ),
			)
		);
	}

	/**
	 * Poll and process the next batch of a conversion job.
	 */
	public function ajax_poll_job(): void {
		$this->verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in verify_ajax_request()
		$job_id = isset( $_POST['jobId'] ) ? sanitize_text_field( wp_unslash( $_POST['jobId'] ) ) : '';
		if ( '' === $job_id ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Missing job identifier.', 'migrate-off-elementor' ),
				)
			);
		}

		$job = $this->get_job( $job_id );
		if ( empty( $job ) || get_current_user_id() !== (int) $job['user_id'] ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Conversion job could not be found.', 'migrate-off-elementor' ),
				)
			);
		}

		if ( 'completed' === $job['status'] ) {
			wp_send_json_success(
				array(
					'job' => $this->format_job_for_response( $job ),
				)
			);
		}

		if ( empty( $job['started_at'] ) ) {
			$job['started_at'] = time();
		}

		$job['status'] = 'running';

		// Ensure run_id and jsonl_stats exist (backward-compat for in-flight jobs).
		if ( empty( $job['run_id'] ) ) {
			$job['run_id'] = Diagnostic_Logger::generate_run_id();
		}
		$run_id = (string) $job['run_id'];

		if ( ! isset( $job['jsonl_stats'] ) || ! is_array( $job['jsonl_stats'] ) ) {
			$job['jsonl_stats'] = array(
				'success_count'               => 0,
				'success_with_warnings_count' => 0,
				'partial_count'               => 0,
				'failed_count'                => 0,
				'skipped_count'               => 0,
				'widgets_total'               => 0,
				'widgets_converted'           => 0,
				'widgets_failed'              => 0,
				'blocks_generated'            => 0,
				'validation_warnings_count'   => 0,
				'unsupported_widgets_summary' => array(),
				'fallback_widgets_summary'    => array(),
			);
		}

		$batch_size = 1;

		$items       = $this->get_job_queue( $job );
		$total_items = count( $items );

		// JSONL: log run_start once, on the first poll that actually processes items.
		if ( 0 === (int) $job['processed'] && '' !== $run_id && Admin_Settings::is_logging_enabled() ) {
			try {
				$_theme = wp_get_theme();
				Diagnostic_Logger::log_run_start(
					$run_id,
					array(
						'plugin_version'    => BLOCKSHIFT_VERSION,
						'wordpress_version' => get_bloginfo( 'version' ),
						'php_version'       => PHP_VERSION,
						'active_theme'      => $_theme->get( 'Name' ),
						'conversion_mode'   => $job['mode'] ?? '',
						'sanitized'         => true,
						'site_url_hash'     => hash( 'sha256', (string) get_site_url() ),
						'started_at'        => gmdate( 'c', ! empty( $job['started_at'] ) ? $job['started_at'] : time() ),
					)
				);
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		for ( $i = 0; $i < $batch_size; $i++ ) {
			if ( $job['processed'] >= $total_items ) {
				break;
			}

			$index     = $job['processed'];
			$item      = $items[ $index ];
			$result    = array(
				'status'            => 'skipped',
				'message'           => '',
				'target'            => 0,
				'converted_post_id' => 0,
			);
			$duration  = 0;
			$view_url  = '';
			$keep_meta = ! empty( $job['options']['keep_meta'] );

			// JSONL: item_start — logged before the item is processed.
			if ( '' !== $run_id && Admin_Settings::is_logging_enabled() ) {
				try {
					$_is_template = 'page' !== $item['type'];
					$_post_type   = get_post_type( (int) ( $item['data']['id'] ?? 0 ) );
					Diagnostic_Logger::log_item_start(
						$run_id,
						array(
							'item_id'         => $index,
							'source_id'       => (int) ( $item['data']['id'] ?? 0 ),
							'target_id'       => null,
							'title'           => $item['data']['title'] ?? '',
							'post_type'       => $_post_type ? $_post_type : '',
							'template_type'   => $_is_template ? ( $item['data']['type'] ?? null ) : null,
							'conversion_type' => $item['type'],
						)
					);
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}

			if ( 'page' === $item['type'] ) {
				$page_info = $item['data'];

				$start_time        = microtime( true );
				$result            = $this->process_single_post( (int) $page_info['id'], $job['options'] );
				$duration          = max( 0, microtime( true ) - $start_time );
				$converted_post_id = ! empty( $result['converted_post_id'] ) ? (int) $result['converted_post_id'] : (int) $result['target'];
				$view_url          = $converted_post_id ? get_permalink( $converted_post_id ) : '';

				$source_pt_slug  = (string) get_post_type( (int) $page_info['id'] );
				$source_pt_label = $source_pt_slug;
				$source_pt_obj   = $source_pt_slug ? get_post_type_object( $source_pt_slug ) : null;
				if ( $source_pt_obj ) {
					if ( ! empty( $source_pt_obj->labels->singular_name ) ) {
						$source_pt_label = (string) $source_pt_obj->labels->singular_name;
					} elseif ( ! empty( $source_pt_obj->label ) ) {
						$source_pt_label = (string) $source_pt_obj->label;
					}
				}

				$result_entry = array(
					'id'                => (int) $page_info['id'],
					'title'             => $page_info['title'],
					'status'            => $result['status'],
					'message'           => $result['message'],
					'target'            => $result['target'],
					'converted_post_id' => $converted_post_id,
					'duration'          => $duration,
					'view_url'          => $view_url,
					'keep_meta'         => $keep_meta,
					'type'              => 'page',
					'post_type'         => $source_pt_slug,
					'post_type_label'   => $source_pt_label,
					'widget_log'        => $result['widget_log'] ?? null,
				);

				$this->store_page_conversion_result( (int) $page_info['id'], $result_entry );
			} else {
				$template_info = $item['data'];

				$start_time      = microtime( true );
				$template_result = $this->process_template_conversion( $template_info, $job['options'] );
				$duration        = max( 0, microtime( true ) - $start_time );
				$result          = $template_result;
				$view_url        = $template_result['view_url'];

				if ( ! empty( $template_result['warning'] ) ) {
					$template_result['message'] = trim( $template_result['message'] . ' ' . $template_result['warning'] );
					$job['warnings']            = isset( $job['warnings'] ) && is_array( $job['warnings'] ) ? $job['warnings'] : array();
					$job['warnings'][]          = array(
						'code'    => 'theme_part_takeover_failed',
						'message' => $template_result['warning'],
						'details' => '',
					);

					if ( '' !== $run_id && Admin_Settings::is_logging_enabled() ) {
						Diagnostic_Logger::log_issue(
							$run_id,
							array(
								'item_id'       => $index,
								'status'        => 'SUCCESS_WITH_WARNINGS',
								'severity'      => 'high',
								'issue_code'    => 'THEME_PART_TAKEOVER_FAILED',
								'issue_message' => $template_result['warning'],
								'widget_type'   => null,
								'widget_id'     => null,
								'source_id'     => (int) $template_info['id'],
								'target_id'     => (int) $template_result['target'],
								'action_taken'  => 'template_part_saved_without_takeover',
								'context'       => array(),
							)
						);
					}
				}

				$result_entry = array(
					'id'                => (int) $template_info['id'],
					'title'             => $template_info['title'],
					'status'            => $template_result['status'],
					'message'           => $template_result['message'],
					'target'            => $template_result['target'],
					'converted_post_id' => (int) $template_result['target'],
					'duration'          => $duration,
					'view_url'          => $view_url,
					'keep_meta'         => false,
					'type'              => $template_info['type'],
					'role'              => $template_info['role'],
					'source'            => $template_info['source'],
					'widget_log'        => $template_result['widget_log'] ?? null,
				);

				$this->store_template_conversion_result( (int) $template_info['id'], $result_entry );
			}

			// JSONL: issue events + item_result + accumulate run-level stats.
			if ( '' !== $run_id && Admin_Settings::is_logging_enabled() ) {
				try {
					$_wl       = is_array( $result_entry['widget_log'] ?? null ) ? $result_entry['widget_log'] : null;
					$_wl_stats = is_array( $_wl['stats'] ?? null ) ? $_wl['stats'] : array();
					$_entries  = is_array( $_wl['entries'] ?? null ) ? $_wl['entries'] : array();
					$_unsp     = is_array( $_wl['unsupported_by_type'] ?? null ) ? $_wl['unsupported_by_type'] : array();

					$_jstatus = Diagnostic_Logger::derive_status( $result_entry['status'], $_wl );
					$_src_id  = (int) ( $result_entry['id'] ?? 0 );
					$_tgt_id  = (int) ( $result_entry['target'] ?? 0 );
					$_icodes  = array();

					// One issue event per widget-level log entry.
					foreach ( $_entries as $_entry ) {
						$_ci       = Diagnostic_Logger::issue_code_for_entry( $_entry );
						$_icodes[] = $_ci['code'];
						Diagnostic_Logger::log_issue(
							$run_id,
							array(
								'item_id'       => $index,
								'status'        => $_jstatus,
								'severity'      => $_ci['severity'],
								'issue_code'    => $_ci['code'],
								'issue_message' => ( $_entry['type'] ?? '' ) . ': ' . ( $_entry['widget'] ?? '' ) . ( isset( $_entry['message'] ) ? ' - ' . $_entry['message'] : '' ),
								'widget_type'   => $_entry['widget'] ?? null,
								'widget_id'     => null,
								'source_id'     => $_src_id,
								'target_id'     => $_tgt_id > 0 ? $_tgt_id : null,
								'action_taken'  => 'unsupported' === ( $_entry['type'] ?? '' ) ? 'fallback_rendered' : (string) ( $_entry['type'] ?? 'empty_output' ),
								'context'       => array(),
							)
						);
					}

					// Critical issue event when the whole item failed.
					if ( 'FAILED' === $_jstatus ) {
						$_msg   = strtolower( $result_entry['message'] ?? '' );
						$_ecode = Diagnostic_Logger::CONVERSION_EXCEPTION;
						if ( false !== strpos( $_msg, 'invalid' ) && false !== strpos( $_msg, 'json' ) ) {
							$_ecode = Diagnostic_Logger::INVALID_ELEMENTOR_JSON;
						} elseif ( false !== strpos( $_msg, 'data not found' ) ) {
							$_ecode = Diagnostic_Logger::EMPTY_ELEMENTOR_DATA;
						} elseif ( false !== strpos( $_msg, 'produced no' ) || false !== strpos( $_msg, 'no gutenberg' ) ) {
							$_ecode = Diagnostic_Logger::GENERATED_MARKUP_EMPTY;
						}
						$_icodes[] = $_ecode;
						Diagnostic_Logger::log_issue(
							$run_id,
							array(
								'item_id'       => $index,
								'status'        => 'FAILED',
								'severity'      => 'critical',
								'issue_code'    => $_ecode,
								'issue_message' => $result_entry['message'] ?? '',
								'widget_type'   => null,
								'widget_id'     => null,
								'source_id'     => $_src_id,
								'target_id'     => $_tgt_id > 0 ? $_tgt_id : null,
								'action_taken'  => 'conversion_aborted',
								'context'       => array(),
							)
						);
					}

					$_w_total     = (int) ( $_wl_stats['total'] ?? 0 );
					$_w_converted = (int) ( $_wl_stats['converted'] ?? 0 );
					$_w_failed    = (int) ( $_wl_stats['unsupported'] ?? 0 );

					$_fallback_ws = array_values(
						array_unique(
							array_map(
								static function ( array $e ): string {
									return (string) ( $e['widget'] ?? '' ); },
								array_values(
									array_filter(
										$_entries,
										static function ( array $e ): bool {
											return 'empty_output' === ( $e['type'] ?? '' ); }
									)
								)
							)
						)
					);

					$_sev_map = array(
						'SUCCESS'               => 'info',
						'SUCCESS_WITH_WARNINGS' => 'low',
						'PARTIAL'               => 'medium',
						'FAILED'                => 'critical',
						'SKIPPED'               => 'info',
					);

					Diagnostic_Logger::log_item_result(
						$run_id,
						array(
							'item_id'                   => $index,
							'status'                    => $_jstatus,
							'severity'                  => $_sev_map[ $_jstatus ] ?? 'medium',
							'source_id'                 => $_src_id,
							'target_id'                 => $_tgt_id > 0 ? $_tgt_id : null,
							'title'                     => $result_entry['title'] ?? '',
							'post_type'                 => $result_entry['post_type'] ?? ( $result_entry['type'] ?? '' ),
							'template_type'             => $result_entry['role'] ?? null,
							'widgets_total'             => $_w_total,
							'widgets_converted'         => $_w_converted,
							'widgets_failed'            => $_w_failed,
							'blocks_generated'          => null,
							'validation_warnings_count' => 0,
							'generated_css_status'      => 'unknown',
							'duration'                  => round( (float) ( $result_entry['duration'] ?? 0 ), 4 ),
							'issue_codes'               => array_values( array_unique( $_icodes ) ),
							'unsupported_widgets'       => array_keys( $_unsp ),
							'fallback_widgets'          => $_fallback_ws,
							'action_taken'              => 'SKIPPED' === $_jstatus ? 'skipped' : ( 'FAILED' === $_jstatus ? 'failed' : 'converted' ),
						)
					);

					// Accumulate run-level stats.
					$job['jsonl_stats']['widgets_total']     += $_w_total;
					$job['jsonl_stats']['widgets_converted'] += $_w_converted;
					$job['jsonl_stats']['widgets_failed']    += $_w_failed;

					switch ( $_jstatus ) {
						case 'SUCCESS':
							++$job['jsonl_stats']['success_count'];
							break;
						case 'SUCCESS_WITH_WARNINGS':
							++$job['jsonl_stats']['success_with_warnings_count'];
							break;
						case 'PARTIAL':
							++$job['jsonl_stats']['partial_count'];
							break;
						case 'FAILED':
							++$job['jsonl_stats']['failed_count'];
							break;
						case 'SKIPPED':
							++$job['jsonl_stats']['skipped_count'];
							break;
					}

					foreach ( $_unsp as $_wt => $_wc ) {
						$_wt = (string) $_wt;
						$job['jsonl_stats']['unsupported_widgets_summary'][ $_wt ] =
							( (int) ( $job['jsonl_stats']['unsupported_widgets_summary'][ $_wt ] ?? 0 ) ) + (int) $_wc;
					}

					foreach ( $_fallback_ws as $_fw ) {
						if ( '' === $_fw ) {
							continue;
						}
						$job['jsonl_stats']['fallback_widgets_summary'][ $_fw ] =
							( (int) ( $job['jsonl_stats']['fallback_widgets_summary'][ $_fw ] ?? 0 ) ) + 1;
					}
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}

			$job['results'][] = $result_entry;

			if ( isset( $job['counts'][ $result['status'] ] ) ) {
				++$job['counts'][ $result['status'] ];
			}

			++$job['processed'];
		}

		if ( $job['processed'] >= $total_items ) {
			$job['status']       = 'completed';
			$job['completed_at'] = time();
			delete_user_meta( get_current_user_id(), '_blockshift_job' );

			// JSONL: run_summary + run_end.
			if ( '' !== $run_id && Admin_Settings::is_logging_enabled() ) {
				try {
					$_js      = is_array( $job['jsonl_stats'] ?? null ) ? $job['jsonl_stats'] : array();
					$_run_dur = max( 0, $job['completed_at'] - ( ! empty( $job['started_at'] ) ? $job['started_at'] : $job['completed_at'] ) );
					$_s_ok    = ( (int) ( $_js['success_count'] ?? 0 ) ) + ( (int) ( $_js['success_with_warnings_count'] ?? 0 ) );
					$_final   = $_s_ok > 0 ? 'SUCCESS' : ( ( (int) ( $_js['failed_count'] ?? 0 ) ) > 0 ? 'FAILED' : 'SKIPPED' );

					Diagnostic_Logger::log_run_summary(
						$run_id,
						array(
							'total_items'                 => $total_items,
							'success_count'               => (int) ( $_js['success_count'] ?? 0 ),
							'success_with_warnings_count' => (int) ( $_js['success_with_warnings_count'] ?? 0 ),
							'partial_count'               => (int) ( $_js['partial_count'] ?? 0 ),
							'failed_count'                => (int) ( $_js['failed_count'] ?? 0 ),
							'skipped_count'               => (int) ( $_js['skipped_count'] ?? 0 ),
							'widgets_total'               => (int) ( $_js['widgets_total'] ?? 0 ),
							'widgets_converted'           => (int) ( $_js['widgets_converted'] ?? 0 ),
							'widgets_failed'              => (int) ( $_js['widgets_failed'] ?? 0 ),
							'blocks_generated'            => 0,
							'validation_warnings_count'   => 0,
							'unsupported_widgets_summary' => $_js['unsupported_widgets_summary'] ?? array(),
							'fallback_widgets_summary'    => $_js['fallback_widgets_summary'] ?? array(),
							'duration'                    => $_run_dur,
						)
					);

					Diagnostic_Logger::log_run_end(
						$run_id,
						array(
							'final_status' => $_final,
							'duration'     => $_run_dur,
							'ended_at'     => gmdate( 'c', $job['completed_at'] ),
						)
					);
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		}

		$this->store_job( $job );

		wp_send_json_success(
			array(
				'job' => $this->format_job_for_response( $job ),
			)
		);
	}

	/**
	 * Verify AJAX request permissions and nonce.
	 */
	private function verify_ajax_request(): void {
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'You do not have permission to perform this action.', 'migrate-off-elementor' ),
				),
				403
			);
		}

		check_ajax_referer( self::NONCE_ACTION, self::NONCE_NAME );
	}

	/**
	 * Whether the current user may change which theme the site runs.
	 *
	 * `edit_pages` is not that permission. Core reserves theme switching for
	 * `switch_themes` and refuses everyone else at `themes.php`; the wizard
	 * draws the same line rather than a wider one.
	 */
	public static function current_user_can_switch_theme(): bool {
		return current_user_can( 'switch_themes' );
	}

	/**
	 * Whether the current user may create or rename `wp_template_part` posts.
	 *
	 * The `wp_template_part` post type maps its capabilities onto
	 * `edit_theme_options`, and a converted part renamed to `header` or
	 * `footer` becomes the site-wide header or footer of a block theme.
	 */
	public static function current_user_can_manage_template_parts(): bool {
		return current_user_can( 'edit_theme_options' );
	}

	/**
	 * Retrieve Elementor pages data for the wizard.
	 *
	 * Returns a flat list of items across every post type that has Elementor data
	 * and supports the block editor. Each item carries `postType` and `postTypeLabel`
	 * so the UI can group them into tabs.
	 */
	private function get_elementor_pages_data(): array {
		$post_types = $this->get_convertible_post_types();
		if ( empty( $post_types ) ) {
			return array();
		}

		$accumulated = array();
		$paged       = 1;

		do {
			$query = new WP_Query(
				array(
					'post_type'      => $post_types,
					'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
					'posts_per_page' => self::ITEMS_PER_QUERY,
					'paged'          => $paged,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'meta_query'     => array(
						array(
							'key'     => '_elementor_data',
							'value'   => '',
							'compare' => '!=',
						),
					),
				)
			);

			foreach ( $query->posts as $post ) {
				$accumulated[] = $this->map_page_to_array( $post );
			}

			++$paged;
			$max_pages = (int) $query->max_num_pages;
			wp_reset_postdata();
		} while ( $paged <= $max_pages );

		if ( ! empty( $accumulated ) ) {
			$page_ids     = array_column( $accumulated, 'id' );
			$warnings_map = $this->scan_page_warnings( $page_ids );
			foreach ( $accumulated as &$page ) {
				$page['warnings'] = $warnings_map[ $page['id'] ] ?? null;
			}
			unset( $page );
		}

		return $accumulated;
	}

	/**
	 * Scan a set of posts for per-page compatibility warnings.
	 *
	 * Runs one batched DB query and uses regex over raw JSON strings rather
	 * than decoding every document, keeping overhead minimal for large sites.
	 *
	 * @param array<int,int> $page_ids
	 * @return array<int,array{unsupportedWidgets:array<string,int>,hasDynamic:bool,hasAnimation:bool}>
	 */
	private function scan_page_warnings( array $page_ids ): array {
		if ( empty( $page_ids ) ) {
			return array();
		}

		global $wpdb;

		$safe_ids = array_map( 'absint', $page_ids );
		$ids_str  = implode( ',', $safe_ids );

		// All IDs are verified integers via array_map('absint').
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta}
			 WHERE meta_key = '_elementor_data'
			 AND post_id IN ({$ids_str})",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $rows ) ) {
			return array();
		}

		$supported = array_flip( Widget_Handler_Factory::get_supported_types() );
		$result    = array();

		foreach ( $rows as $row ) {
			$post_id  = (int) $row['post_id'];
			$raw_json = (string) $row['meta_value'];

			if ( '' === $raw_json || '[]' === $raw_json ) {
				continue;
			}

			$unsupported = array();
			if ( preg_match_all( '/"widgetType"\s*:\s*"([^"]+)"/', $raw_json, $matches ) ) {
				foreach ( array_count_values( $matches[1] ) as $widget_type => $count ) {
					if ( 0 === strpos( $widget_type, 'wp-widget-' ) ) {
						continue;
					}
					if ( ! isset( $supported[ $widget_type ] ) ) {
						$unsupported[ (string) $widget_type ] = (int) $count;
					}
				}
			}

			$has_dynamic   = false !== strpos( $raw_json, '"__dynamic__"' );
			$has_animation = (bool) preg_match( '/"entrance_animation"\s*:\s*"(?!none")(?!")[a-zA-Z]/', $raw_json );

			if ( ! empty( $unsupported ) || $has_dynamic || $has_animation ) {
				$result[ $post_id ] = array(
					'unsupportedWidgets' => $unsupported,
					'hasDynamic'         => $has_dynamic,
					'hasAnimation'       => $has_animation,
				);
			}
		}

		return $result;
	}

	/**
	 * Discover post types that have at least one post with Elementor data and support the block editor.
	 *
	 * @return array<int,string>
	 */
	private function get_convertible_post_types(): array {
		if ( null !== $this->cached_convertible_post_types ) {
			return $this->cached_convertible_post_types;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$slugs = $wpdb->get_col(
			"SELECT DISTINCT p.post_type
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
			 WHERE pm.meta_key = '_elementor_data'
			 AND pm.meta_value <> ''"
		);

		$result = array();
		foreach ( (array) $slugs as $slug ) {
			$slug = (string) $slug;
			if ( '' === $slug ) {
				continue;
			}
			if ( in_array( $slug, self::EXCLUDED_POST_TYPES, true ) ) {
				continue;
			}
			if ( ! post_type_exists( $slug ) ) {
				continue;
			}
			if ( ! post_type_supports( $slug, 'editor' ) ) {
				continue;
			}

			$pt_object = get_post_type_object( $slug );
			if ( ! $pt_object || empty( $pt_object->show_ui ) ) {
				continue;
			}

			$result[] = $slug;
		}

		$this->cached_convertible_post_types = $result;

		return $result;
	}

	/**
	 * Build descriptors for the post-type tabs in the wizard UI.
	 *
	 * @return array<int,array{slug:string,label:string,count:int}>
	 */
	private function get_post_types_descriptor( array $pages ): array {
		$post_types = $this->get_convertible_post_types();
		if ( empty( $post_types ) ) {
			return array();
		}

		$counts = array();
		foreach ( $pages as $page ) {
			$pt = isset( $page['postType'] ) ? (string) $page['postType'] : '';
			if ( '' === $pt ) {
				continue;
			}
			$counts[ $pt ] = isset( $counts[ $pt ] ) ? $counts[ $pt ] + 1 : 1;
		}

		$descriptors = array();
		foreach ( $post_types as $slug ) {
			if ( empty( $counts[ $slug ] ) ) {
				continue;
			}

			$pt_object = get_post_type_object( $slug );
			$label     = $slug;
			if ( $pt_object ) {
				if ( ! empty( $pt_object->labels->name ) ) {
					$label = (string) $pt_object->labels->name;
				} elseif ( ! empty( $pt_object->label ) ) {
					$label = (string) $pt_object->label;
				}
			}

			$descriptors[] = array(
				'slug'  => $slug,
				'label' => $label,
				'count' => (int) $counts[ $slug ],
			);
		}

		usort(
			$descriptors,
			static function ( array $a, array $b ): int {
				$priority = array(
					'page' => 0,
					'post' => 1,
				);
				$pa       = isset( $priority[ $a['slug'] ] ) ? $priority[ $a['slug'] ] : 2;
				$pb       = isset( $priority[ $b['slug'] ] ) ? $priority[ $b['slug'] ] : 2;
				if ( $pa !== $pb ) {
					return $pa - $pb;
				}
				return strcasecmp( $a['label'], $b['label'] );
			}
		);

		return $descriptors;
	}

	/**
	 * Retrieve detected header and footer templates for UI consumption.
	 */
	private function get_header_footer_templates_data(): array {
		$raw = $this->get_header_footer_templates_raw();

		$format = function ( array $template ): array {
			return array(
				'id'                => (int) $template['id'],
				'title'             => $template['title'],
				'status'            => $template['status'],
				'conversionStatus'  => $template['conversion_status'],
				'lastResultStatus'  => $template['last_result_status'],
				'lastResultMessage' => $template['last_result_message'],
				'lastConverted'     => $template['last_converted'],
				'source'            => $template['source'],
				'sourceLabel'       => $this->get_template_source_label( $template['source'] ),
				'type'              => $template['type'],
				'postType'          => $template['post_type'],
				'isLikelyGlobal'    => ! empty( $template['is_global'] ),
			);
		};

		$defaults = array(
			'header' => $this->pick_default_template_id( $raw['headers'] ),
			'footer' => $this->pick_default_template_id( $raw['footers'] ),
		);

		return array(
			'headers'  => array_map( $format, $raw['headers'] ),
			'footers'  => array_map( $format, $raw['footers'] ),
			'defaults' => $defaults,
			'counts'   => array(
				'headers' => count( $raw['headers'] ),
				'footers' => count( $raw['footers'] ),
			),
		);
	}

	/**
	 * Retrieve theme compatibility information for the wizard.
	 */
	private function get_theme_compatibility_data(): array {
		$current_stylesheet = get_stylesheet();
		$current_theme      = wp_get_theme( $current_stylesheet );

		$current = array(
			'name'         => $current_theme->get( 'Name' ),
			'slug'         => $current_stylesheet,
			'isBlockTheme' => method_exists( $current_theme, 'is_block_theme' ) ? (bool) $current_theme->is_block_theme() : (bool) wp_is_block_theme(),
			'screenshot'   => $current_theme->get_screenshot(),
			'isInstalled'  => true,
		);

		$installed = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			if ( method_exists( $theme, 'is_block_theme' ) && $theme->is_block_theme() ) {
				$installed[] = array(
					'name'         => $theme->get( 'Name' ),
					'slug'         => $slug,
					'isActive'     => $slug === $current_stylesheet,
					'isBlockTheme' => true,
					'screenshot'   => $theme->get_screenshot(),
					'isInstalled'  => true,
				);
			}
		}

		$suggested       = array();
		$installed_slugs = array_map(
			static function ( array $theme ): string {
				return (string) $theme['slug'];
			},
			$installed
		);

		foreach ( self::SUGGESTED_BLOCK_THEMES as $theme ) {
			if ( in_array( $theme['slug'], $installed_slugs, true ) ) {
				continue;
			}

			$theme['isInstalled']  = false;
			$theme['isBlockTheme'] = true;
			$theme['screenshot']   = $this->get_remote_theme_screenshot( (string) $theme['slug'], false );
			$suggested[]           = $theme;
		}

		return array(
			'currentTheme'         => $current,
			'installedBlockThemes' => $installed,
			'suggestedCoreThemes'  => $suggested,
		);
	}

	/**
	 * Get the screenshot URL of a theme that is not installed, from the WordPress.org themes API.
	 *
	 * The result is cached for a day, or for an hour when the API fails, and an
	 * empty string means the card shows no image.
	 *
	 * @param string $slug  Theme slug.
	 * @param bool   $fetch Whether to ask WordPress.org when nothing is cached. The page render passes false.
	 *
	 * @return string The screenshot URL, or an empty string.
	 */
	private function get_remote_theme_screenshot( string $slug, bool $fetch ): string {
		$cache_key = 'blockshift_theme_screenshot_' . sanitize_key( $slug );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) ) {
			return $cached;
		}

		if ( ! $fetch ) {
			return '';
		}

		require_once ABSPATH . 'wp-admin/includes/theme.php';

		$api = themes_api(
			'theme_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'sections'       => false,
					'screenshot_url' => true,
				),
			)
		);

		$screenshot = ! is_wp_error( $api ) && ! empty( $api->screenshot_url ) ? esc_url_raw( (string) $api->screenshot_url ) : '';
		if ( 0 === strpos( $screenshot, '//' ) ) {
			$screenshot = 'https:' . $screenshot;
		}

		set_transient( $cache_key, $screenshot, '' === $screenshot ? HOUR_IN_SECONDS : DAY_IN_SECONDS );

		return $screenshot;
	}

	/**
	 * Retrieve detected header/footer templates with metadata.
	 */
	private function get_header_footer_templates_raw(): array {
		if ( null !== $this->cached_templates ) {
			return $this->cached_templates;
		}

		$templates = array(
			'headers' => array(),
			'footers' => array(),
		);

		$elementor_pro = $this->find_elementor_pro_templates();
		$hfe           = $this->find_header_footer_elementor_templates();

		$templates['headers'] = array_merge( $templates['headers'], $elementor_pro['headers'], $hfe['headers'] );
		$templates['footers'] = array_merge( $templates['footers'], $elementor_pro['footers'], $hfe['footers'] );

		$this->cached_templates = $templates;

		return $templates;
	}

	/**
	 * Detect Elementor Pro theme builder templates.
	 */
	private function find_elementor_pro_templates(): array {
		$results = array(
			'headers' => array(),
			'footers' => array(),
		);

		$query = new WP_Query(
			array(
				'post_type'      => 'elementor_library',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => - 1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'     => '_elementor_template_type',
						'value'   => array( 'header', 'footer' ),
						'compare' => 'IN',
					),
				),
			)
		);

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$type = get_post_meta( $post->ID, '_elementor_template_type', true );
			if ( 'header' !== $type && 'footer' !== $type ) {
				continue;
			}

			$is_global = $this->is_elementor_pro_template_global( (int) $post->ID );
			$mapped    = $this->map_template_post_to_array( $post, self::TEMPLATE_SOURCE_ELEMENTOR_PRO, $type, $is_global );

			if ( 'header' === $type ) {
				$results['headers'][] = $mapped;
			} else {
				$results['footers'][] = $mapped;
			}
		}

		wp_reset_postdata();

		return $results;
	}

	/**
	 * Detect templates from Header Footer Elementor plugin.
	 */
	private function find_header_footer_elementor_templates(): array {
		$results = array(
			'headers' => array(),
			'footers' => array(),
		);

		$query = new WP_Query(
			array(
				'post_type'      => 'elementor-hf',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => - 1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'     => 'ehf_template_type',
						'value'   => array( 'type_header', 'type_footer' ),
						'compare' => 'IN',
					),
				),
			)
		);

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$type_meta = get_post_meta( $post->ID, 'ehf_template_type', true );
			if ( 'type_header' !== $type_meta && 'type_footer' !== $type_meta ) {
				continue;
			}

			$type      = 'type_header' === $type_meta ? 'header' : 'footer';
			$is_global = $this->is_header_footer_elementor_global( (int) $post->ID );
			$mapped    = $this->map_template_post_to_array( $post, self::TEMPLATE_SOURCE_HEADER_FOOTER, $type, $is_global );

			if ( 'header' === $type ) {
				$results['headers'][] = $mapped;
			} else {
				$results['footers'][] = $mapped;
			}
		}

		wp_reset_postdata();

		return $results;
	}

	/**
	 * Map a template post to an internal array structure.
	 */
	private function map_template_post_to_array( WP_Post $post, string $source, string $type, bool $is_global ): array {
		$target_pages = array();

		if ( self::TEMPLATE_SOURCE_ELEMENTOR_PRO === $source ) {
			$targets      = $this->get_elementor_pro_template_targets( (int) $post->ID );
			$target_pages = $targets['pages'] ?? array();
		} elseif ( self::TEMPLATE_SOURCE_HEADER_FOOTER === $source ) {
			$targets      = $this->get_header_footer_elementor_template_targets( (int) $post->ID );
			$target_pages = $targets['pages'] ?? array();
		}

		$last_result = get_post_meta( $post->ID, '_blockshift_last_result', true );
		$status_key  = is_array( $last_result ) && isset( $last_result['status'] ) ? (string) $last_result['status'] : '';
		$last_time   = is_array( $last_result ) && ! empty( $last_result['time'] ) ? (string) $last_result['time'] : '';

		$conversion_status = $this->map_status_to_badge( $status_key );

		$last_converted = '';
		if ( '' !== $last_time ) {
			$timestamp = strtotime( $last_time );
			if ( false !== $timestamp ) {
				$last_converted = date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
			}
		}

		return array(
			'id'                  => (int) $post->ID,
			'title'               => get_the_title( $post ),
			'status'              => get_post_status( $post ),
			'conversion_status'   => $conversion_status,
			'last_result_status'  => $status_key,
			'last_result_message' => is_array( $last_result ) && isset( $last_result['message'] ) ? (string) $last_result['message'] : '',
			'last_converted'      => $last_converted,
			'source'              => $source,
			'type'                => $type,
			'post_type'           => get_post_type( $post ),
			'is_global'           => $is_global,
			'target_pages'        => array_values( array_unique( array_filter( array_map( 'absint', $target_pages ) ) ) ),
			'modified'            => $this->get_post_modified_timestamp( $post ),
		);
	}

	/**
	 * Extract page-specific targets for an Elementor Pro template.
	 */
	private function get_elementor_pro_template_targets( int $post_id ): array {
		$conditions = get_post_meta( $post_id, '_elementor_conditions', true );

		if ( is_string( $conditions ) && '' !== $conditions ) {
			$decoded = json_decode( $conditions, true );
			if ( is_array( $decoded ) ) {
				$conditions = $decoded;
			}
		}

		if ( ! is_array( $conditions ) ) {
			return array( 'pages' => array() );
		}

		$pages = array();

		foreach ( $conditions as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}

			foreach ( $group as $condition ) {
				if ( ! is_array( $condition ) ) {
					continue;
				}

				$type = isset( $condition['type'] ) ? (string) $condition['type'] : 'include';
				if ( 'include' !== $type ) {
					continue;
				}

				foreach ( array( 'id', 'post_id', 'sub_id' ) as $key ) {
					if ( ! empty( $condition[ $key ] ) ) {
						$pages[] = absint( $condition[ $key ] );
					}
				}

				if ( isset( $condition['value'] ) ) {
					$this->collect_page_ids_from_value( $condition['value'], $pages );
				}

				if ( isset( $condition['name'] ) ) {
					$this->collect_page_ids_from_value( $condition['name'], $pages );
				}

				if ( isset( $condition['sub_name'] ) ) {
					$this->collect_page_ids_from_value( $condition['sub_name'], $pages );
				}
			}
		}

		$pages = array_values( array_unique( array_filter( array_map( 'absint', $pages ) ) ) );

		return array(
			'pages' => $pages,
		);
	}

	/**
	 * Extract page-specific targets for a Header Footer Elementor template.
	 */
	private function get_header_footer_elementor_template_targets( int $post_id ): array {
		$include_locations = get_post_meta( $post_id, 'ehf_target_include_locations', true );
		$include_locations = maybe_unserialize( $include_locations );

		$pages = array();

		if ( is_array( $include_locations ) ) {
			foreach ( $include_locations as $location ) {
				$this->collect_page_ids_from_value( $location, $pages );
			}
		}

		$exclude_locations = get_post_meta( $post_id, 'ehf_target_exclude_locations', true );
		$exclude_locations = maybe_unserialize( $exclude_locations );

		if ( is_array( $exclude_locations ) && ! empty( $pages ) ) {
			$excluded = array();
			foreach ( $exclude_locations as $location ) {
				$this->collect_page_ids_from_value( $location, $excluded );
			}

			if ( ! empty( $excluded ) ) {
				$pages = array_diff( $pages, $excluded );
			}
		}

		$pages = array_values( array_unique( array_filter( array_map( 'absint', $pages ) ) ) );

		return array(
			'pages' => $pages,
		);
	}

	/**
	 * Collect page IDs from a mixed value.
	 *
	 * @param mixed $value Value to inspect.
	 * @param array $pages Accumulator for page IDs.
	 */
	private function collect_page_ids_from_value( $value, array &$pages ): void {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$this->collect_page_ids_from_value( $item, $pages );
			}

			return;
		}

		if ( is_numeric( $value ) ) {
			$pages[] = absint( $value );

			return;
		}

		if ( is_string( $value ) ) {
			if ( preg_match_all( '/\d+/', $value, $matches ) && ! empty( $matches[0] ) ) {
				foreach ( $matches[0] as $match ) {
					$pages[] = absint( $match );
				}
			}
		}
	}

	/**
	 * Determine if an Elementor Pro template targets the entire site.
	 */
	private function is_elementor_pro_template_global( int $post_id ): bool {
		$conditions = get_post_meta( $post_id, '_elementor_conditions', true );

		if ( is_string( $conditions ) && '' !== $conditions ) {
			$decoded = json_decode( $conditions, true );
			if ( is_array( $decoded ) ) {
				$conditions = $decoded;
			}
		}

		if ( ! is_array( $conditions ) ) {
			return false;
		}

		foreach ( $conditions as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}

			foreach ( $group as $condition ) {
				if ( ! is_array( $condition ) ) {
					continue;
				}

				$type = isset( $condition['type'] ) ? (string) $condition['type'] : 'include';
				if ( 'include' !== $type ) {
					continue;
				}

				$value = $condition['value'] ?? $condition['sub_name'] ?? $condition['name'] ?? '';
				if ( is_string( $value ) && $this->value_matches_entire_site( $value ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Determine if a Header Footer Elementor template targets the entire site.
	 */
	private function is_header_footer_elementor_global( int $post_id ): bool {
		$include_locations = get_post_meta( $post_id, 'ehf_target_include_locations', true );
		$include_locations = maybe_unserialize( $include_locations );

		if ( $this->contains_entire_site_flag( $include_locations ) ) {
			$exclude_locations = get_post_meta( $post_id, 'ehf_target_exclude_locations', true );
			$exclude_locations = maybe_unserialize( $exclude_locations );

			if ( ! $this->contains_entire_site_flag( $exclude_locations ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if a value includes an entire site flag.
	 *
	 * @param mixed $value Value to inspect.
	 */
	private function contains_entire_site_flag( $value ): bool {
		if ( empty( $value ) ) {
			return false;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( $this->contains_entire_site_flag( $item ) ) {
					return true;
				}
			}

			return false;
		}

		if ( is_string( $value ) ) {
			return $this->value_matches_entire_site( $value );
		}

		return false;
	}

	/**
	 * Determine whether a string indicates entire site coverage.
	 */
	private function value_matches_entire_site( string $value ): bool {
		$normalized = strtolower( $value );

		return false !== strpos( $normalized, 'entire_site' )
				|| false !== strpos( $normalized, 'entire-site' )
				|| false !== strpos( $normalized, 'entire site' )
				|| false !== strpos( $normalized, 'global' );
	}

	/**
	 * Retrieve a human readable label for template source.
	 */
	private function get_template_source_label( string $source ): string {
		switch ( $source ) {
			case self::TEMPLATE_SOURCE_HEADER_FOOTER:
				return esc_html__( 'Header Footer Elementor', 'migrate-off-elementor' );
			case self::TEMPLATE_SOURCE_ELEMENTOR_PRO:
			default:
				return esc_html__( 'Elementor Pro', 'migrate-off-elementor' );
		}
	}

	/**
	 * Safely retrieve the modified timestamp for a post.
	 */
	private function get_post_modified_timestamp( WP_Post $post ): int {
		$timestamp = strtotime( (string) $post->post_modified_gmt );
		if ( false === $timestamp || $timestamp <= 0 ) {
			$timestamp = strtotime( (string) $post->post_modified );
		}

		if ( false === $timestamp || $timestamp <= 0 ) {
			$timestamp = time();
		}

		return (int) $timestamp;
	}

	/**
	 * Map a WP_Post instance to the structure expected by the wizard.
	 *
	 * @param WP_Post $post Post object.
	 */
	private function map_page_to_array( WP_Post $post ): array {
		$last_result = get_post_meta( $post->ID, '_blockshift_last_result', true );

		if ( is_array( $last_result ) ) {
			$last_result = $this->clean_invalid_converted_target_meta( (int) $post->ID, $last_result );
		}

		$status_key = is_array( $last_result ) && isset( $last_result['status'] ) ? (string) $last_result['status'] : '';
		$last_time  = is_array( $last_result ) && ! empty( $last_result['time'] ) ? (string) $last_result['time'] : '';
		$target_id  = is_array( $last_result ) && ! empty( $last_result['target'] ) ? absint( $last_result['target'] ) : 0;

		$conversion_status = $this->map_status_to_badge( $status_key );

		$last_converted = '';
		if ( '' !== $last_time ) {
			$timestamp = strtotime( $last_time );
			if ( false !== $timestamp ) {
				$last_converted = date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
			}
		}

		$view_converted = $target_id ? get_permalink( $target_id ) : '';

		$post_type_slug  = (string) get_post_type( $post );
		$post_type_label = $post_type_slug;
		$pt_object       = get_post_type_object( $post_type_slug );
		if ( $pt_object ) {
			if ( ! empty( $pt_object->labels->singular_name ) ) {
				$post_type_label = (string) $pt_object->labels->singular_name;
			} elseif ( ! empty( $pt_object->label ) ) {
				$post_type_label = (string) $pt_object->label;
			}
		}

		return array(
			'id'                => (int) $post->ID,
			'title'             => get_the_title( $post ),
			'status'            => get_post_status( $post ),
			'conversionStatus'  => $conversion_status,
			'lastResultStatus'  => $status_key,
			'lastResultMessage' => is_array( $last_result ) && isset( $last_result['message'] ) ? (string) $last_result['message'] : '',
			'lastConverted'     => $last_converted,
			'hasConflict'       => $target_id > 0,
			'isOutdated'        => 'success' === $status_key && $target_id > 0 && $this->is_outdated_conversion( (int) $post->ID, $target_id ),
			'targetId'          => $target_id,
			'viewConvertedUrl'  => $view_converted,
			'editUrl'           => get_edit_post_link( $post ),
			'slug'              => $post->post_name,
			'postType'          => $post_type_slug,
			'postTypeLabel'     => $post_type_label,
		);
	}

	/**
	 * Prepare job pages configuration.
	 *
	 * @param array $page_ids Selected page IDs.
	 */
	private function prepare_job_pages( array $page_ids ): array {
		$pages = array();

		$convertible = $this->get_convertible_post_types();

		foreach ( $page_ids as $page_id ) {
			$post = get_post( $page_id );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( ! in_array( get_post_type( $post ), $convertible, true ) ) {
				continue;
			}
			// Convertible post types are discovered dynamically, so the wizard
			// can surface a type whose own capabilities the caller does not
			// hold. Ask per item rather than trusting the edit_pages gate.
			if ( ! Admin_Settings::current_user_can_convert_post( (int) $page_id, (string) get_post_type( $post ) ) ) {
				continue;
			}

			$pages[] = array(
				'id'    => (int) $page_id,
				'title' => get_the_title( $post ),
			);
		}

		return $pages;
	}

	/**
	 * Normalize template selection payload.
	 *
	 * @param mixed $raw Raw selection data from the request.
	 */
	private function normalize_template_selection( $raw ): array {
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$raw = $decoded;
			} else {
				$raw = array( $raw );
			}
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$ids = array();
		foreach ( $raw as $value ) {
			if ( is_array( $value ) && isset( $value['id'] ) ) {
				$ids[] = absint( $value['id'] );
			} else {
				$ids[] = absint( $value );
			}
		}

		$ids = array_values( array_unique( array_filter( $ids ) ) );

		return $ids;
	}

	/**
	 * Prepare job templates configuration.
	 */
	private function prepare_job_templates( string $mode, array $selected_headers, array $selected_footers, int $default_header, int $default_footer ): array {
		// Auto mode selects every detected template when the request names
		// none, so the capability has to be re-checked here and not only
		// against what the request explicitly asked for.
		if ( ! self::current_user_can_manage_template_parts() ) {
			return array(
				'headers'        => array(),
				'footers'        => array(),
				'default_header' => 0,
				'default_footer' => 0,
			);
		}

		$detected     = $this->get_header_footer_templates_raw();
		$header_index = array();
		foreach ( $detected['headers'] as $template ) {
			$header_index[ (int) $template['id'] ] = $template;
		}

		$footer_index = array();
		foreach ( $detected['footers'] as $template ) {
			$footer_index[ (int) $template['id'] ] = $template;
		}

		$headers           = array();
		$footers           = array();
		$header_default_id = 0;
		$footer_default_id = 0;

		// For auto mode with no explicit selection sent, fall back to all detected templates.
		if ( 'auto' === $mode && empty( $selected_headers ) ) {
			$selected_headers = array_keys( $header_index );
		}
		if ( 'auto' === $mode && empty( $selected_footers ) ) {
			$selected_footers = array_keys( $footer_index );
		}

		// Resolve the default for each type. For auto mode with no explicit preferred ID,
		// use pick_default_template_id to choose the best candidate.
		if ( 'auto' === $mode && 0 === $default_header && ! empty( $selected_headers ) ) {
			$default_header = $this->pick_default_template_id( array_values( array_intersect_key( $header_index, array_flip( $selected_headers ) ) ) );
		}
		if ( 'auto' === $mode && 0 === $default_footer && ! empty( $selected_footers ) ) {
			$default_footer = $this->pick_default_template_id( array_values( array_intersect_key( $footer_index, array_flip( $selected_footers ) ) ) );
		}

		$header_default_id = $this->determine_custom_default( $selected_headers, $header_index, $default_header );
		$footer_default_id = $this->determine_custom_default( $selected_footers, $footer_index, $default_footer );

		foreach ( $selected_headers as $header_id ) {
			if ( ! isset( $header_index[ $header_id ] ) ) {
				continue;
			}

			$headers[] = $this->build_job_template_entry( $header_index[ $header_id ], $header_default_id === $header_id );
		}

		foreach ( $selected_footers as $footer_id ) {
			if ( ! isset( $footer_index[ $footer_id ] ) ) {
				continue;
			}

			$footers[] = $this->build_job_template_entry( $footer_index[ $footer_id ], $footer_default_id === $footer_id );
		}

		return array(
			'headers'        => $headers,
			'footers'        => $footers,
			'default_header' => $header_default_id,
			'default_footer' => $footer_default_id,
		);
	}

	/**
	 * Pick the default template ID prioritizing global matches.
	 */
	private function pick_default_template_id( array $templates ): int {
		if ( empty( $templates ) ) {
			return 0;
		}

		$global = array_filter(
			$templates,
			static function ( array $template ): bool {
				return ! empty( $template['is_global'] );
			}
		);

		if ( ! empty( $global ) ) {
			usort(
				$global,
				static function ( array $a, array $b ): int {
					return ( $b['modified'] ?? 0 ) <=> ( $a['modified'] ?? 0 );
				}
			);

			return (int) $global[0]['id'];
		}

		usort(
			$templates,
			static function ( array $a, array $b ): int {
				return ( $b['modified'] ?? 0 ) <=> ( $a['modified'] ?? 0 );
			}
		);

		return (int) $templates[0]['id'];
	}

	/**
	 * Build a job template entry for queue processing.
	 */
	private function build_job_template_entry( array $template, bool $is_default ): array {
		$type = 'header' === $template['type'] ? 'header' : 'footer';
		$role = $is_default
			? ( 'header' === $type ? self::TEMPLATE_ROLE_DEFAULT_HEADER : self::TEMPLATE_ROLE_DEFAULT_FOOTER )
			: self::TEMPLATE_ROLE_EXTRA;

		return array(
			'id'           => (int) $template['id'],
			'title'        => $template['title'],
			'source'       => $template['source'],
			'type'         => $type,
			'is_default'   => $is_default,
			'role'         => $role,
			'is_global'    => ! empty( $template['is_global'] ),
			'target_pages' => $template['target_pages'] ?? array(),
		);
	}

	/**
	 * Determine default selection for custom mode.
	 */
	private function determine_custom_default( array $selected_ids, array $index, int $preferred ): int {
		if ( $preferred && in_array( $preferred, $selected_ids, true ) && isset( $index[ $preferred ] ) ) {
			return $preferred;
		}

		foreach ( $selected_ids as $id ) {
			if ( isset( $index[ $id ] ) && ! empty( $index[ $id ]['is_global'] ) ) {
				return (int) $id;
			}
		}

		return $selected_ids[0] ?? 0;
	}

	/**
	 * Build job options based on mode and conflict policy.
	 */
	private function build_job_options( string $mode, string $conflict_policy, bool $skip_converted ): array {
		$options = array(
			'mode'            => 'create',
			'wrap_full_width' => false,
			'assign_template' => false,
			'keep_meta'       => Admin_Settings::is_copy_meta_enabled(),
			'skip_converted'  => $skip_converted,
			'conflict_policy' => $conflict_policy,
		);

		if ( 'overwrite' === $conflict_policy ) {
			$options['mode']           = 'update';
			$options['skip_converted'] = false;
		} elseif ( 'duplicate' === $conflict_policy ) {
			$options['mode']           = 'create';
			$options['skip_converted'] = false;
		}

		return $options;
	}
	/**
	 * Validate a candidate converted target ID.
	 *
	 * We must never treat the Elementor source as the target, and we must refuse
	 * any candidate that still has Elementor data.
	 *
	 * @param int $source_id Source Elementor page ID.
	 * @param int $candidate_id Candidate target ID from stored meta.
	 */
	private function validate_converted_target_id( int $source_id, int $candidate_id ): int {
		if ( $candidate_id <= 0 ) {
			return 0;
		}

		if ( $candidate_id === $source_id ) {
			return 0;
		}

		$candidate = get_post( $candidate_id );
		if ( ! ( $candidate instanceof WP_Post ) ) {
			return 0;
		}

		if ( ! in_array( $candidate->post_type, $this->get_convertible_post_types(), true ) ) {
			return 0;
		}

		if ( 'trash' === get_post_status( $candidate_id ) ) {
			return 0;
		}

		// If it still has Elementor JSON, it is not a clean Gutenberg copy.
		$elementor_data = get_post_meta( $candidate_id, '_elementor_data', true );
		if ( ! empty( $elementor_data ) ) {
			return 0;
		}

		return $candidate_id;
	}


	/**
	 * Remove stale converted target linkage from page conversion meta.
	 *
	 * @param int   $source_id Source Elementor page ID.
	 * @param array $last_result Stored conversion result meta.
	 */
	private function clean_invalid_converted_target_meta( int $source_id, array $last_result ): array {
		$candidate_id = 0;

		if ( ! empty( $last_result['converted_post_id'] ) ) {
			$candidate_id = absint( $last_result['converted_post_id'] );
		} elseif ( ! empty( $last_result['target'] ) ) {
			$candidate_id = absint( $last_result['target'] );
		}

		if ( $candidate_id <= 0 ) {
			return $last_result;
		}

		$valid_target_id = $this->validate_converted_target_id( $source_id, $candidate_id );
		if ( $valid_target_id > 0 ) {
			return $last_result;
		}

		unset(
			$last_result['target'],
			$last_result['converted_post_id'],
			$last_result['status'],
			$last_result['message'],
			$last_result['time']
		);

		if ( empty( $last_result ) ) {
			delete_post_meta( $source_id, '_blockshift_last_result' );
			return array();
		}

		update_post_meta( $source_id, '_blockshift_last_result', $last_result );

		return $last_result;
	}

	/**
	 * Handle requested theme switch and optional Additional CSS migration.
	 *
	 * @param bool   $change_theme Whether a theme switch was requested.
	 * @param string $new_theme Target theme slug/stylesheet.
	 * @param bool   $copy_custom_css Whether to copy Additional CSS.
	 * @param string $mode Wizard mode (auto/custom).
	 */
	private function maybe_switch_theme( bool $change_theme, string $new_theme, bool $copy_custom_css, string $mode ) {
		if ( ! $change_theme || '' === $new_theme ) {
			return true;
		}

		// Last line of defence: whatever route reached here, switching the
		// site's theme requires the capability core requires for it.
		if ( ! self::current_user_can_switch_theme() ) {
			return new WP_Error(
				'blockshift-theme-switch-permissions',
				esc_html__( 'You do not have permission to change the site theme.', 'migrate-off-elementor' )
			);
		}

		$current_stylesheet = get_stylesheet();
		if ( $new_theme === $current_stylesheet ) {
			return true;
		}

		$should_copy_css = $copy_custom_css || 'auto' === $mode;
		$existing_css    = '';

		if ( $should_copy_css ) {
			$existing_css = (string) wp_get_custom_css( $current_stylesheet );
		}

		$themes = wp_get_themes();
		if ( ! isset( $themes[ $new_theme ] ) ) {
			$install = $this->install_theme_if_needed( $new_theme );
			if ( is_wp_error( $install ) ) {
				return $install;
			}
			$themes = wp_get_themes();
			if ( ! isset( $themes[ $new_theme ] ) ) {
				return new WP_Error( 'blockshift-theme-missing', esc_html__( 'The selected theme is not available.', 'migrate-off-elementor' ) );
			}
		}

		switch_theme( $new_theme );

		if ( get_stylesheet() !== $new_theme ) {
			return new WP_Error( 'blockshift-theme-switch-failed', esc_html__( 'Unable to switch to the selected theme.', 'migrate-off-elementor' ) );
		}

		if ( $should_copy_css && '' !== trim( $existing_css ) ) {
			$new_theme_css = (string) wp_get_custom_css( $new_theme );
			$comment       = '/* Migrated from ' . $current_stylesheet . ' */';
			$combined_css  = $new_theme_css;

			if ( '' !== trim( $combined_css ) ) {
				$combined_css .= "\n\n";
			}

			$combined_css .= $comment . "\n" . $existing_css;

			$result = wp_update_custom_css_post(
				$combined_css,
				array(
					'stylesheet' => $new_theme,
				)
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Convert a theme WP_Error into a non-fatal job warning.
	 *
	 * @param WP_Error $error Theme operation error.
	 */
	private function build_theme_warning_from_error( WP_Error $error ): array {
		$warning_code = 'theme_switch_failed';
		$error_code   = (string) $error->get_error_code();

		if ( false !== strpos( $error_code, 'install' ) ) {
			$warning_code = 'theme_install_failed';
		}

		$message = esc_html__( 'Theme install/switch failed — conversion continued using current theme. To use this theme, please update WordPress.', 'migrate-off-elementor' );
		if ( false !== strpos( $error_code, 'incompatible' ) || ( false !== strpos( strtolower( $error->get_error_message() ), 'requires' ) && false !== strpos( strtolower( $error->get_error_message() ), 'WordPress' ) ) ) {
			$warning_code = 'theme_incompatible_wp';
		}

		return array(
			'code'    => $warning_code,
			'message' => $message,
			'details' => $error->get_error_message(),
		);
	}

	/**
	 * Install a theme if it is not already available.
	 *
	 * @param string $slug Theme slug.
	 *
	 * @return true|WP_Error
	 */
	private function install_theme_if_needed( string $slug ) {
		// If the theme is already installed, nothing to do.
		$themes = wp_get_themes();
		if ( isset( $themes[ $slug ] ) ) {
			return true;
		}

		if ( ! current_user_can( 'install_themes' ) || ! self::current_user_can_switch_theme() ) {
			return new WP_Error(
				'blockshift-theme-install-permissions',
				esc_html__( 'You do not have permission to install themes.', 'migrate-off-elementor' )
			);
		}

		// Load required admin helpers.
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( ! function_exists( 'themes_api' ) ) {
			return new WP_Error(
				'blockshift-theme-install-missing-api',
				esc_html__( 'Theme installation API is not available on this site.', 'migrate-off-elementor' )
			);
		}

		// Fetch theme information from WordPress.org.
		$api = themes_api(
			'theme_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'sections' => false,
				),
			)
		);

		if ( is_wp_error( $api ) ) {
			return $api;
		}

		if ( ! empty( $api->requires ) && version_compare( get_bloginfo( 'version' ), (string) $api->requires, '<' ) ) {
			return new WP_Error(
				'blockshift-theme-incompatible-wp',
				esc_html__( 'This theme requires a newer WordPress version.', 'migrate-off-elementor' )
			);
		}

		if ( empty( $api->download_link ) ) {
			return new WP_Error(
				'blockshift-theme-install-no-download',
				esc_html__( 'Could not find a download link for the selected theme.', 'migrate-off-elementor' )
			);
		}

		// Use Theme_Upgrader to download and install the theme.
		$upgrader = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );

		$result = $upgrader->install( $api->download_link );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! $result ) {
			return new WP_Error(
				'blockshift-theme-install-failed',
				esc_html__( 'Theme installation failed.', 'migrate-off-elementor' )
			);
		}

		// Refresh the theme cache so wp_get_themes() can see the new theme.
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache();
		}

		return true;
	}

	/**
	 * Process a single page conversion.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $options Conversion options.
	 */
	public function process_single_post( int $post_id, array $options ): array {
		$post   = get_post( $post_id );
		$result = array(
			'source'            => $post_id,
			'status'            => 'skipped',
			'message'           => '',
			'target'            => 0,
			'converted_post_id' => 0,
		);

		if ( ! $post || ! in_array( $post->post_type, $this->get_convertible_post_types(), true ) ) {
			$message           = esc_html__( 'Skipped: only Elementor posts can be converted.', 'migrate-off-elementor' );
			$result['message'] = $message;

			return $result;
		}

		$source_id       = $post_id;
		$conflict_policy = isset( $options['conflict_policy'] ) ? sanitize_key( (string) $options['conflict_policy'] ) : 'skip';

		$existing_target_id = $this->validate_converted_target_id(
			$source_id,
			$this->get_existing_target_id( $source_id )
		);

		// A copy written by an older release is converted again in place when the run asks for it.
		$reconvert_in_place = ! empty( $options['reconvert_outdated'] ) && $existing_target_id > 0 && $this->is_outdated_conversion( $source_id, $existing_target_id );

		if ( ! $reconvert_in_place && ! empty( $options['skip_converted'] ) && $existing_target_id > 0 && $this->has_been_converted( $source_id, $existing_target_id ) ) {
			$title = get_the_title( $source_id );
			/* translators: %s: page title */
			$message                     = sprintf( esc_html__( 'Skipped: “%s” is already converted.', 'migrate-off-elementor' ), $title );
			$result['message']           = $message;
			$result['target']            = $existing_target_id;
			$result['converted_post_id'] = $existing_target_id;

			return $result;
		}

		$json_data = get_post_meta( $source_id, '_elementor_data', true );
		if ( empty( $json_data ) ) {
			$message           = esc_html__( 'Skipped: Elementor data not found.', 'migrate-off-elementor' );
			$result['message'] = $message;

			return $result;
		}

		$decoded = json_decode( $json_data, true );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			$message           = esc_html__( 'Failed: invalid Elementor JSON data.', 'migrate-off-elementor' );
			$result['status']  = 'error';
			$result['message'] = $message;

			return $result;
		}

		$content = Admin_Settings::instance()->convert_json_to_gutenberg_content( array( 'content' => $decoded ) );

		// Capture widget-level log immediately after conversion (before any early returns).
		$result['widget_log'] = null;
		if ( Admin_Settings::is_logging_enabled() ) {
			$_conv_log = Admin_Settings::instance()->get_conversion_log();
			if ( null !== $_conv_log ) {
				$result['widget_log'] = $_conv_log->to_array();
			}
		}

		if ( '' === trim( $content ) ) {
			$message           = esc_html__( 'Failed: conversion produced no Gutenberg content.', 'migrate-off-elementor' );
			$result['status']  = 'error';
			$result['message'] = $message;

			return $result;
		}

		if ( ! empty( $options['wrap_full_width'] ) ) {
			$content = Admin_Settings::instance()->wrap_content_full_width( $content );
		}

		$write_id           = 0;
		$created_new_target = false;

		if ( $existing_target_id > 0 ) {
			if ( 'duplicate' === $conflict_policy && ! $reconvert_in_place ) {
				$write_id = 0;
			} elseif ( 'overwrite' === $conflict_policy || 'update' === $options['mode'] || $reconvert_in_place ) {
				$write_id = $existing_target_id;
			} else {
				$title = get_the_title( $source_id );
				/* translators: %s: page title */
				$message                     = sprintf( esc_html__( 'Skipped: “%s” already has a converted copy.', 'migrate-off-elementor' ), $title );
				$result['message']           = $message;
				$result['target']            = $existing_target_id;
				$result['converted_post_id'] = $existing_target_id;

				return $result;
			}
		}

		if ( $write_id > 0 ) {
			$existing_copy = get_post( $write_id );
			$save          = wp_update_post(
				array_merge(
					array(
						'ID'           => $write_id,
						'post_content' => wp_slash( $content ),
					),
					// The copy now holds the source's current content, so it follows a source that was hidden since.
					$existing_copy instanceof WP_Post ? Admin_Settings::get_visibility_downgrade_fields( $post, $existing_copy ) : array()
				),
				true
			);
		} else {
			$save               = wp_insert_post(
				array_merge(
					array(
						'post_title'   => get_the_title( $source_id ) . ' (Gutenberg)',
						'post_type'    => get_post_type( $source_id ),
						'post_author'  => (int) $post->post_author,
						'post_content' => wp_slash( $content ),
					),
					Admin_Settings::get_source_visibility_fields( $post )
				),
				true
			);
			$created_new_target = ! is_wp_error( $save );
		}

		$write_id = is_wp_error( $save ) ? 0 : (int) $save;

		if ( empty( $write_id ) ) {
			$message           = esc_html__( 'Failed: could not save Gutenberg content.', 'migrate-off-elementor' );
			$result['status']  = 'error';
			$result['message'] = $message;

			return $result;
		}
		$this->clear_elementor_render_meta( $write_id );

		// Link the target to its source for future resolution.
		update_post_meta( $write_id, '_blockshift_source_id', $source_id );

		if ( ! $this->is_overwrite_conversion_sane( $write_id ) ) {
			$result['status']  = 'error';
			$result['message'] = esc_html__( 'Failed: sanity check failed after saving Gutenberg content.', 'migrate-off-elementor' );

			return $result;
		}

		if ( ! empty( $options['keep_meta'] ) ) {
			if ( $created_new_target ) {
				$this->copy_post_meta( $source_id, $write_id );
			} else {
				$this->copy_post_meta( $source_id, $write_id, true );
			}
		} else {
			Admin_Settings::copy_theme_layout_meta( $source_id, (int) $write_id );
		}

		// The page wrapper token becomes the target ID here, in the content and in its stylesheet alike.
		Admin_Settings::instance()->finalize_converted_post( $write_id, $content, true );

		$is_full_width_source = $this->is_full_width_source_page( $source_id, $decoded, $json_data );
		$target_template      = $this->determine_target_template_slug( $source_id, $is_full_width_source );
		$this->apply_target_page_template( $write_id, $target_template );

		$title = get_the_title( $source_id );
		/* translators: %s: page title */
		$message = sprintf( esc_html__( 'Converted “%s” to Gutenberg blocks.', 'migrate-off-elementor' ), $title );

		$result['status']            = 'success';
		$result['message']           = $message;
		$result['target']            = $write_id;
		$result['converted_post_id'] = $write_id;

		return $result;
	}

	/**
	 * Remove Elementor meta that forces Elementor rendering.
	 *
	 * @param int $post_id Post ID.
	 */
	private function clear_elementor_render_meta( int $post_id ): void {
		delete_post_meta( $post_id, '_elementor_data' );
		delete_post_meta( $post_id, '_elementor_edit_mode' );
		delete_post_meta( $post_id, '_elementor_version' );
	}

	/**
	 * Verify overwrite conversion persisted Gutenberg content and removed Elementor override.
	 *
	 * @param int $post_id Post ID.
	 */
	private function is_overwrite_conversion_sane( int $post_id ): bool {
		$saved_content  = (string) get_post_field( 'post_content', $post_id );
		$elementor_data = get_post_meta( $post_id, '_elementor_data', true );

		return false !== strpos( $saved_content, '<!-- wp:' ) && empty( $elementor_data );
	}

	/**
	 * Copy non-Elementor meta values to the target post.
	 *
	 * @param int  $source_id Source post ID.
	 * @param int  $target_id Target post ID.
	 * @param bool $update_mode Whether we are updating the same post.
	 */
	private function copy_post_meta( int $source_id, int $target_id, bool $update_mode = false ): void {
		Admin_Settings::copy_source_post_meta( $source_id, $target_id, $update_mode );
	}

	/**
	 * Whether a converted copy was written by a release older than the current block markup.
	 *
	 * Releases before the markup version existed stored none, so their copies count as outdated.
	 *
	 * @param int $post_id   Source post ID.
	 * @param int $target_id Converted post ID, or zero.
	 *
	 * @return bool
	 */
	private function is_outdated_conversion( int $post_id, int $target_id ): bool {
		if ( ! $this->has_been_converted( $post_id, $target_id ) ) {
			return false;
		}

		$version = $target_id > 0 ? (int) get_post_meta( $target_id, self::MARKUP_VERSION_META, true ) : (int) get_post_meta( $post_id, self::MARKUP_VERSION_META, true );

		return $version < self::MARKUP_VERSION;
	}

	/**
	 * Whether a post has a successful conversion on record.
	 *
	 * @param int $post_id   Source post ID.
	 * @param int $target_id Converted post ID, or zero.
	 *
	 * @return bool
	 */
	private function has_been_converted( int $post_id, int $target_id ): bool {
		$converted_time = '';

		if ( $target_id > 0 ) {
			$converted_time = get_post_meta( $target_id, '_blockshift_last_converted', true );
		}

		if ( empty( $converted_time ) ) {
			$converted_time = get_post_meta( $post_id, '_blockshift_last_converted', true );
		}

		return ! empty( $converted_time );
	}

	/**
	 * Attempt to locate a previously converted target ID.
	 *
	 * @param int $post_id Source post ID.
	 */
	private function get_existing_target_id( int $post_id ): int {
		$last_result = get_post_meta( $post_id, '_blockshift_last_result', true );
		if ( is_array( $last_result ) && ! empty( $last_result['converted_post_id'] ) ) {
			return absint( $last_result['converted_post_id'] );
		}

		if ( is_array( $last_result ) && ! empty( $last_result['target'] ) ) {
			return absint( $last_result['target'] );
		}

		return 0;
	}

	/**
	 * Convert a header/footer template into a Gutenberg template part.
	 */
	private function process_template_conversion( array $template_info, array $options ): array {
		$result = array(
			'status'   => 'skipped',
			'message'  => '',
			'target'   => 0,
			'view_url' => '',
		);

		$post = get_post( (int) $template_info['id'] );
		if ( ! $post instanceof WP_Post ) {
			$result['message'] = esc_html__( 'Skipped: template not found.', 'migrate-off-elementor' );

			return $result;
		}

		$existing_target = $this->find_existing_template_part( (int) $template_info['id'], (string) $template_info['source'] );

		$last_result = get_post_meta( $post->ID, '_blockshift_last_result', true );
		if ( ! $existing_target && is_array( $last_result ) && ! empty( $last_result['target'] ) ) {
			$existing_target = absint( $last_result['target'] );
		}

		$last_status = is_array( $last_result ) && isset( $last_result['status'] ) ? (string) $last_result['status'] : '';

		if ( ! empty( $options['skip_converted'] ) && 'success' === $last_status && $existing_target ) {
			$this->update_template_part_role( $existing_target, (string) $template_info['role'], (string) $template_info['type'] );
			$takeover = $this->maybe_take_over_theme_part( (int) $existing_target, $template_info, $options );
			$message  = trim( esc_html__( 'Skipped: template already converted.', 'migrate-off-elementor' ) . ' ' . $takeover['note'] );

			$result['warning'] = $takeover['warning'];

			$edit_link = $existing_target ? get_edit_post_link( $existing_target, '' ) : '';
			if ( $existing_target && ! $edit_link ) {
				$edit_link = admin_url( 'post.php?post=' . $existing_target . '&action=edit' );
			}

			$result['message']  = $message;
			$result['target']   = $existing_target;
			$result['view_url'] = (string) $edit_link;

			return $result;
		}

		// The conflict policy covers template parts as it does pages: an existing part is only rewritten on "overwrite".
		$conflict_policy = isset( $options['conflict_policy'] ) ? sanitize_key( (string) $options['conflict_policy'] ) : 'skip';
		if ( $existing_target && 'skip' === $conflict_policy ) {
			$edit_link = get_edit_post_link( $existing_target, '' );

			$takeover = $this->maybe_take_over_theme_part( (int) $existing_target, $template_info, $options );

			$result['message']  = trim( esc_html__( 'Skipped: this template already has a converted template part.', 'migrate-off-elementor' ) . ' ' . $takeover['note'] );
			$result['warning']  = $takeover['warning'];
			$result['target']   = $existing_target;
			$result['view_url'] = $edit_link ? (string) $edit_link : admin_url( 'post.php?post=' . $existing_target . '&action=edit' );

			return $result;
		}

		$json_data = get_post_meta( $post->ID, '_elementor_data', true );
		if ( empty( $json_data ) ) {
			$message   = esc_html__( 'Skipped: Elementor data not found.', 'migrate-off-elementor' );
			$edit_link = $existing_target ? get_edit_post_link( $existing_target, '' ) : '';
			if ( $existing_target && ! $edit_link ) {
				$edit_link = admin_url( 'post.php?post=' . $existing_target . '&action=edit' );
			}

			$result['message']  = $message;
			$result['target']   = $existing_target;
			$result['view_url'] = (string) $edit_link;

			return $result;
		}

		$decoded = json_decode( $json_data, true );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			$message   = esc_html__( 'Failed: invalid Elementor JSON data.', 'migrate-off-elementor' );
			$edit_link = $existing_target ? get_edit_post_link( $existing_target, '' ) : '';
			if ( $existing_target && ! $edit_link ) {
				$edit_link = admin_url( 'post.php?post=' . $existing_target . '&action=edit' );
			}

			$result['status']   = 'error';
			$result['message']  = $message;
			$result['target']   = $existing_target;
			$result['view_url'] = (string) $edit_link;

			return $result;
		}

		$content = Admin_Settings::instance()->convert_json_to_gutenberg_content( array( 'content' => $decoded ) );

		// Capture widget-level log immediately after conversion.
		$result['widget_log'] = null;
		if ( Admin_Settings::is_logging_enabled() ) {
			$_conv_log = Admin_Settings::instance()->get_conversion_log();
			if ( null !== $_conv_log ) {
				$result['widget_log'] = $_conv_log->to_array();
			}
		}

		if ( '' === trim( $content ) ) {
			$message   = esc_html__( 'Failed: conversion produced no Gutenberg content.', 'migrate-off-elementor' );
			$edit_link = $existing_target ? get_edit_post_link( $existing_target, '' ) : '';
			if ( $existing_target && ! $edit_link ) {
				$edit_link = admin_url( 'post.php?post=' . $existing_target . '&action=edit' );
			}

			$result['status']   = 'error';
			$result['message']  = $message;
			$result['target']   = $existing_target;
			$result['view_url'] = (string) $edit_link;

			return $result;
		}

		$target_id = $this->save_template_part( $template_info, $post, $content, 'duplicate' === $conflict_policy ? 0 : $existing_target );
		if ( ! $target_id ) {
			$message           = esc_html__( 'Failed: could not save Gutenberg template.', 'migrate-off-elementor' );
			$result['status']  = 'error';
			$result['message'] = $message;
			$result['target']  = $existing_target;

			return $result;
		}

		Admin_Settings::instance()->finalize_converted_post( $target_id, $content, true );
		External_CSS_Service::register_global_css_post( $target_id );

		$this->store_template_part_meta( $target_id, $template_info );
		$this->update_template_part_role( $target_id, (string) $template_info['role'], (string) $template_info['type'] );

		$has_targets = ! empty( $template_info['target_pages'] ) && is_array( $template_info['target_pages'] );

		$takeover = $this->maybe_take_over_theme_part( $target_id, $template_info, $options );

		if ( $has_targets ) {

			$this->link_template_part_to_target_pages( $target_id, $template_info );
		}

		$label = 'header' === $template_info['type'] ? esc_html__( 'header', 'migrate-off-elementor' ) : esc_html__( 'footer', 'migrate-off-elementor' );
		$title = get_the_title( $post );
		/* translators: 1: template type (header or footer), 2: template title */
		$message = sprintf( esc_html__( 'Converted %1$s “%2$s”.', 'migrate-off-elementor' ), $label, $title );

		$edit_link = get_edit_post_link( $target_id, '' );
		if ( ! $edit_link ) {
			$edit_link = admin_url( 'post.php?post=' . $target_id . '&action=edit' );
		}

		$result['status']   = 'success';
		$result['message']  = trim( $message . ' ' . $takeover['note'] );
		$result['warning']  = $takeover['warning'];
		$result['target']   = $target_id;
		$result['view_url'] = (string) $edit_link;

		return $result;
	}

	/**
	 * Create or update a template part post for the converted template.
	 */
	private function save_template_part( array $template_info, WP_Post $source_post, string $content, int $existing_target ): int {
		// wp_template_part maps its capabilities onto edit_theme_options; a
		// caller without it does not get to write one, by any route.
		if ( ! self::current_user_can_manage_template_parts() ) {
			return 0;
		}

		$slug = sanitize_title( sprintf( 'converted-%s-%d', $template_info['type'], $source_post->ID ) );

		/* translators: 1: template type (Header or Footer), 2: template title */
		$title_format = esc_html__( 'Converted %1$s: %2$s', 'migrate-off-elementor' );
		$label        = 'header' === $template_info['type'] ? esc_html__( 'Header', 'migrate-off-elementor' ) : esc_html__( 'Footer', 'migrate-off-elementor' );
		$post_title   = sprintf( $title_format, $label, get_the_title( $source_post ) );

		$postarr = array(
			'post_title'   => $post_title,
			'post_name'    => $slug,
			'post_content' => wp_slash( $content ),
			'post_status'  => 'publish',
			'post_type'    => 'wp_template_part',
			'post_author'  => (int) $source_post->post_author,
		);

		if ( $existing_target ) {
			// An existing part keeps its slug: renaming it would silently undo, or redo, a site-wide header or footer.
			unset( $postarr['post_name'] );
			$postarr['ID'] = $existing_target;
			$saved         = wp_update_post( $postarr, true );
		} else {
			$saved = wp_insert_post( $postarr, true );
		}

		if ( is_wp_error( $saved ) || ! $saved ) {
			return 0;
		}

		$target_id = (int) $saved;

		$theme = get_stylesheet();
		if ( $theme ) {
			wp_set_post_terms( $target_id, array( $theme ), 'wp_theme', false );
		}

		wp_set_post_terms( $target_id, array( $template_info['type'] ), 'wp_template_part_area', false );

		return $target_id;
	}

	/**
	 * Persist meta for a converted template part.
	 */
	private function store_template_part_meta( int $target_id, array $template_info ): void {
		update_post_meta( $target_id, '_blockshift_source_id', (int) $template_info['id'] );
		update_post_meta( $target_id, '_blockshift_source_type', (string) $template_info['source'] );
		update_post_meta( $target_id, '_blockshift_template_kind', (string) $template_info['type'] );
	}

	/**
	 * Update the role meta for a converted template part.
	 */
	private function update_template_part_role( int $target_id, string $role, string $type ): void {
		if ( ! $target_id ) {
			return;
		}

		if ( self::TEMPLATE_ROLE_DEFAULT_HEADER === $role || self::TEMPLATE_ROLE_DEFAULT_FOOTER === $role ) {
			$this->clear_existing_template_role( $target_id, $role, $type );
		}

		update_post_meta( $target_id, '_blockshift_template_role', $role );
	}

	/**
	 * Make a converted template part the block theme's own header or footer.
	 *
	 * A block theme shows the part whose slug is `header` or `footer`. A part the
	 * user customised already holds that slug, so it is renamed aside - never
	 * deleted - before the converted part takes the slug.
	 *
	 * @param int    $target_id Converted template part ID.
	 * @param string $area      Either header or footer.
	 *
	 * @return array{set_aside: array<int, string>, unconfirmed: bool}|WP_Error Slugs the previous parts were moved to and
	 *                                                                       whether no theme template was found using the slug, or why the takeover did not happen.
	 */
	private function take_over_theme_part( int $target_id, string $area ) {
		$label = 'header' === $area ? __( 'header', 'migrate-off-elementor' ) : __( 'footer', 'migrate-off-elementor' );

		if ( ! self::current_user_can_manage_template_parts() ) {
			/* translators: %s: header or footer. */
			return new WP_Error( 'blockshift_takeover_capability', sprintf( __( 'The converted %s was saved as a template part but did not replace the theme\'s own, because your account may not edit theme options.', 'migrate-off-elementor' ), $label ) );
		}

		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			/* translators: %s: header or footer. */
			return new WP_Error( 'blockshift_takeover_classic_theme', sprintf( __( 'The converted %s was saved as a template part but did not replace the theme\'s own, because the active theme is not a block theme.', 'migrate-off-elementor' ), $label ) );
		}

		$post = get_post( $target_id );
		if ( ! $post instanceof WP_Post || 'wp_template_part' !== $post->post_type ) {
			/* translators: %s: header or footer. */
			return new WP_Error( 'blockshift_takeover_missing_part', sprintf( __( 'The converted %s template part could not be found, so the theme\'s own was left in place.', 'migrate-off-elementor' ), $label ) );
		}

		$theme = get_stylesheet();
		wp_set_post_terms( $target_id, array( $theme ), 'wp_theme', false );
		wp_set_post_terms( $target_id, array( $area ), 'wp_template_part_area', false );

		$holders = get_posts(
			array(
				'post_type'      => 'wp_template_part',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => -1,
				'name'           => $area,
				'post__not_in'   => array( $target_id ),
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'tax_query'      => array(
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'slug',
						'terms'    => array( $theme ),
					),
				),
			)
		);

		$set_aside = array();
		foreach ( $holders as $holder_id ) {
			$holder_id = (int) $holder_id;
			$new_slug  = $area . '-replaced-' . $holder_id;
			$renamed   = wp_update_post(
				array(
					'ID'        => $holder_id,
					'post_name' => $new_slug,
				),
				true
			);

			if ( is_wp_error( $renamed ) ) {
				/* translators: 1: header or footer, 2: error message. */
				return new WP_Error( 'blockshift_takeover_rename_failed', sprintf( __( 'The converted %1$s did not replace the theme\'s own, because the existing customised part could not be set aside: %2$s', 'migrate-off-elementor' ), $label, $renamed->get_error_message() ) );
			}

			update_post_meta( $holder_id, '_blockshift_template_role', self::TEMPLATE_ROLE_EXTRA );
			update_post_meta( $holder_id, '_blockshift_replaced_slug', $area );
			update_post_meta( $holder_id, '_blockshift_replaced_by', $target_id );
			$set_aside[] = (string) get_post_field( 'post_name', $holder_id );
		}

		wp_update_post(
			array(
				'ID'        => $target_id,
				'post_name' => $area,
			)
		);
		clean_post_cache( $target_id );

		$slug = (string) get_post_field( 'post_name', $target_id );
		if ( $slug !== $area ) {
			/* translators: 1: header or footer, 2: slug the theme uses, 3: slug the part was given. */
			return new WP_Error( 'blockshift_takeover_slug_taken', sprintf( __( 'The converted %1$s did not replace the theme\'s own: the slug "%2$s" is still taken, so the part was saved as "%3$s". Rename or remove the other "%2$s" template part in the Site Editor, then run the conversion again.', 'migrate-off-elementor' ), $label, $area, $slug ) );
		}

		return array(
			'set_aside'   => $set_aside,
			'unconfirmed' => ! $this->theme_templates_use_part( $area ),
		);
	}

	/**
	 * Whether any template of the active theme includes a template part with the given slug.
	 *
	 * @param string $slug Template part slug.
	 *
	 * @return bool
	 */
	private function theme_templates_use_part( string $slug ): bool {
		if ( ! function_exists( 'get_block_templates' ) ) {
			return false;
		}

		$pattern = '/<!--\s*wp:template-part\s+\{[^>]*"slug"\s*:\s*"' . preg_quote( $slug, '/' ) . '"/';
		foreach ( get_block_templates( array(), 'wp_template' ) as $template ) {
			if ( 1 === preg_match( $pattern, (string) $template->content ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Take over the theme's header or footer when the run asked for it and the part is the default one.
	 *
	 * @param int   $target_id     Converted template part ID.
	 * @param array $template_info Template info array.
	 * @param array $options       Job options.
	 *
	 * @return array{note: string, warning: string} A note for the result message and a warning when the takeover did not happen.
	 */
	private function maybe_take_over_theme_part( int $target_id, array $template_info, array $options ): array {
		$outcome = array(
			'note'    => '',
			'warning' => '',
		);

		$type       = 'header' === $template_info['type'] ? 'header' : 'footer';
		$is_default = in_array( $template_info['role'], array( self::TEMPLATE_ROLE_DEFAULT_HEADER, self::TEMPLATE_ROLE_DEFAULT_FOOTER ), true );
		if ( empty( $options['replace_theme_parts'] ) || ! $is_default || $target_id <= 0 ) {
			return $outcome;
		}

		$takeover = $this->take_over_theme_part( $target_id, $type );
		if ( is_wp_error( $takeover ) ) {
			$outcome['warning'] = $takeover->get_error_message();

			return $outcome;
		}

		if ( ! empty( $takeover['set_aside'] ) ) {
			/* translators: %s: comma-separated template part slugs. */
			$outcome['note'] = sprintf( __( 'It now replaces the theme\'s own; the previous template part was kept as "%s".', 'migrate-off-elementor' ), implode( '", "', $takeover['set_aside'] ) );
		} else {
			$outcome['note'] = __( 'It now replaces the theme\'s own.', 'migrate-off-elementor' );
		}

		if ( $takeover['unconfirmed'] ) {
			/* translators: 1: header or footer, 2: template part slug. */
			$outcome['warning'] = sprintf( __( 'The converted %1$s was saved under the slug "%2$s", but no template of the active theme includes a template part with that slug, so it may not be shown. Check the theme\'s templates in the Site Editor.', 'migrate-off-elementor' ), $type, $type );
		}

		return $outcome;
	}

	/**
	 * Link a template part to specific converted pages via page templates.
	 *
	 * @param int   $target_id Template part post ID.
	 * @param array $template_info Template info array.
	 */
	private function link_template_part_to_target_pages( int $target_id, array $template_info ): void {
		if ( ! $target_id || empty( $template_info['target_pages'] ) || ! is_array( $template_info['target_pages'] ) ) {
			return;
		}

		$linked_pages = array();

		foreach ( $template_info['target_pages'] as $source_page_id ) {
			$source_page_id = absint( $source_page_id );
			if ( ! $source_page_id ) {
				continue;
			}

			$converted_page_id = $this->get_existing_target_id( $source_page_id );
			if ( ! $converted_page_id ) {
				continue;
			}

			$template_id = $this->ensure_page_template_for_page( $converted_page_id, $template_info, $target_id );

			if ( $template_id ) {
				$linked_pages[] = $converted_page_id;
			}
		}

		if ( ! empty( $linked_pages ) ) {
			update_post_meta( $target_id, '_blockshift_linked_pages', array_values( array_unique( $linked_pages ) ) );
		}
	}

	/**
	 * Create or update a page-specific template for a converted page.
	 *
	 * @param int   $converted_page_id Converted Gutenberg page ID.
	 * @param array $template_info Template info array.
	 * @param int   $target_id Template part ID to link.
	 */
	private function ensure_page_template_for_page( int $converted_page_id, array $template_info, int $target_id ): int {
		$theme = get_stylesheet();
		$slug  = sanitize_title( 'page-' . $converted_page_id );

		$existing_id = $this->find_page_template_for_page( $slug, $theme );

		$header_part_id = $existing_id ? (int) get_post_meta( $existing_id, '_blockshift_header_part', true ) : 0;
		$footer_part_id = $existing_id ? (int) get_post_meta( $existing_id, '_blockshift_footer_part', true ) : 0;

		if ( 'header' === $template_info['type'] ) {
			$header_part_id = $target_id;
		} elseif ( 'footer' === $template_info['type'] ) {
			$footer_part_id = $target_id;
		}

		$header_slug = $header_part_id ? (string) get_post_field( 'post_name', $header_part_id ) : '';
		$footer_slug = $footer_part_id ? (string) get_post_field( 'post_name', $footer_part_id ) : '';

		$content = $this->build_page_template_content( $header_slug, $footer_slug );

		/* translators: %s: page title the template was created for */
		$title_format = esc_html__( 'Page Template: %s', 'migrate-off-elementor' );
		$post_title   = sprintf( $title_format, get_the_title( $converted_page_id ) );

		$postarr = array(
			'post_title'   => $post_title,
			'post_name'    => $slug,
			'post_content' => wp_slash( $content ),
			'post_status'  => 'publish',
			'post_type'    => 'wp_template',
			'post_author'  => (int) get_post_field( 'post_author', $converted_page_id ),
		);

		if ( $existing_id ) {
			$postarr['ID'] = $existing_id;
			$saved         = wp_update_post( $postarr, true );
		} else {
			$saved = wp_insert_post( $postarr, true );
		}

		if ( is_wp_error( $saved ) || ! $saved ) {
			return 0;
		}

		$template_id = (int) $saved;

		if ( $theme ) {
			wp_set_post_terms( $template_id, array( $theme ), 'wp_theme', false );
		}

		update_post_meta( $template_id, '_blockshift_header_part', $header_part_id );
		update_post_meta( $template_id, '_blockshift_footer_part', $footer_part_id );
		update_post_meta( $template_id, '_blockshift_page_id', $converted_page_id );

		update_post_meta( $converted_page_id, '_wp_page_template', $slug );

		return $template_id;
	}

	/**
	 * Find an existing page-specific template for a page and theme.
	 *
	 * @param string $slug Template slug.
	 * @param string $theme Current theme slug.
	 */
	private function find_page_template_for_page( string $slug, string $theme ): int {
		$query_args = array(
			'post_type'      => 'wp_template',
			'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'name'           => $slug,
		);

		if ( $theme ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			$query_args['tax_query'] = array(
				array(
					'taxonomy' => 'wp_theme',
					'field'    => 'slug',
					'terms'    => array( $theme ),
				),
			);
		}

		$query = new WP_Query( $query_args );
		$found = $query->have_posts() ? (int) $query->posts[0] : 0;

		wp_reset_postdata();

		return $found;
	}

	/**
	 * Build block content for a page template with optional header/footer parts.
	 *
	 * @param string $header_slug Header template part slug.
	 * @param string $footer_slug Footer template part slug.
	 */
	private function build_page_template_content( string $header_slug, string $footer_slug ): string {
		$theme  = get_stylesheet();
		$blocks = array();

		if ( '' !== $header_slug ) {
			$blocks[] = sprintf(
				'<!-- wp:template-part {"slug":"%1$s","theme":"%2$s","tagName":"header"} /-->',
				$header_slug,
				$theme
			);
		}

		$blocks[] = '<!-- wp:post-content /-->';

		if ( '' !== $footer_slug ) {
			$blocks[] = sprintf(
				'<!-- wp:template-part {"slug":"%1$s","theme":"%2$s","tagName":"footer"} /-->',
				$footer_slug,
				$theme
			);
		}

		return implode( "\n", $blocks );
	}

	/**
	 * Ensure only one template part keeps a default role.
	 */
	private function clear_existing_template_role( int $target_id, string $role, string $type ): void {
		$query = new WP_Query(
			array(
				'post_type'      => 'wp_template_part',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => - 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'   => '_blockshift_template_role',
						'value' => $role,
					),
					array(
						'key'   => '_blockshift_template_kind',
						'value' => $type,
					),
				),
			)
		);

		foreach ( $query->posts as $other_id ) {
			$other_id = (int) $other_id;
			if ( $other_id === $target_id ) {
				continue;
			}

			update_post_meta( $other_id, '_blockshift_template_role', self::TEMPLATE_ROLE_EXTRA );
		}

		wp_reset_postdata();
	}

	/**
	 * Locate an existing converted template part for a source template.
	 */
	private function find_existing_template_part( int $source_id, string $source_type ): int {
		$query = new WP_Query(
			array(
				'post_type'      => 'wp_template_part',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'   => '_blockshift_source_id',
						'value' => $source_id,
					),
					array(
						'key'   => '_blockshift_source_type',
						'value' => $source_type,
					),
				),
			)
		);

		$existing = $query->have_posts() ? (int) $query->posts[0] : 0;

		wp_reset_postdata();

		return $existing;
	}

	/**
	 * Store job in a transient.
	 *
	 * @param array $job Job data.
	 */
	private function store_job( array $job ): void {
		set_transient( self::JOB_TRANSIENT_PREFIX . $job['id'], $job, self::JOB_TRANSIENT_TTL );
	}

	/**
	 * Retrieve a stored job.
	 */
	private function get_job( string $job_id ): array {
		$job = get_transient( self::JOB_TRANSIENT_PREFIX . $job_id );
		if ( ! is_array( $job ) ) {
			return array();
		}

		return $job;
	}

	/**
	 * Count the total number of items (pages + templates) in a job.
	 */
	private function count_job_items( array $job ): int {
		return count( $this->get_job_queue( $job ) );
	}

	/**
	 * Flatten the job items into a sequential queue.
	 */
	private function get_job_queue( array $job ): array {
		$queue = array();

		foreach ( $job['pages'] as $page ) {
			$queue[] = array(
				'type' => 'page',
				'data' => $page,
			);
		}

		$templates = $job['templates'] ?? array();
		foreach ( $templates['headers'] ?? array() as $header ) {
			$queue[] = array(
				'type' => 'header',
				'data' => $header,
			);
		}

		foreach ( $templates['footers'] ?? array() as $footer ) {
			$queue[] = array(
				'type' => 'footer',
				'data' => $footer,
			);
		}

		return $queue;
	}

	/**
	 * Format job data for JSON responses.
	 *
	 * @param array $job Job data.
	 */
	private function format_job_for_response( array $job ): array {
		$total     = $this->count_job_items( $job );
		$processed = min( (int) $job['processed'], $total );

		$duration = 0;
		if ( ! empty( $job['started_at'] ) ) {
			$end_time = ! empty( $job['completed_at'] ) ? (int) $job['completed_at'] : time();
			$duration = max( 0, $end_time - (int) $job['started_at'] );
		}

		$results = array_map(
			static function ( array $item ): array {
				$converted_post_id = isset( $item['converted_post_id'] ) ? (int) $item['converted_post_id'] : 0;
				if ( $converted_post_id <= 0 && ! empty( $item['target'] ) ) {
					$converted_post_id = (int) $item['target'];
				}

				return array(
					'id'              => (int) $item['id'],
					'title'           => $item['title'],
					'status'          => $item['status'],
					'message'         => $item['message'],
					'target'          => $item['target'],
					'convertedPostId' => $converted_post_id,
					'duration'        => $item['duration'],
					'viewUrl'         => $item['view_url'],
					'keepMeta'        => ! empty( $item['keep_meta'] ),
					'type'            => isset( $item['type'] ) ? (string) $item['type'] : 'page',
					'role'            => isset( $item['role'] ) ? (string) $item['role'] : '',
					'source'          => isset( $item['source'] ) ? (string) $item['source'] : '',
					'postType'        => isset( $item['post_type'] ) ? (string) $item['post_type'] : '',
					'postTypeLabel'   => isset( $item['post_type_label'] ) ? (string) $item['post_type_label'] : '',
				);
			},
			$job['results']
		);

		$templates = array(
			'headers'  => array_map(
				static function ( array $item ): array {
					return array(
						'id'        => (int) $item['id'],
						'title'     => $item['title'],
						'source'    => $item['source'],
						'type'      => $item['type'],
						'isDefault' => ! empty( $item['is_default'] ),
						'role'      => $item['role'],
					);
				},
				$job['templates']['headers'] ?? array()
			),
			'footers'  => array_map(
				static function ( array $item ): array {
					return array(
						'id'        => (int) $item['id'],
						'title'     => $item['title'],
						'source'    => $item['source'],
						'type'      => $item['type'],
						'isDefault' => ! empty( $item['is_default'] ),
						'role'      => $item['role'],
					);
				},
				$job['templates']['footers'] ?? array()
			),
			'defaults' => array(
				'header' => isset( $job['templates']['default_header'] ) ? (int) $job['templates']['default_header'] : 0,
				'footer' => isset( $job['templates']['default_footer'] ) ? (int) $job['templates']['default_footer'] : 0,
			),
		);

		return array(
			'id'             => $job['id'],
			'status'         => $job['status'],
			'mode'           => $job['mode'],
			'conflictPolicy' => $job['conflict_policy'],
			'skipConverted'  => ! empty( $job['options']['skip_converted'] ),
			'total'          => $total,
			'processed'      => $processed,
			'counts'         => $job['counts'],
			'results'        => $results,
			'templates'      => $templates,
			'createdAt'      => (int) $job['created_at'],
			'startedAt'      => (int) $job['started_at'],
			'completedAt'    => (int) $job['completed_at'],
			'duration'       => $duration,
			'warnings'       => array_values( $job['warnings'] ?? array() ),
		);
	}

	/**
	 * Map status value to a badge slug.
	 */
	private function map_status_to_badge( string $status ): string {
		switch ( $status ) {
			case 'success':
				return 'converted';
			case 'partial':
				return 'partial';
			case 'error':
				return 'error';
			case 'skipped':
				return 'skipped';
			case 'cancelled':
				return 'cancelled';
			default:
				return 'not_converted';
		}
	}

	/**
	 * Retrieve localized strings for the UI.
	 */
	private function get_strings(): array {
		return array(
			/* translators: 1: current step number, 2: total steps, 3: step label */
			'step'                     => __( 'Step %1$s of %2$s — %3$s', 'migrate-off-elementor' ),
			'stepLabelMode'            => __( 'Mode', 'migrate-off-elementor' ),
			'stepLabelTheme'           => __( 'Theme', 'migrate-off-elementor' ),
			'stepLabelSelect'          => __( 'Pages', 'migrate-off-elementor' ),
			'stepLabelTemplates'       => __( 'Header & Footer', 'migrate-off-elementor' ),
			'stepLabelConflicts'       => __( 'Conflicts', 'migrate-off-elementor' ),
			'stepLabelReview'          => __( 'Review', 'migrate-off-elementor' ),
			'stepLabelProgress'        => __( 'Convert', 'migrate-off-elementor' ),
			'introTitle'               => __( 'Before you start', 'migrate-off-elementor' ),
			'introDesc'                => __( 'This wizard can change how your site looks to visitors. Please read this before you continue.', 'migrate-off-elementor' ),
			'introLeadTitle'           => __( 'Test on a staging site first', 'migrate-off-elementor' ),
			'introLeadText'            => __( 'Run the wizard on a staging copy of your site, check the result, and only run it on your live site when you are ready for the final migration. Take a full backup of your files and database before you start.', 'migrate-off-elementor' ),
			'introChangesTitle'        => __( 'What can change on your site', 'migrate-off-elementor' ),
			'introChangeThemeLabel'    => __( 'The active theme.', 'migrate-off-elementor' ),
			'introChangeThemeText'     => __( 'If you pick a different theme in the wizard, it becomes the theme for your whole site as soon as the conversion starts. Every page changes, not only the ones you convert.', 'migrate-off-elementor' ),
			'introChangePartsLabel'    => __( 'Headers and footers.', 'migrate-off-elementor' ),
			'introChangePartsText'     => __( 'Block themes do not show Elementor header and footer templates. Any you do not convert stop showing on every page.', 'migrate-off-elementor' ),
			'introChangeCssLabel'      => __( 'Additional CSS.', 'migrate-off-elementor' ),
			'introChangeCssText'       => __( 'When the theme is switched, the old theme\'s Additional CSS is copied to the new theme.', 'migrate-off-elementor' ),
			'introSafeTitle'           => __( 'What stays as it is', 'migrate-off-elementor' ),
			'introSafePages'           => __( 'Your Elementor pages are never deleted or edited. Converted pages are saved as new pages.', 'migrate-off-elementor' ),
			'introSafeTheme'           => __( 'Choosing "Keep current theme" skips the theme switch and the Additional CSS copy.', 'migrate-off-elementor' ),
			'introSafeStart'           => __( 'Nothing changes until you start the conversion on the last step.', 'migrate-off-elementor' ),
			'introQuestion'            => __( 'Which site are you running the wizard on?', 'migrate-off-elementor' ),
			'introStagingTitle'        => __( 'This is a staging site', 'migrate-off-elementor' ),
			'introRecommended'         => __( 'Recommended', 'migrate-off-elementor' ),
			'introStagingDesc'         => __( 'A copy of my site that visitors do not see.', 'migrate-off-elementor' ),
			'introProductionTitle'     => __( 'This is a production site and I still want to continue with the migration', 'migrate-off-elementor' ),
			'introProductionDesc'      => __( 'Visitors see this site. I understand the wizard can change how the whole site looks.', 'migrate-off-elementor' ),
			'introProductionNote'      => __( 'You are about to run the wizard on a live site. Take a full backup first. If you switch theme, visitors see the change straight away. To leave the theme as it is, choose "Keep current theme" on the theme step.', 'migrate-off-elementor' ),
			'introHint'                => __( 'Choose an option to continue.', 'migrate-off-elementor' ),
			'introStart'               => __( 'Start the wizard', 'migrate-off-elementor' ),
			'modeTitle'                => __( 'Choose Mode', 'migrate-off-elementor' ),
			'modeAutoTitle'            => __( 'Convert all pages automatically', 'migrate-off-elementor' ),
			'modeAutoDesc'             => __( 'Converts all eligible items, skips already converted, uses default settings.', 'migrate-off-elementor' ),
			'modeAutoSubtext'          => __( 'Recommended for first-time runs', 'migrate-off-elementor' ),
			'modeCustomTitle'          => __( 'Choose specific pages', 'migrate-off-elementor' ),
			'modeCustomDesc'           => __( 'Select exact pages and templates — best for testing or staged migration.', 'migrate-off-elementor' ),
			'modeCustomSubtext'        => __( 'For testing or staged migration', 'migrate-off-elementor' ),
			'continue'                 => __( 'Continue', 'migrate-off-elementor' ),
			'back'                     => __( 'Back', 'migrate-off-elementor' ),
			'selectPagesTitle'         => __( 'Select Content', 'migrate-off-elementor' ),
			'selectAll'                => __( 'Select all', 'migrate-off-elementor' ),
			'selectAllAcrossTypes'     => __( 'Select all across all types', 'migrate-off-elementor' ),
			/* translators: 1: number of selected items, 2: total number of items */
			'selectionSummary'         => __( '%1$d selected / %2$d total', 'migrate-off-elementor' ),
			'noPagesFound'             => __( 'No Elementor content found for conversion.', 'migrate-off-elementor' ),
			/* translators: 1: tab label, 2: item count */
			'tabCountLabel'            => __( '%1$s (%2$d)', 'migrate-off-elementor' ),
			'skipConverted'            => __( 'Skip pages that were already converted', 'migrate-off-elementor' ),
			'replaceThemeParts'        => __( 'Replace the theme\'s header and footer with the converted default header and footer', 'migrate-off-elementor' ),
			'replaceThemePartsHelp'    => __( 'Site-wide change on a block theme: the converted header and footer marked as default are shown on every page and post of the site instead of the theme\'s own, whether or not that page was converted. Leave this off to only save them as template parts, which you can place yourself in the Site Editor.', 'migrate-off-elementor' ),
			/* translators: %d: number of pages converted by an older version of the plugin. */
			'reconvertOutdated'        => __( 'Convert again the %d pages converted by an older version of the plugin', 'migrate-off-elementor' ),
			'reconvertOutdatedHelp'    => __( 'Their converted copies were written with older block markup and can show "This block contains unexpected or invalid content" in the editor. Converting again replaces the content of each copy, including any edits made to it since.', 'migrate-off-elementor' ),
			'outdatedBadge'            => __( 'Older version', 'migrate-off-elementor' ),
			'selectAllEligible'        => __( 'Select all eligible', 'migrate-off-elementor' ),
			'clearSelection'           => __( 'Clear selection', 'migrate-off-elementor' ),
			/* translators: %1$d: number of selected items */
			'selectionChip'            => __( '%1$d selected', 'migrate-off-elementor' ),
			'filterAll'                => __( 'All', 'migrate-off-elementor' ),
			'filterEligible'           => __( 'Eligible', 'migrate-off-elementor' ),
			'filterConverted'          => __( 'Converted', 'migrate-off-elementor' ),
			'filterFailed'             => __( 'Failed', 'migrate-off-elementor' ),
			'filterUnconverted'        => __( 'Unconverted', 'migrate-off-elementor' ),
			'searchPlaceholder'        => __( 'Search by title…', 'migrate-off-elementor' ),
			'statusReady'              => __( 'Ready', 'migrate-off-elementor' ),
			'statusAlreadyConverted'   => __( 'Already converted', 'migrate-off-elementor' ),
			'statusFailedLastRun'      => __( 'Failed last run', 'migrate-off-elementor' ),
			'conflictsTitle'           => __( 'Resolve Conflicts', 'migrate-off-elementor' ),
			/* translators: %1$d: number of conflicting pages */
			'conflictDetected'         => __( '%1$d selected pages already have a converted version.', 'migrate-off-elementor' ),
			'conflictOverwrite'        => __( 'Update existing pages in place (overwrite)', 'migrate-off-elementor' ),
			'conflictSkip'             => __( 'Skip those pages', 'migrate-off-elementor' ),
			'conflictDuplicate'        => __( 'Create duplicates with “(Gutenberg)” suffix', 'migrate-off-elementor' ),
			'themeStepTitle'           => __( 'Theme compatibility', 'migrate-off-elementor' ),
			'themeStepDesc'            => __( 'Converted pages work with your current theme, so switching is optional. A new theme changes the design of every page, post and archive on your site, not only the pages you convert.', 'migrate-off-elementor' ),
			'themeCompatibilityNote'   => __( 'Some themes may require a newer WordPress version.', 'migrate-off-elementor' ),
			'themeCurrentGood'         => __( 'Your current theme already supports Gutenberg and block templates.', 'migrate-off-elementor' ),
			'themeSelectPrompt'        => __( 'Select a block theme for best compatibility.', 'migrate-off-elementor' ),
			'themeKeepCurrent'         => __( 'Keep current theme', 'migrate-off-elementor' ),
			'themeSuggestedCore'       => __( 'Suggested core block themes', 'migrate-off-elementor' ),
			'themeInstalledList'       => __( 'Installed block themes', 'migrate-off-elementor' ),
			'themeNoInstalled'         => __( 'No compatible block themes are installed.', 'migrate-off-elementor' ),
			/* translators: %s: selected theme name */
			'themeSelectedSummary'     => __( 'Selected: %s', 'migrate-off-elementor' ),
			/* translators: %s: current active theme name */
			'themeUsingCurrentSummary' => __( 'Using current theme: %s', 'migrate-off-elementor' ),
			'themeStatusInstalled'     => __( 'Installed', 'migrate-off-elementor' ),
			'themeStatusNotInstalled'  => __( 'Not installed', 'migrate-off-elementor' ),
			'themeBlockLabel'          => __( 'Block theme', 'migrate-off-elementor' ),
			'themeClassicLabel'        => __( 'Classic theme', 'migrate-off-elementor' ),
			'themeSelected'            => __( 'Selected', 'migrate-off-elementor' ),
			'themeActionUseTheme'      => __( 'Use this theme', 'migrate-off-elementor' ),
			'themeActionInstall'       => __( 'Install', 'migrate-off-elementor' ),
			'themeActionActive'        => __( 'Active', 'migrate-off-elementor' ),
			'copyAdditionalCss'        => __( 'Copy Additional CSS from the current theme', 'migrate-off-elementor' ),
			'themeSwitchError'         => __( 'Unable to switch themes. Please try again or choose a different theme.', 'migrate-off-elementor' ),
			'themeActiveLabel'         => __( 'Active', 'migrate-off-elementor' ),
			'themeWarningInline'       => __( 'Theme step failed — conversion continued using current theme. Update WordPress to use this theme.', 'migrate-off-elementor' ),
			'reviewTitle'              => __( 'Review & Confirm', 'migrate-off-elementor' ),
			/* translators: 1: total selected pages, 2: pages to convert, 3: pages to skip */
			'reviewSummary'            => __( '%1$d pages selected — %2$d will be converted, %3$d skipped.', 'migrate-off-elementor' ),
			'startConversion'          => __( 'Start Conversion', 'migrate-off-elementor' ),
			'backgroundInfo'           => __( 'Keep this tab open until the conversion finishes. The conversion only runs while this page is open.', 'migrate-off-elementor' ),
			'progressTitle'            => __( 'Progress & Results', 'migrate-off-elementor' ),
			'converted'                => __( 'Converted', 'migrate-off-elementor' ),
			'skipped'                  => __( 'Skipped', 'migrate-off-elementor' ),
			'errors'                   => __( 'Errors', 'migrate-off-elementor' ),
			'duration'                 => __( 'Duration', 'migrate-off-elementor' ),
			'viewConverted'            => __( 'View', 'migrate-off-elementor' ),
			'viewConvertedTooltip'     => __( 'View converted page', 'migrate-off-elementor' ),
			'retryTooltip'             => __( 'Retry this conversion', 'migrate-off-elementor' ),
			'retry'                    => __( 'Retry', 'migrate-off-elementor' ),
			'skip'                     => __( 'Skip', 'migrate-off-elementor' ),
			'viewPages'                => __( 'View converted pages', 'migrate-off-elementor' ),
			'startNew'                 => __( 'Start new conversion', 'migrate-off-elementor' ),
			'editSection'              => __( 'Edit', 'migrate-off-elementor' ),
			'reviewDesc'               => __( 'Double-check the plan below before starting. You can edit any section from here.', 'migrate-off-elementor' ),
			'reviewStatPages'          => __( 'Pages to convert', 'migrate-off-elementor' ),
			'reviewStatHeaders'        => __( 'Headers', 'migrate-off-elementor' ),
			'reviewStatFooters'        => __( 'Footers', 'migrate-off-elementor' ),
			'reviewStatSkipped'        => __( 'To skip', 'migrate-off-elementor' ),
			'reviewSectionScope'       => __( 'Scope', 'migrate-off-elementor' ),
			'reviewSectionTheme'       => __( 'Theme', 'migrate-off-elementor' ),
			'reviewSectionTemplates'   => __( 'Templates', 'migrate-off-elementor' ),
			'reviewSectionConflicts'   => __( 'Conflicts', 'migrate-off-elementor' ),
			'safetyNote'               => __( 'Recommended to run on a staging environment if your site is live. Keep this tab open until the conversion finishes.', 'migrate-off-elementor' ),
			'resultsNeedsAttention'    => __( 'Needs attention', 'migrate-off-elementor' ),
			'resultsCompleted'         => __( 'Completed successfully', 'migrate-off-elementor' ),
			'errorNoOutput'            => __( 'No Gutenberg output was generated. The source may contain unsupported widgets or empty content.', 'migrate-off-elementor' ),
			/* translators: %s: name of the theme the site will switch to */
			'themeChangeWarning'       => __( 'Switching themes is a site-wide change: %s becomes the active theme for every page and post on your site as soon as the conversion starts, before any page is converted. Test on a staging site first when possible. Elementor also clears its cached CSS for every page when the theme changes.', 'migrate-off-elementor' ),
			/* translators: %d: number of Elementor header and footer templates found */
			'themePartsWarning'        => __( 'Your site uses %d Elementor header and footer templates. Block themes do not display them, so any you do not convert will stop showing on every page of your site, including pages you do not convert.', 'migrate-off-elementor' ),
			/* translators: %s: name of the theme the site will switch to */
			'partsNoneThemeWarning'    => __( 'No headers or footers are selected, but this run switches the whole site to %s. Your Elementor headers and footers will disappear from every page and post, and the new theme\'s own header and footer will be shown instead. Select them to convert them, or go back and keep your current theme.', 'migrate-off-elementor' ),
			/* translators: %s: name of the theme the site will switch to */
			'partsNoHeaderWarning'     => __( 'No headers are selected, but this run switches the whole site to %s. Your Elementor headers will disappear from every page and post.', 'migrate-off-elementor' ),
			/* translators: %s: name of the theme the site will switch to */
			'partsNoFooterWarning'     => __( 'No footers are selected, but this run switches the whole site to %s. Your Elementor footers will disappear from every page and post.', 'migrate-off-elementor' ),
			/* translators: 1: current theme name, 2: name of the theme the site will switch to */
			'reviewThemeSwitchNotice'  => __( 'Site-wide change: starting this conversion switches the active theme from %1$s to %2$s for your entire site, before any page is converted. Cancelling the conversion does not switch it back. To undo it, activate %1$s again under Appearance > Themes.', 'migrate-off-elementor' ),
			/* translators: %s: name of the theme the site will switch to */
			'reviewThemeSwitchingTo'   => __( 'Switching the whole site to: %s', 'migrate-off-elementor' ),
			'statusConverted'          => __( 'Converted', 'migrate-off-elementor' ),
			'statusNotConverted'       => __( 'Not converted', 'migrate-off-elementor' ),
			'statusPartial'            => __( 'Partial', 'migrate-off-elementor' ),
			'statusError'              => __( 'Error', 'migrate-off-elementor' ),
			'statusSkipped'            => __( 'Skipped', 'migrate-off-elementor' ),
			'statusUnknown'            => __( 'Unknown', 'migrate-off-elementor' ),
			'tableTitle'               => __( 'Title', 'migrate-off-elementor' ),
			'tableStatus'              => __( 'Status', 'migrate-off-elementor' ),
			'tableConversionStatus'    => __( 'Conversion status', 'migrate-off-elementor' ),
			'tableLastConverted'       => __( 'Last converted', 'migrate-off-elementor' ),
			'tableCompatibility'       => __( 'Compatibility', 'migrate-off-elementor' ),
			'compatShowDetails'        => __( 'Show compatibility details', 'migrate-off-elementor' ),
			'compatPopoverTitle'       => __( 'Compatibility Notes', 'migrate-off-elementor' ),
			'warnTitleUnsupported'     => __( 'Unsupported Widgets', 'migrate-off-elementor' ),
			'warnDescUnsupported'      => __( 'These widgets will become placeholder blocks after conversion.', 'migrate-off-elementor' ),
			'warnTitleDynamic'         => __( 'Dynamic Content', 'migrate-off-elementor' ),
			'warnDescDynamic'          => __( 'This page uses Elementor dynamic tags. Connections to external data will be lost — manual reconnection in Gutenberg is needed.', 'migrate-off-elementor' ),
			'warnTitleAnimation'       => __( 'Animations', 'migrate-off-elementor' ),
			'warnDescAnimation'        => __( 'Entrance animations will not carry over to Gutenberg and must be re-applied manually.', 'migrate-off-elementor' ),
			/* translators: 1: count of unsupported widgets, 2: comma-separated widget names */
			'warnUnsupportedWidgets'   => __( '%1$d unsupported widget(s): %2$s', 'migrate-off-elementor' ),
			'warnDynamicContent'       => __( 'Has dynamic content — links to data may be lost', 'migrate-off-elementor' ),
			'warnAnimations'           => __( 'Has animations — will not be converted', 'migrate-off-elementor' ),
			'tableActions'             => __( 'Actions', 'migrate-off-elementor' ),
			/* translators: %s: elapsed time for the conversion job */
			'jobCompleted'             => __( 'Conversion completed successfully in %s.', 'migrate-off-elementor' ),
			/* translators: %s: elapsed time for the conversion job */
			'jobCompletedWithErrors'   => __( 'Conversion finished with issues in %s.', 'migrate-off-elementor' ),
			'jobRunning'               => __( 'Conversion in progress…', 'migrate-off-elementor' ),
			'resumeJob'                => __( 'Resuming an active conversion job.', 'migrate-off-elementor' ),
			'processing'               => __( 'Processing…', 'migrate-off-elementor' ),
			'noSelectionError'         => __( 'Select at least one page or template before continuing.', 'migrate-off-elementor' ),
			'retryFailed'              => __( 'Unable to retry conversion. Please try again.', 'migrate-off-elementor' ),
			'headerFooterStepTitle'    => __( 'Header & Footer Templates', 'migrate-off-elementor' ),
			'headersLabel'             => __( 'Headers', 'migrate-off-elementor' ),
			'footersLabel'             => __( 'Footers', 'migrate-off-elementor' ),
			'defaultHeaderLabel'       => __( 'Default header after conversion', 'migrate-off-elementor' ),
			'defaultFooterLabel'       => __( 'Default footer after conversion', 'migrate-off-elementor' ),
			/* translators: 1: number of selected headers, 2: number of selected footers */
			'headerFooterSummary'      => __( '%1$d headers and %2$d footers selected for conversion.', 'migrate-off-elementor' ),
			/* translators: 1: name of default header template, 2: name of default footer template */
			'headerFooterDefaults'     => __( 'Default header: %1$s — Default footer: %2$s', 'migrate-off-elementor' ),
			'cancel'                   => __( 'Cancel', 'migrate-off-elementor' ),
			'jobCancelled'             => __( 'Conversion was cancelled.', 'migrate-off-elementor' ),

			// Feedback feature strings
			'feedbackButtonRun'        => __( 'Send Feedback', 'migrate-off-elementor' ),
			'feedbackButtonItem'       => __( 'Feedback', 'migrate-off-elementor' ),
			/* translators: %d: number of selected items to send feedback for */
			'feedbackButtonSelected'   => __( 'Send Feedback for Selected (%d)', 'migrate-off-elementor' ),
			'feedbackModalTitle'       => __( 'How did the conversion go?', 'migrate-off-elementor' ),
			'feedbackItemTitle'        => __( 'How did this page convert?', 'migrate-off-elementor' ),
			'feedbackIssueLabel'       => __( 'Issue type', 'migrate-off-elementor' ),
			'feedbackIssueDetailLabel' => __( 'Describe the issue', 'migrate-off-elementor' ),
			'feedbackNoteLabel'        => __( 'Any additional notes?', 'migrate-off-elementor' ),
			'feedbackConsentLabel'     => __( 'I consent to sending this conversion report to the plugin developer for quality improvement. It includes my site domain and a hashed site URL, the plugin, WordPress and PHP versions, the active theme and locale, my browser and screen details, the conversion run data, my rating and notes, and the original Elementor data and converted content of each page I select. Page content is sent as-is, is not anonymised, and may contain personal data.', 'migrate-off-elementor' ),
			'feedbackSubmit'           => __( 'Send Feedback', 'migrate-off-elementor' ),
			'feedbackCancel'           => __( 'Cancel', 'migrate-off-elementor' ),
			'feedbackSending'          => __( 'Sending…', 'migrate-off-elementor' ),
			/* translators: %s: feedback submission ID */
			'feedbackSuccess'          => __( 'Thank you! Feedback submitted (ID: %s).', 'migrate-off-elementor' ),
			/* translators: %s: error message */
			'feedbackError'            => __( 'Could not send feedback: %s', 'migrate-off-elementor' ),
			'feedbackNoIssue'          => __( 'No issue', 'migrate-off-elementor' ),
			'feedbackIssueLayout'      => __( 'Layout issue', 'migrate-off-elementor' ),
			'feedbackIssueMissing'     => __( 'Missing content', 'migrate-off-elementor' ),
			'feedbackIssueWidget'      => __( 'Unsupported widget', 'migrate-off-elementor' ),
			'feedbackIssueCss'         => __( 'CSS/styling', 'migrate-off-elementor' ),
			'feedbackIssueOther'       => __( 'Other', 'migrate-off-elementor' ),
		);
	}

	/**
	 * Retrieve active job info for current user if any.
	 */
	private function get_active_job_for_user(): array {
		$job_id = get_user_meta( get_current_user_id(), '_blockshift_job', true );
		if ( empty( $job_id ) ) {
			return array();
		}

		$job = $this->get_job( (string) $job_id );
		if ( empty( $job ) ) {
			delete_user_meta( get_current_user_id(), '_blockshift_job' );

			return array();
		}

		return $this->format_job_for_response( $job );
	}

	/**
	 * Delete a stored job.
	 *
	 * @param string $job_id Job ID.
	 */
	private function delete_job( string $job_id ): void {
		delete_transient( self::JOB_TRANSIENT_PREFIX . $job_id );
	}

	/**
	 * Cancel an existing conversion job via AJAX.
	 */
	public function ajax_cancel_job(): void {
		$this->verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in verify_ajax_request()
		$job_id = isset( $_POST['jobId'] ) ? sanitize_text_field( wp_unslash( $_POST['jobId'] ) ) : '';

		if ( '' === $job_id ) {
			$job_id = (string) get_user_meta( get_current_user_id(), '_blockshift_job', true );
		}

		if ( '' === $job_id ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'No active conversion job to cancel.', 'migrate-off-elementor' ),
				)
			);
		}

		$job = $this->get_job( $job_id );
		if ( empty( $job ) || get_current_user_id() !== (int) $job['user_id'] ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Conversion job could not be found.', 'migrate-off-elementor' ),
				)
			);
		}

		$job['status']       = 'cancelled';
		$job['completed_at'] = time();

		$this->store_job( $job );
		delete_user_meta( get_current_user_id(), '_blockshift_job' );
		$this->delete_job( $job_id );

		wp_send_json_success(
			array(
				'job' => $this->format_job_for_response( $job ),
			)
		);
	}

	/**
	 * Store conversion result meta for a normal page.
	 *
	 * @param int   $source_id Source Elementor page ID.
	 * @param array $result_entry Result entry from the job.
	 */
	private function store_page_conversion_result( int $source_id, array $result_entry ): void {
		$time              = gmdate( 'Y-m-d H:i:s' );
		$converted_post_id = isset( $result_entry['converted_post_id'] ) ? (int) $result_entry['converted_post_id'] : (int) $result_entry['target'];
		$widget_log        = is_array( $result_entry['widget_log'] ?? null ) ? $result_entry['widget_log'] : null;

		$data = array(
			'status'              => $result_entry['status'],
			'message'             => $result_entry['message'],
			'target'              => $result_entry['target'],
			'converted_post_id'   => $converted_post_id,
			'time'                => $time,
			'stats'               => $widget_log['stats'] ?? null,
			'unsupported_by_type' => $widget_log['unsupported_by_type'] ?? array(),
			'warnings'            => $widget_log['warnings'] ?? array(),
		);

		// Store on the original Elementor page.
		update_post_meta( $source_id, '_blockshift_last_result', $data );

		// Store also on the converted page (if any).
		if ( $converted_post_id > 0 ) {
			update_post_meta( $converted_post_id, '_blockshift_last_result', $data );
		}

		// Mark as "converted" only when success.
		if ( 'success' === $result_entry['status'] ) {
			update_post_meta( $source_id, '_blockshift_last_converted', $time );
			update_post_meta( $source_id, self::MARKUP_VERSION_META, self::MARKUP_VERSION );

			if ( $converted_post_id > 0 ) {
				update_post_meta( $converted_post_id, '_blockshift_last_converted', $time );
				update_post_meta( $converted_post_id, self::MARKUP_VERSION_META, self::MARKUP_VERSION );
			}
		}

		// Append to the global conversion log for the UI.
		Conversion_Log_Admin::append_entry(
			array(
				'time'                => $time,
				'post_id'             => $source_id,
				'post_title'          => $result_entry['title'] ?? get_the_title( $source_id ),
				'item_type'           => $result_entry['type'] ?? 'page',
				'status'              => $result_entry['status'],
				'message'             => $result_entry['message'],
				'target_id'           => (int) $result_entry['target'],
				'duration'            => (float) ( $result_entry['duration'] ?? 0 ),
				'stats'               => $widget_log['stats'] ?? null,
				'unsupported_by_type' => $widget_log['unsupported_by_type'] ?? array(),
				'warnings'            => $widget_log['warnings'] ?? array(),
			)
		);
	}

	/**
	 * Determine the final target template slug for a converted page.
	 *
	 * @param int  $source_id Source Elementor page ID.
	 * @param bool $is_full_width_source Whether source page should be treated as full-width.
	 */
	private function determine_target_template_slug( int $source_id, bool $is_full_width_source ): string {
		if ( ! $is_full_width_source ) {
			return 'default';
		}

		return Gutenberg::FULL_WIDTH_PAGE_TEMPLATE_SLUG;
	}


	/**
	 * Verify block template is available for page post type.
	 *
	 * @param string $template_id Full template ID.
	 */
	private function is_block_template_available_for_page( string $template_id ): bool {
		if ( '' === $template_id ) {
			return false;
		}

		if ( function_exists( 'get_block_template' ) ) {
			$template = get_block_template( $template_id, 'wp_template' );

			return $template instanceof \WP_Block_Template;
		}

		if ( function_exists( 'get_block_templates' ) ) {
			$slug = $template_id;
			if ( false !== strpos( $template_id, '//' ) ) {
				$parts = explode( '//', $template_id, 2 );
				$slug  = $parts[1];
			}

			$templates = get_block_templates(
				array(
					'slug__in'  => array( $slug ),
					'post_type' => 'page',
				),
				'wp_template'
			);

			if ( is_array( $templates ) ) {
				foreach ( $templates as $template ) {
					if ( isset( $template->id ) && $template_id === (string) $template->id ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Apply page template metadata to the converted target page only.
	 *
	 * @param int    $target_id Target Gutenberg page ID.
	 * @param string $template_slug Template slug or template ID.
	 */
	private function apply_target_page_template( int $target_id, string $template_slug ): void {
		if ( $target_id <= 0 ) {
			return;
		}

		if ( '' === $template_slug || 'default' === $template_slug ) {
			update_post_meta( $target_id, '_wp_page_template', 'default' );
		} elseif ( Gutenberg::FULL_WIDTH_PAGE_TEMPLATE_SLUG === $template_slug ) {
			// Picks the PHP template or a block one, depending on the active theme.
			Admin_Settings::assign_full_width_template( $target_id );
		} else {
			update_post_meta( $target_id, '_wp_page_template', $template_slug );
		}

		delete_post_meta( $target_id, 'wp_template' );
		clean_post_cache( $target_id );

		$resolved = (string) get_post_meta( $target_id, '_wp_page_template', true );
		if ( '' === $resolved ) {
			update_post_meta( $target_id, '_wp_page_template', 'default' );
			clean_post_cache( $target_id );
		}
	}

	/**
	 * Detect whether a source Elementor page should be treated as full-width.
	 *
	 * @param int    $source_id Source page ID.
	 * @param mixed  $decoded Elementor JSON decoded payload.
	 * @param string $json_data Raw Elementor JSON string.
	 */
	private function is_full_width_source_page( int $source_id, $decoded, string $json_data ): bool {
		// A page that switched the theme's own title and container off renders as a
		// bare canvas just as an Elementor full-width template does. A classic theme
		// reads that from the copied layout meta, so only a block theme needs this.
		if ( ! Admin_Settings::theme_reads_page_layout_meta() && Admin_Settings::source_hides_theme_page_chrome( $source_id ) ) {
			return true;
		}

		$template_slug = (string) get_page_template_slug( $source_id );
		if ( in_array( $template_slug, array( 'elementor_canvas', 'elementor_full_width', 'elementor_header_footer' ), true ) ) {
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

		$haystack = $json_data;
		if ( is_array( $decoded ) ) {
			$reencoded = wp_json_encode( $decoded );
			if ( is_string( $reencoded ) && '' !== $reencoded ) {
				$haystack = $reencoded;
			}
		}

		$indicators = array(
			'stretch_section',
			'"content_width":"full_width"',
			'100vw',
			'calc(50% - 50vw)',
			'margin-left:-',
		);

		foreach ( $indicators as $indicator ) {
			if ( false !== stripos( $haystack, $indicator ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Store conversion result meta for a header/footer template.
	 *
	 * @param int   $template_id Source Elementor template ID.
	 * @param array $result_entry Result entry from the job.
	 */
	private function store_template_conversion_result( int $template_id, array $result_entry ): void {
		$time       = gmdate( 'Y-m-d H:i:s' );
		$widget_log = is_array( $result_entry['widget_log'] ?? null ) ? $result_entry['widget_log'] : null;

		$data = array(
			'status'              => $result_entry['status'],
			'message'             => $result_entry['message'],
			'target'              => $result_entry['target'],
			'time'                => $time,
			'stats'               => $widget_log['stats'] ?? null,
			'unsupported_by_type' => $widget_log['unsupported_by_type'] ?? array(),
			'warnings'            => $widget_log['warnings'] ?? array(),
		);

		update_post_meta( $template_id, '_blockshift_last_result', $data );

		if ( 'success' === $result_entry['status'] ) {
			update_post_meta( $template_id, '_blockshift_last_converted', $time );
			update_post_meta( $template_id, self::MARKUP_VERSION_META, self::MARKUP_VERSION );
		}

		// Append to the global conversion log for the UI.
		Conversion_Log_Admin::append_entry(
			array(
				'time'                => $time,
				'post_id'             => $template_id,
				'post_title'          => $result_entry['title'] ?? get_the_title( $template_id ),
				'item_type'           => $result_entry['type'] ?? 'template',
				'status'              => $result_entry['status'],
				'message'             => $result_entry['message'],
				'target_id'           => (int) $result_entry['target'],
				'duration'            => (float) ( $result_entry['duration'] ?? 0 ),
				'stats'               => $widget_log['stats'] ?? null,
				'unsupported_by_type' => $widget_log['unsupported_by_type'] ?? array(),
				'warnings'            => $widget_log['warnings'] ?? array(),
			)
		);
	}

	/**
	 * Handle AJAX feedback submission from the wizard results step.
	 * Action: blockshift_submit_feedback (logged-in users only).
	 */
	public function ajax_submit_feedback(): void {
		check_ajax_referer( self::FEEDBACK_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error( array( 'error' => esc_html__( 'Insufficient permissions.', 'migrate-off-elementor' ) ) );
		}

		// Consent is mandatory — re-verified server-side.
		$consent_raw = isset( $_POST['consent_given'] ) ? sanitize_text_field( wp_unslash( $_POST['consent_given'] ) ) : '';
		if ( 'true' !== $consent_raw ) {
			wp_send_json_error( array( 'error' => esc_html__( 'Consent is required to submit feedback.', 'migrate-off-elementor' ) ) );
		}

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		if ( '' === $job_id ) {
			wp_send_json_error( array( 'error' => esc_html__( 'Job ID is required.', 'migrate-off-elementor' ) ) );
		}

		$raw_ids             = isset( $_POST['selected_source_ids'] ) && is_array( $_POST['selected_source_ids'] )
			? array_map( 'intval', (array) wp_unslash( $_POST['selected_source_ids'] ) )
			: array();
		$selected_source_ids = array_values( array_unique( array_filter( $raw_ids ) ) );

		if ( empty( $selected_source_ids ) ) {
			wp_send_json_error( array( 'error' => esc_html__( 'No pages selected for feedback.', 'migrate-off-elementor' ) ) );
		}

		// Per-item ratings/notes keyed by source_id.
		$raw_item_ratings = isset( $_POST['item_ratings'] ) && is_array( $_POST['item_ratings'] )
			? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['item_ratings'] ) )
			: array();
		$raw_item_notes   = isset( $_POST['item_notes'] ) && is_array( $_POST['item_notes'] )
			? array_map( 'sanitize_textarea_field', (array) wp_unslash( $_POST['item_notes'] ) )
			: array();

		$item_ratings = array();
		foreach ( $raw_item_ratings as $sid => $rating ) {
			$item_ratings[ (int) $sid ] = (int) $rating;
		}
		$item_notes = array();
		foreach ( $raw_item_notes as $sid => $note ) {
			$item_notes[ (int) $sid ] = substr( (string) $note, 0, 1000 );
		}

		$raw_rating    = isset( $_POST['rating'] ) ? sanitize_text_field( wp_unslash( $_POST['rating'] ) ) : '';
		$raw_detail    = isset( $_POST['issue_detail'] ) ? sanitize_textarea_field( wp_unslash( $_POST['issue_detail'] ) ) : '';
		$raw_user_note = isset( $_POST['user_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['user_note'] ) ) : '';

		$user_feedback = array(
			'rating'        => '' !== $raw_rating ? (int) $raw_rating : null,
			'issue_type'    => isset( $_POST['issue_type'] ) ? sanitize_key( wp_unslash( $_POST['issue_type'] ) ) : '',
			'issue_detail'  => substr( $raw_detail, 0, 500 ),
			'user_note'     => substr( $raw_user_note, 0, 2000 ),
			'consent_given' => true,
			'item_ratings'  => $item_ratings,
			'item_notes'    => $item_notes,
		);

		$client_info = array(
			'user_agent'         => isset( $_POST['user_agent'] ) ? sanitize_text_field( wp_unslash( $_POST['user_agent'] ) ) : '',
			'screen_width'       => isset( $_POST['screen_width'] ) ? absint( wp_unslash( $_POST['screen_width'] ) ) : 0,
			'screen_height'      => isset( $_POST['screen_height'] ) ? absint( wp_unslash( $_POST['screen_height'] ) ) : 0,
			'viewport_width'     => isset( $_POST['viewport_width'] ) ? absint( wp_unslash( $_POST['viewport_width'] ) ) : 0,
			'viewport_height'    => isset( $_POST['viewport_height'] ) ? absint( wp_unslash( $_POST['viewport_height'] ) ) : 0,
			'device_pixel_ratio' => isset( $_POST['device_pixel_ratio'] ) ? (float) sanitize_text_field( wp_unslash( $_POST['device_pixel_ratio'] ) ) : 1.0,
		);

		$manifest = Feedback_Builder::build( $job_id, $selected_source_ids, $user_feedback, $client_info );
		if ( null === $manifest ) {
			wp_send_json_error( array( 'error' => esc_html__( 'Conversion job not found or no items matched.', 'migrate-off-elementor' ) ) );
		}

		$result = Feedback_Sender::send( $manifest );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'error' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'feedback_id' => $manifest['feedback_id'] ?? '' ) );
	}
}
