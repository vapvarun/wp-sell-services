<?php
/**
 * Template + rendering helpers: template loading, pagination, assets, video embeds.
 *
 * Split out of src/functions.php, which had grown to 6,187 lines and 148
 * global functions in a single file. This is a positional move only - no
 * function was renamed, resignatured or changed, so every call site is
 * untouched. src/functions.php now just requires these files.
 *
 * @package WPSellServices
 * @since   1.5.1
 */

defined( 'ABSPATH' ) || exit;

/**
 * THE status → CSS class authority for status badges.
 *
 * One place that turns any status value into its badge class, so no surface can
 * invent its own mapping and drift. Two prior bugs this replaces:
 *
 *  - `OrdersListTable` kept a hand-maintained status→class array that was
 *    MISSING refunded / delivered / accepted / resolved, so every one of those
 *    fell through to a `wpss-status-pending` default and a refunded order
 *    rendered amber ("pending") instead of its own colour.
 *  - Half the render sites emitted `wpss-status-<raw_status>` (underscore) while
 *    the other half emitted `str_replace('_','-', $status)` (hyphen), so the CSS
 *    had to carry BOTH spellings of every multi-word status.
 *
 * Emits the HYPHEN spelling (CSS-idiomatic) — every render site routed through
 * here produces the same class, and the CSS needs one rule per status, not two.
 * The status keeps its own semantic colour, defined once in the status-badge
 * CSS. Filterable so a site can recolour a status without editing core.
 *
 * @since 1.3.0
 *
 * @param string $status Raw status value (e.g. 'revision_requested').
 * @return string Space-joined classes: the badge base + the status class.
 */
function wpss_status_class( string $status ): string {
	$status = sanitize_key( $status );
	$class  = 'wpss-status-badge wpss-status-' . str_replace( '_', '-', $status );

	/**
	 * Filter the CSS classes for a status badge.
	 *
	 * @since 1.3.0
	 *
	 * @param string $class  Space-joined badge classes.
	 * @param string $status Raw status value.
	 */
	return apply_filters( 'wpss_status_class', $class, $status );
}

/**
 * The label for a service's post status, the same on the vendor dashboard and in admin.
 *
 * @since 2.0.0
 *
 * @param string $status Post status (publish, pending, draft, paused, rejected...).
 * @return string
 */
function wpss_service_status_label( string $status ): string {
	$labels = array(
		'pending'  => __( 'Pending review', 'wp-sell-services' ),
		'paused'   => __( 'Paused', 'wp-sell-services' ),
		'rejected' => __( 'Rejected', 'wp-sell-services' ),
	);

	if ( isset( $labels[ $status ] ) ) {
		return $labels[ $status ];
	}

	$status_obj = get_post_status_object( $status );

	return $status_obj ? (string) $status_obj->label : ucfirst( $status );
}

/**
 * Render a five-star rating row.
 *
 * The ONE star renderer. Every surface that showed a rating used to draw its
 * own row of text glyphs (a literal star character in fourteen templates plus
 * two JS copies), which read to a screen reader as five identical characters
 * and could not be recoloured or sized with the icon system. This emits Lucide
 * star icons, hidden from assistive tech, followed by one screen-reader label.
 *
 * Output is escaped; echo it directly.
 *
 * @since 1.7.1
 *
 * @param float  $rating Rating out of five. Rounded to the nearest star.
 * @param string $label  Screen-reader label. Defaults to "N out of 5".
 * @return string
 */
function wpss_star_rating( float $rating, string $label = '' ): string {
	$rating = max( 0, min( 5, $rating ) );
	$filled = (int) round( $rating );

	if ( '' === $label ) {
		/* translators: %s: rating out of five, e.g. 4.5 */
		$label = sprintf( __( '%s out of 5', 'wp-sell-services' ), number_format_i18n( $rating, 1 ) ); // not-money: a star rating
	}

	$html = '<span class="wpss-stars">';

	for ( $i = 1; $i <= 5; $i++ ) {
		$html .= \WPSellServices\Services\Icon::render( 'star', array( 'class' => 'wpss-star' . ( $i <= $filled ? ' filled' : '' ) ) );
	}

	return $html . '<span class="screen-reader-text">' . esc_html( $label ) . '</span></span>';
}

/**
 * Get template part.
 *
 * @param string $slug Template slug.
 * @param string $name Optional template name.
 * @param array  $args Optional arguments to pass to template.
 * @return void
 */
function wpss_get_template_part( string $slug, string $name = '', array $args = array() ): void {
	$template = '';

	// Look in theme first.
	if ( $name ) {
		$template = locate_template( "wp-sell-services/{$slug}-{$name}.php" );
	}

	if ( ! $template ) {
		$template = locate_template( "wp-sell-services/{$slug}.php" );
	}

	// Fall back to plugin templates.
	if ( ! $template ) {
		if ( $name && file_exists( WPSS_PLUGIN_DIR . "templates/{$slug}-{$name}.php" ) ) {
			$template = WPSS_PLUGIN_DIR . "templates/{$slug}-{$name}.php";
		} elseif ( file_exists( WPSS_PLUGIN_DIR . "templates/{$slug}.php" ) ) {
			$template = WPSS_PLUGIN_DIR . "templates/{$slug}.php";
		}
	}

	/**
	 * Filter the template file path.
	 *
	 * @param string $template Template file path.
	 * @param string $slug     Template slug.
	 * @param string $name     Template name.
	 */
	$template = apply_filters( 'wpss_get_template_part', $template, $slug, $name );

	$template_name = $name ? "{$slug}-{$name}" : $slug;

	/** This filter is documented in src/functions.php wpss_get_template() */
	$args = apply_filters( 'wpss_template_args', $args, $template_name );

	if ( $template ) {
		// Extract args to make them available in template.
		if ( ! empty( $args ) ) {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
			extract( $args, EXTR_SKIP );
		}

		include $template;
	}
}

/**
 * Resolve a template file: the theme's `wp-sell-services/` folder first, then the plugin's.
 *
 * Use it wherever a template is included in place and must share the caller's variables.
 * Never build `WPSS_PLUGIN_DIR . 'templates/...'` for a template, a theme override would be ignored.
 *
 * @since 1.9.0
 *
 * @param string $template_name Path under templates/, e.g. 'order/tip-view.php'.
 * @return string Absolute path of the file to include.
 */
function wpss_locate_template( string $template_name ): string {
	$template = locate_template( 'wp-sell-services/' . $template_name );

	if ( ! $template ) {
		$template = WPSS_PLUGIN_DIR . 'templates/' . $template_name;
	}

	/** This filter is documented in src/functions/templates.php wpss_get_template() */
	return (string) apply_filters( 'wpss_get_template', $template, $template_name, array() );
}

/**
 * Read the `@version` a template file declares in its header.
 *
 * @since 1.9.0
 *
 * @param string $file Absolute path.
 * @return string Version, or '' when the file declares none.
 */
function wpss_template_version( string $file ): string {
	$head = (string) file_get_contents( $file, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

	return preg_match( '/^[ \t\/*#@]*@version\s+(\S+)/mi', $head, $m ) ? $m[1] : '';
}

/**
 * Templates a theme overrides, with the version each side declares.
 *
 * A template that changes in a release bumps its `@version`; an override older than the shipped
 * file is `outdated`, one that declares no version is `unversioned` (copied before versions existed).
 *
 * @since 1.9.0
 *
 * @param string[]|null $dirs Folders to scan; defaults to the child and parent theme `wp-sell-services/` folders.
 * @return array<int, array{path:string, file:string, theirs:string, shipped:string, status:string}>
 */
function wpss_get_template_overrides( ?array $dirs = null ): array {
	if ( null === $dirs ) {
		$dirs = array_unique( array( get_stylesheet_directory() . '/wp-sell-services', get_template_directory() . '/wp-sell-services' ) );
	}

	$rows = array();
	foreach ( $dirs as $dir ) {
		if ( ! is_dir( $dir ) ) {
			continue;
		}
		$base = trailingslashit( $dir );
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$path    = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $base ) ) ), '/' );
			$shipped = WPSS_PLUGIN_DIR . 'templates/' . $path;
			if ( isset( $rows[ $path ] ) || ! is_file( $shipped ) ) {
				continue; // The child theme wins; a file we do not ship is not ours.
			}
			$theirs  = wpss_template_version( $file->getPathname() );
			$current = wpss_template_version( $shipped );
			if ( '' === $theirs ) {
				$status = 'unversioned';
			} else {
				$status = version_compare( $theirs, $current, '<' ) ? 'outdated' : 'current';
			}
			$rows[ $path ] = array(
				'path'    => $path,
				'file'    => $file->getPathname(),
				'theirs'  => $theirs,
				'shipped' => $current,
				'status'  => $status,
			);
		}
	}
	ksort( $rows );

	return array_values( $rows );
}

/**
 * Open the page chrome for a plugin template that is not a block template.
 *
 * Classic themes: get_header(). Block themes have no header.php, so get_header() logs a core
 * deprecation and prints core's theme-compat chrome instead of the theme's. There the document
 * shell is printed here and the theme's own header template part is rendered.
 *
 * @since 1.9.0
 *
 * @return void
 */
function wpss_get_header(): void {
	if ( ! wp_is_block_theme() ) {
		get_header();
		return;
	}
	// Core hooks the <title> only inside its own template canvas, and block themes declare no title-tag support.
	if ( ! has_action( 'wp_head', '_block_template_render_title_tag' ) && ! current_theme_supports( 'title-tag' ) ) {
		add_action( 'wp_head', '_block_template_render_title_tag', 1 );
	}
	// Core prints the script-module import map in <head> for block themes because its canvas renders
	// the template first. Here the header part renders after wp_head(), so its modules (the navigation
	// block's) would miss the map and fail. Print them in the footer, as core does for classic rendering.
	$modules = wp_script_modules();
	foreach ( array( 'print_import_map', 'print_script_module_preloads', 'print_head_enqueued_script_modules' ) as $method ) {
		if ( false !== has_action( 'wp_head', array( $modules, $method ) ) ) {
			remove_action( 'wp_head', array( $modules, $method ) );
			if ( 'print_head_enqueued_script_modules' !== $method ) {
				add_action( 'wp_footer', array( $modules, $method ), 9 ); // Before print_enqueued_script_modules (10).
			}
		}
	}
	?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
	<?php wp_body_open(); ?>
<div class="wp-site-blocks">
	<?php block_template_part( 'header' ); ?>
	<?php
}

/**
 * Close the page chrome opened by wpss_get_header().
 *
 * @since 1.9.0
 *
 * @return void
 */
function wpss_get_footer(): void {
	if ( ! wp_is_block_theme() ) {
		get_footer();
		return;
	}
	block_template_part( 'footer' );
	?>
</div>
	<?php wp_footer(); ?>
</body>
</html>
	<?php
}

/**
 * Get template.
 *
 * @param string $template_name Template name.
 * @param array  $args          Arguments to pass to template.
 * @param string $template_path Template path in theme.
 * @param string $default_path  Default template path.
 * @return void
 */
function wpss_get_template( string $template_name, array $args = array(), string $template_path = '', string $default_path = '' ): void {
	if ( empty( $template_path ) ) {
		$template_path = 'wp-sell-services/';
	}

	if ( empty( $default_path ) ) {
		$default_path = WPSS_PLUGIN_DIR . 'templates/';
	}

	// Look within theme first.
	$template = locate_template( $template_path . $template_name );

	// Fall back to plugin.
	if ( ! $template ) {
		$template = $default_path . $template_name;
	}

	/**
	 * Filter the template file path.
	 *
	 * @param string $template      Template file path.
	 * @param string $template_name Template name.
	 * @param array  $args          Template arguments.
	 */
	$template = apply_filters( 'wpss_get_template', $template, $template_name, $args );

	/**
	 * Filter the template arguments before rendering.
	 *
	 * Allows modification or addition of variables passed to a template
	 * before extraction and rendering.
	 *
	 * @since 1.1.0
	 * @param array  $args          Template arguments.
	 * @param string $template_name Template name being loaded.
	 */
	$args = apply_filters( 'wpss_template_args', $args, $template_name );

	if ( file_exists( $template ) ) {
		// Extract args to make them available in template.
		if ( ! empty( $args ) ) {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
			extract( $args, EXTR_SKIP );
		}

		include $template;
	}
}

/**
 * The one breadcrumb markup: Home first, the last crumb is the current page.
 *
 * The service page, the request page and the vendor directory each carried their own copy of this
 * nav. Pass the crumbs after Home as label => URL pairs in order; give the last one an empty URL.
 *
 * @since 1.9.1
 *
 * @param array<int, array{0: string, 1: string}> $crumbs Crumbs after Home, each [ label, url ].
 * @return void
 */
function wpss_render_breadcrumb( array $crumbs ): void {
	array_unshift( $crumbs, array( __( 'Home', 'wp-sell-services' ), home_url( '/' ) ) );
	$last = count( $crumbs ) - 1;
	?>
	<nav class="wpss-breadcrumb" aria-label="<?php esc_attr_e( 'Breadcrumb', 'wp-sell-services' ); ?>">
		<ol class="wpss-breadcrumb-list">
			<?php foreach ( $crumbs as $i => $crumb ) : ?>
				<?php if ( $i === $last && '' === (string) $crumb[1] ) : ?>
					<li class="wpss-breadcrumb-item wpss-breadcrumb-current" aria-current="page"><?php echo esc_html( (string) $crumb[0] ); ?></li>
				<?php else : ?>
					<li class="wpss-breadcrumb-item"><a href="<?php echo esc_url( (string) $crumb[1] ); ?>"><?php echo esc_html( (string) $crumb[0] ); ?></a></li>
				<?php endif; ?>
			<?php endforeach; ?>
		</ol>
	</nav>
	<?php
}

/**
 * Breadcrumb on a buyer request: Home > Buyer Requests > the request.
 *
 * The template documented this as hooked at wpss_single_request_header 5,
 * but no such function existed, so a request page had no way back to the
 * list (Basecamp 10337197376).
 *
 * @since 1.8.0
 *
 * @param int $request_id Request post ID.
 * @return void
 */
function wpss_request_breadcrumb( int $request_id ): void {
	wpss_render_breadcrumb(
		array(
			array( __( 'Buyer requests', 'wp-sell-services' ), (string) get_post_type_archive_link( 'wpss_request' ) ),
			array( (string) get_post_field( 'post_title', $request_id ), '' ),
		)
	);
}
add_action( 'wpss_single_request_header', 'wpss_request_breadcrumb', 5 );

/**
 * Calculate time difference in human readable format.
 *
 * Both sides of the comparison must be real UTC timestamps. The stored
 * datetime is UTC, so it is parsed as UTC; "now" is time(), not
 * current_time( 'timestamp' ). current_time() returns UTC shifted by the
 * site's offset — a fake timestamp — so comparing the two added the offset to
 * every result: on a UTC+5:30 site an order placed 47 minutes ago rendered as
 * "6 hours ago". Correct on a UTC site, wrong everywhere else.
 *
 * @param string $datetime MySQL datetime string, in UTC.
 * @return string
 */
function wpss_time_ago( string $datetime ): string {
	// strtotime( ' UTC' ) is "now": an empty date would read as "1 second ago".
	$timestamp = '' === trim( $datetime ) ? false : strtotime( $datetime . ' UTC' );

	if ( ! $timestamp ) {
		return '';
	}

	/* translators: %s: human-readable time difference, e.g. "2 hours" */
	return sprintf( __( '%s ago', 'wp-sell-services' ), human_time_diff( $timestamp, time() ) );
}

/**
 * Render pagination for a WP_Query.
 *
 * Outputs pagination HTML using WordPress paginate_links().
 *
 * @since 1.2.0
 *
 * @param \WP_Query $query The query object to paginate.
 * @param array     $args  Optional. Arguments to customize pagination.
 * @return void
 */
function wpss_pagination( \WP_Query $query, array $args = array() ): void {
	wpss_render_pagination( (int) $query->max_num_pages, $args );
}

/**
 * Render pagination from a page COUNT rather than a WP_Query.
 *
 * Only a WP_Query is accepted by wpss_pagination(), so every surface backed by a
 * CUSTOM TABLE - orders, withdrawals, disputes - had no paginator available and
 * simply did not paginate. [wpss_my_orders] was the visible case: it ran
 * `LIMIT 20` with no OFFSET, no COUNT(*) and no navigation, so a buyer with
 * more than 20 orders could see the first 20 and had no route to the rest.
 *
 * The link-building below is exactly what wpss_pagination() used to do inline;
 * that function now delegates here, so both kinds of surface produce identical
 * markup and there is one place to change it.
 *
 * @since 1.5.1
 *
 * @param int                  $total_pages Total number of pages.
 * @param array<string, mixed> $args        Optional. Arguments passed to paginate_links().
 * @return void
 */
function wpss_render_pagination( int $total_pages, array $args = array() ): void {
	if ( $total_pages <= 1 ) {
		return;
	}

	$current_page = max( 1, (int) get_query_var( 'paged', 1 ) );

	// get_pagenum_link() resolves the current request URL. Outside the main
	// query (e.g. a REST render) it can return a non-string, which would make
	// str_replace() fatal. Guard it so the default base is always a string; an
	// off-main-query caller (wpss_render_services_grid) supplies an explicit
	// 'base' + 'format' anyway.
	$pagenum_link = get_pagenum_link( 999999999 );
	$default_base = is_string( $pagenum_link )
		? str_replace( '999999999', '%#%', esc_url( $pagenum_link ) )
		: '';

	$defaults = array(
		'base'      => $default_base,
		'format'    => '?paged=%#%',
		'current'   => $current_page,
		'total'     => $total_pages,
		'prev_text' => '&laquo;',
		'next_text' => '&raquo;',
		'type'      => 'list',
	);

	$args = wp_parse_args( $args, $defaults );

	$pagination = paginate_links( $args );

	if ( $pagination ) {
		echo '<nav class="wpss-pagination" aria-label="' . esc_attr__( 'Pagination', 'wp-sell-services' ) . '">';
		echo wp_kses_post( $pagination );
		echo '</nav>';
	}
}

/**
 * Enqueue WPSS frontend assets.
 *
 * Call this from any shortcode, block, or template that needs WPSS frontend styles and scripts.
 *
 * @since 1.0.0
 * @return void
 */
function wpss_enqueue_frontend_assets(): void {
	wp_enqueue_style( 'wpss-design-system' );
	wp_enqueue_style( 'wpss-frontend' );
	// Packet H: load Lucide + bootstrap alongside the frontend bundle so every
	// <i data-lucide="…"> rendered by templates on the current surface hydrates
	// on DOMContentLoaded and on the wpss:icons:refresh CustomEvent.
	wp_enqueue_script( 'lucide' );
	wp_enqueue_script( 'wpss-icons' );
	wp_enqueue_script( 'wpss-frontend' );
	// wpss-ui carries the primitives our templates call by name: window.wpssToast,
	// window.wpssConfirm, and the delegated click that expands the collapsed
	// billing block. Enqueueing it per-surface meant every new surface had to
	// remember - and checkout did not, so the billing Edit button rendered and
	// did nothing at all. It belongs with the rest of the frontend set.
	\WPSellServices\Assets\ScriptRegistry::enqueue_ui();
}

/**
 * Check whether a URL is a recognized YouTube or Vimeo video.
 *
 * Used as the whitelist for vendor intro videos — anything that is not a
 * parseable YouTube / Vimeo link is rejected on save so the profile
 * never tries to embed an arbitrary third-party iframe.
 *
 * @since 1.1.0
 *
 * @param string $url Raw URL.
 * @return bool True if the URL is a parseable YouTube or Vimeo video link.
 */
function wpss_is_supported_video_url( string $url ): bool {
	if ( '' === $url ) {
		return false;
	}

	return null !== wpss_parse_video_embed( $url );
}

/**
 * Parse a YouTube or Vimeo URL into embed pieces.
 *
 * Returns null when the URL is not a supported provider or when the video
 * ID cannot be extracted. On success, returns:
 *   [
 *     'provider' => 'youtube'|'vimeo',
 *     'id'       => string,
 *     'embed'    => fully-qualified embed URL for an <iframe src>
 *   ]
 *
 * Supported URL shapes:
 *   - YouTube: youtube.com/watch?v=ID, youtu.be/ID, youtube.com/embed/ID,
 *     youtube.com/shorts/ID, m.youtube.com/* variants
 *   - Vimeo: vimeo.com/ID, player.vimeo.com/video/ID, channel paths with
 *     a numeric ID
 *
 * @since 1.1.0
 *
 * @param string $url Raw URL.
 * @return array{provider: string, id: string, embed: string}|null
 */
function wpss_parse_video_embed( string $url ): ?array {
	$url = trim( $url );
	if ( '' === $url ) {
		return null;
	}

	$parts = wp_parse_url( $url );
	$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
	$host  = preg_replace( '/^www\./', '', $host );

	if ( 'youtu.be' === $host ) {
		$id = ltrim( (string) ( $parts['path'] ?? '' ), '/' );
		if ( preg_match( '/^[A-Za-z0-9_-]{6,}$/', $id ) ) {
			return array(
				'provider' => 'youtube',
				'id'       => $id,
				'embed'    => 'https://www.youtube.com/embed/' . rawurlencode( $id ),
			);
		}
		return null;
	}

	if ( 'youtube.com' === $host || 'm.youtube.com' === $host ) {
		$path = (string) ( $parts['path'] ?? '' );
		parse_str( (string) ( $parts['query'] ?? '' ), $query );

		$id = '';
		if ( '/watch' === $path && ! empty( $query['v'] ) ) {
			$id = (string) $query['v'];
		} elseif ( preg_match( '#^/(embed|shorts|v)/([A-Za-z0-9_-]{6,})#', $path, $m ) ) {
			$id = $m[2];
		}

		if ( preg_match( '/^[A-Za-z0-9_-]{6,}$/', $id ) ) {
			return array(
				'provider' => 'youtube',
				'id'       => $id,
				'embed'    => 'https://www.youtube.com/embed/' . rawurlencode( $id ),
			);
		}
		return null;
	}

	if ( 'vimeo.com' === $host || 'player.vimeo.com' === $host ) {
		$path = (string) ( $parts['path'] ?? '' );
		if ( preg_match( '#/(\d{5,})#', $path, $m ) ) {
			return array(
				'provider' => 'vimeo',
				'id'       => $m[1],
				'embed'    => 'https://player.vimeo.com/video/' . rawurlencode( $m[1] ),
			);
		}
		return null;
	}

	return null;
}

/**
 * Render a vendor intro video as a responsive 16:9 embed.
 *
 * Returns '' (not an iframe fallback) when the URL is empty or not a
 * supported provider so callers can echo unconditionally and the page
 * simply drops the video section when there isn't one.
 *
 * @since 1.1.0
 *
 * @param string $url   Raw video URL.
 * @param string $title Optional accessible title for the iframe.
 * @return string HTML wrapper + iframe, or empty string.
 */
function wpss_render_video_embed( string $url, string $title = '' ): string {
	$parsed = wpss_parse_video_embed( $url );
	if ( null === $parsed ) {
		return '';
	}

	$title = '' === $title ? __( 'Vendor intro video', 'wp-sell-services' ) : $title;

	return sprintf(
		'<div class="wpss-video-embed"><iframe src="%s" title="%s" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen loading="lazy"></iframe></div>',
		esc_url( $parsed['embed'] ),
		esc_attr( $title )
	);
}

/**
 * Render one conversation message row (the canonical messaging markup).
 *
 * Single source of truth for a message bubble in the order/dashboard thread.
 * Used by the initial server render (templates/order/conversation.php), the
 * REST message response (additive `html` field), the REST/AJAX send response,
 * and the AJAX poll - so every transport appends byte-identical markup.
 *
 * Accepts either a Message model (attachments/read_by as arrays, created_at as
 * DateTimeImmutable) or a raw $wpdb row (JSON strings, string created_at, with
 * an optional sender_name from a JOIN); the shape is normalised internally.
 *
 * @since 1.2.0
 *
 * @param object $message         Message model or raw DB row.
 * @param int    $current_user_id Viewer user ID (controls sent/received styling).
 * @return string Message row HTML.
 */
function wpss_render_message_row( object $message, int $current_user_id ): string {
	$sender_id = (int) ( $message->sender_id ?? 0 );
	$content   = (string) ( $message->content ?? '' );
	$type      = $message->type ?? ( $message->content_type ?? 'text' );
	$is_own    = $sender_id === $current_user_id;
	$is_system = 'system' === $type;

	// Normalise created_at to a timestamp.
	$created = $message->created_at ?? null;
	if ( $created instanceof \DateTimeInterface ) {
		$created_ts = $created->getTimestamp();
	} else {
		$created_ts = $created ? strtotime( (string) $created ) : time();
	}
	$time_text = wpss_date_label( $created_ts, '—', get_option( 'time_format' ) );

	// Normalise attachments + read_by to arrays.
	$attachments = $message->attachments ?? array();
	if ( is_string( $attachments ) ) {
		$attachments = json_decode( $attachments, true ) ?: array();
	}
	$read_by = $message->read_by ?? array();
	if ( is_string( $read_by ) ) {
		$read_by = json_decode( $read_by, true ) ?: array();
	}

	// Sender display name (prefer a JOIN-supplied value, else look it up).
	$sender_name = $message->sender_name ?? '';
	if ( '' === $sender_name && $sender_id ) {
		$sender      = get_userdata( $sender_id );
		$sender_name = $sender ? $sender->display_name : '';
	}

	ob_start();

	if ( $is_system ) :
		?>
		<div class="wpss-messaging__system" data-message-id="<?php echo esc_attr( (string) ( $message->id ?? 0 ) ); ?>">
			<span class="wpss-messaging__system-text">
				<?php echo wp_kses_post( $content ); ?>
				<span class="wpss-messaging__message-time">
					<?php echo esc_html( $time_text ); ?>
				</span>
			</span>
		</div>
		<?php
	else :
		?>
		<div class="wpss-messaging__message <?php echo $is_own ? 'wpss-messaging__message--sent' : ''; ?>" data-message-id="<?php echo esc_attr( (string) ( $message->id ?? 0 ) ); ?>">
			<?php if ( ! $is_own ) : ?>
				<div class="wpss-messaging__message-avatar">
					<?php echo get_avatar( $sender_id, 32 ); ?>
				</div>
			<?php endif; ?>
			<?php $offer = 'offer' === $type ? wpss_private_offer_for_client( (int) ( wpss_message_metadata( $message )['proposal_id'] ?? 0 ), $current_user_id ) : null; ?>
			<div class="wpss-messaging__message-content<?php echo $offer ? ' wpss-messaging__message-content--offer' : ''; ?>">
				<?php if ( $offer ) : ?>
					<?php // The offer is its own card, outside the bubble, so it reads the same to both people. ?>
					<?php if ( ! $is_own ) : ?>
						<span class="wpss-messaging__sender"><?php echo esc_html( $sender_name ); ?></span>
					<?php endif; ?>
					<?php
					wpss_get_template_part(
						'partials/offer-card',
						'',
						array(
							'offer'   => $offer,
							'user_id' => $current_user_id,
						)
					);
					?>
				<?php else : ?>
				<div class="wpss-messaging__bubble">
					<?php if ( ! $is_own ) : ?>
						<span class="wpss-messaging__sender"><?php echo esc_html( $sender_name ); ?></span>
					<?php endif; ?>
					<div class="wpss-messaging__text">
						<?php
						// Linkify, then break lines, then escape.
						//
						// A URL pasted into a message rendered as plain text on both
						// threads - people paste briefs, references and file links
						// constantly, and none of them were clickable
						// (Basecamp #10159632931).
						//
						// Order matters: make_clickable() before nl2br(), because it
						// matches to whitespace and an injected <br> mid-URL truncates
						// the link. wp_kses_post() still runs last, so the anchors
						// make_clickable() produces are the only new markup allowed
						// through - a message body cannot smuggle anything else.
						echo wp_kses_post( nl2br( make_clickable( $content ) ) );
						?>
					</div>
					<?php if ( ! empty( $attachments ) ) : ?>
						<div class="wpss-messaging__attachments">
							<?php foreach ( $attachments as $attachment ) : ?>
								<?php
								// Stored records have no URL; the gated endpoint link is
								// built at render time. Legacy rows still carry one and
								// get it back unchanged.
								$file_url  = wpss_get_order_file_url( (array) $attachment + array( 'conversation_id' => (int) ( $message->conversation_id ?? 0 ) ) );
								$file_name = $attachment['name'] ?? ( $attachment['filename'] ?? basename( (string) $file_url ) );
								$file_type = $attachment['type'] ?? '';
								$is_image  = 0 === strpos( (string) $file_type, 'image/' );
								?>
								<?php if ( $is_image && $file_url ) : ?>
									<a href="<?php echo esc_url( $file_url ); ?>" target="_blank" class="wpss-messaging__attachment-image">
										<img src="<?php echo esc_url( $file_url ); ?>" alt="<?php echo esc_attr( $file_name ); ?>">
									</a>
								<?php else : ?>
									<a href="<?php echo esc_url( $file_url ); ?>" target="_blank" class="wpss-messaging__attachment-file">
										<span class="wpss-messaging__attachment-icon">
											<i data-lucide="file" class="wpss-icon" aria-hidden="true"></i>
										</span>
										<span class="wpss-messaging__attachment-info">
											<span class="wpss-messaging__attachment-name"><?php echo esc_html( $file_name ); ?></span>
										</span>
									</a>
								<?php endif; ?>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</div>
				<?php endif; ?>
				<span class="wpss-messaging__message-time">
					<?php echo esc_html( $time_text ); ?>
					<?php $is_read = ! empty( array_diff_key( (array) $read_by, array( $current_user_id => '' ) ) ); ?>
					<?php if ( $is_own && $is_read ) : ?>
						<span class="wpss-messaging__message-status wpss-messaging__message-status--read" title="<?php esc_attr_e( 'Read', 'wp-sell-services' ); ?>">
							<i data-lucide="check" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i>
						</span>
					<?php endif; ?>
				</span>
			</div>
		</div>
		<?php
	endif;

	return (string) ob_get_clean();
}

/**
 * Register the design-system stylesheet (tokens) exactly once.
 *
 * Every WPSS sheet - frontend, admin, wizard, block editor - is authored
 * against the tokens in design-system.css, and most rules carry a hardcoded
 * fallback such as `var( --wpss-vendor-green, #1dbf73 )`. That makes a missing
 * registration invisible rather than loud: nothing 404s, the tokens are simply
 * undefined and every fallback silently becomes the value. Through 1.6.0 the
 * handle was registered only on the frontend, so the entire admin rendered the
 * retired green accent while the frontend rendered the correct indigo one.
 *
 * Registering from one place means the src and version cannot drift between
 * contexts, and any sheet may safely declare `wpss-design-system` as a
 * dependency without caring which surface it is on. Idempotent: WP_Styles::add()
 * ignores a handle that is already registered.
 *
 * @since 1.6.0
 *
 * @param bool $enqueue Whether to enqueue it as well as register it.
 * @return void
 */
function wpss_register_design_system( bool $enqueue = false ): void {
	if ( ! wp_style_is( 'wpss-design-system', 'registered' ) ) {
		wp_register_style(
			'wpss-design-system',
			\WPSS_PLUGIN_URL . 'assets/css/design-system.css',
			array(),
			\WPSS_VERSION
		);
		wp_style_add_data( 'wpss-design-system', 'rtl', 'replace' );

		$brand_css = wpss_brand_color_css();
		if ( '' !== $brand_css ) {
			wp_add_inline_style( 'wpss-design-system', $brand_css );
		}
	}

	if ( $enqueue ) {
		wp_enqueue_style( 'wpss-design-system' );
	}
}

/**
 * Register the frontend stylesheet, and the design tokens it needs, for a page or the block editor.
 *
 * @since 2.1.1
 *
 * @return void
 */
function wpss_register_frontend_style(): void {
	wpss_register_design_system();
	wp_register_style( 'wpss-frontend', \WPSS_PLUGIN_URL . 'assets/css/frontend.css', array( 'wpss-design-system' ), \WPSS_VERSION );
	wp_style_add_data( 'wpss-frontend', 'rtl', 'replace' );
}

/**
 * Register the Lucide icon library.
 *
 * @since 2.1.1
 *
 * @return void
 */
function wpss_register_lucide(): void {
	wp_register_script( 'lucide', \WPSS_PLUGIN_URL . 'assets/js/vendor/lucide.min.js', array(), '0.460.0', true );
}

/**
 * CSS that fills the design system's brand colour slots, or '' to leave them.
 *
 * The design system takes its brand colour from the host theme (Reign, BuddyX)
 * and falls back to the plugin's indigo. This adds the two choices that need
 * PHP: a brand colour that wins over the theme (Pro White Label), and an
 * opt-out that keeps the plugin's own colour on any theme. A brand colour gets
 * the ink and text shades its fills and text need to read at 4.5:1.
 *
 * @since 1.9.2
 *
 * @return string Inline CSS for the wpss-design-system handle.
 */
function wpss_brand_color_css(): string {
	/**
	 * Filters the marketplace brand colour.
	 *
	 * A hex colour here wins over the theme's colours on every marketplace
	 * surface, in light and dark mode. Empty follows the theme.
	 *
	 * @since 1.9.2
	 *
	 * @param string $color Hex colour, or '' for none.
	 */
	$brand = (string) sanitize_hex_color( (string) apply_filters( 'wpss_brand_color', '' ) );

	if ( '' !== $brand ) {
		$brand = wpss_hex6( $brand );
		$ink   = wpss_color_contrast( '#ffffff', $brand ) >= wpss_color_contrast( '#111827', $brand ) ? '#ffffff' : '#111827';
		return sprintf(
			'html:root{--wpss-theme-fill:%1$s;--wpss-theme-ink:%2$s;--wpss-theme-accent:%1$s;--wpss-theme-accent-text:%3$s}'
			. 'html:root[data-bx-mode="dark"],html:root[data-theme="dark"]{--wpss-theme-accent-text:%4$s}',
			$brand,
			$ink,
			wpss_readable_shade( $brand, '#ffffff', '#000000' ),
			wpss_readable_shade( $brand, '#1f2937', '#ffffff' )
		);
	}

	/**
	 * Filters whether marketplace colours follow the host theme.
	 *
	 * On a theme the plugin reads (Reign, BuddyX), buttons take the theme's
	 * button colours and links, tints and focus rings its theme colour.
	 * Return false to keep the plugin's own colour.
	 *
	 * @since 1.9.2
	 *
	 * @param bool $follow True to follow the theme.
	 */
	if ( ! apply_filters( 'wpss_use_theme_colors', true ) ) {
		// `initial` makes a custom property unset, so each slot falls back to the plugin colour.
		return ':root{--wpss-theme-fill:initial;--wpss-theme-ink:initial;--wpss-theme-accent:initial;--wpss-theme-accent-text:initial}';
	}

	return '';
}

/**
 * Expand a hex colour to six lowercase digits ("#abc" becomes "#aabbcc").
 *
 * @since 1.9.2
 *
 * @param string $hex A sanitized hex colour.
 * @return string
 */
function wpss_hex6( string $hex ): string {
	$hex = strtolower( ltrim( $hex, '#' ) );
	if ( 3 === strlen( $hex ) ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	}
	return '#' . $hex;
}

/**
 * WCAG contrast ratio between two hex colours, 1 to 21.
 *
 * @since 1.9.2
 *
 * @param string $a Hex colour.
 * @param string $b Hex colour.
 * @return float
 */
function wpss_color_contrast( string $a, string $b ): float {
	$luminance = static function ( string $hex ): float {
		$channels = array_map(
			static function ( string $pair ): float {
				$v = hexdec( $pair ) / 255;
				return $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
			},
			str_split( ltrim( wpss_hex6( $hex ), '#' ), 2 )
		);
		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	};
	$la        = $luminance( $a );
	$lb        = $luminance( $b );
	return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
}

/**
 * The colour itself, or the nearest shade of it that reads at 4.5:1 on $bg.
 *
 * Mixes towards $toward (black on a light ground, white on a dark one) in 5%
 * steps, so the hue stays recognisable.
 *
 * @since 1.9.2
 *
 * @param string $hex    Hex colour to shade.
 * @param string $bg     Hex background the text sits on.
 * @param string $toward Hex colour to mix towards.
 * @return string Six-digit hex colour.
 */
function wpss_readable_shade( string $hex, string $bg, string $toward ): string {
	$from = array_map( 'hexdec', str_split( ltrim( wpss_hex6( $hex ), '#' ), 2 ) );
	$to   = array_map( 'hexdec', str_split( ltrim( wpss_hex6( $toward ), '#' ), 2 ) );
	for ( $step = 0; $step <= 20; $step++ ) {
		$mix   = $step / 20;
		$shade = vsprintf( '#%02x%02x%02x', array_map( static fn( $f, $t ) => (int) round( $f + ( $t - $f ) * $mix ), $from, $to ) );
		if ( wpss_color_contrast( $shade, $bg ) >= 4.5 ) {
			return $shade;
		}
	}
	return wpss_hex6( $toward );
}

/**
 * Enqueue the order view stylesheet (assets/css/order-view.css).
 *
 * The buyer/seller order page and the admin order screen render the same
 * blocks (timeline, deliveries, requirements), so both load the same rules.
 * Called from the order routes before the head prints, and from the template
 * as a fallback for a shortcode render, where WordPress prints it late.
 *
 * @since 1.8.0
 *
 * @return void
 */
function wpss_enqueue_order_view_style(): void {
	wpss_register_design_system();
	wpss_enqueue_style( 'wpss-order-view', 'assets/css/order-view.css' );
}

/**
 * Enqueue the milestone actions script (assets/js/milestone-actions.js).
 *
 * One script wires the milestone buttons and modals on both the order view's
 * milestone timeline and the milestone sub-order view.
 *
 * @since 2.1.0
 *
 * @return void
 */
function wpss_enqueue_milestone_actions_script(): void {
	if ( wp_script_is( 'wpss-milestone-actions', 'enqueued' ) ) {
		return;
	}

	\WPSellServices\Assets\ScriptRegistry::enqueue( 'wpss-milestone-actions', 'assets/js/milestone-actions.js' );
	wp_localize_script(
		'wpss-milestone-actions',
		'wpssMilestones',
		array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'wpss_milestone_action' ),
			'i18n'    => array(
				'approveConfirm' => __( 'Approve delivery of this phase? This marks it as complete and cannot be undone.', 'wp-sell-services' ),
				'declineConfirm' => __( 'Decline this phase? Your vendor can propose a revised one.', 'wp-sell-services' ),
				'deleteConfirm'  => __( 'Cancel this phase proposal? This removes it and cannot be undone.', 'wp-sell-services' ),
				'sent'           => __( 'Sent', 'wp-sell-services' ),
				'done'           => __( 'Done', 'wp-sell-services' ),
				'error'          => __( 'Error', 'wp-sell-services' ),
				'networkError'   => __( 'Network error.', 'wp-sell-services' ),
			),
		)
	);
}

/**
 * Enqueue the notification list stylesheet (assets/css/notifications.css).
 *
 * The list renders on the dashboard, My Account and the admin Notifications page from one
 * partial, which calls this before its markup.
 *
 * @since 1.9.0
 *
 * @return void
 */
function wpss_enqueue_notifications_style(): void {
	wpss_register_design_system();
	wpss_enqueue_style( 'wpss-notifications', 'assets/css/notifications.css' );
}

/**
 * WordPress core's list-table pager, for admin lists built without WP_List_Table.
 *
 * Orders and Disputes use WP_List_Table and get core's pager (first, previous,
 * page input, next, last); the hand-built lists printed a bare "1 2 3 >>" row.
 * This reuses core's own pagination() rather than copying its markup, so the
 * lists stay identical as core changes it. Reads and writes the `paged` arg.
 *
 * @since 1.8.0
 *
 * @param int $total    Total items.
 * @param int $per_page Items per page.
 * @return void
 */
function wpss_admin_list_pager( int $total, int $per_page ): void {
	if ( $total <= $per_page ) {
		return;
	}

	if ( ! class_exists( 'WP_List_Table' ) ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
	}

	$pager = new class() extends \WP_List_Table {
		/**
		 * Print the bottom pager for the given totals.
		 *
		 * @param int $total    Total items.
		 * @param int $per_page Items per page.
		 * @return void
		 */
		public function print_pager( int $total, int $per_page ): void {
			$this->set_pagination_args(
				array(
					'total_items' => $total,
					'per_page'    => $per_page,
				)
			);
			echo '<div class="tablenav bottom">';
			$this->pagination( 'bottom' );
			echo '<br class="clear"></div>';
		}

		/**
		 * No columns: only the pager is used.
		 *
		 * @return array<string, string>
		 */
		public function get_columns() {
			return array();
		}
	};

	$pager->print_pager( $total, $per_page );
}

/**
 * A sortable column's <th> for an admin list built without WP_List_Table.
 *
 * WordPress core's list-table CSS keys the arrows off the <th>'s own
 * sortable/sorted classes, so the whole <th> is printed here. Links keep the
 * rest of the current query (filters, search) and flip the order.
 *
 * @since 1.8.0
 *
 * @param string $slug    Column class slug (column-{slug}).
 * @param string $column  Orderby key.
 * @param string $label   Column label.
 * @param string $current Current orderby.
 * @param string $order   Current order, ASC or DESC.
 * @param string $extra   Optional pre-escaped markup after the label (a screen-reader note).
 * @param string $title   Optional tooltip.
 * @return void
 */
function wpss_admin_sortable_th( string $slug, string $column, string $label, string $current, string $order, string $extra = '', string $title = '' ): void {
	$is_sorted = $current === $column;

	printf(
		'<th scope="col" class="manage-column column-%1$s %2$s"%6$s><a href="%3$s"><span>%4$s</span><span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span>%5$s</a></th>',
		esc_attr( $slug ),
		esc_attr( $is_sorted ? 'sorted ' . strtolower( $order ) : 'sortable asc' ),
		esc_url(
			add_query_arg(
				array(
					'orderby' => $column,
					'order'   => $is_sorted && 'ASC' === $order ? 'DESC' : 'ASC',
					'paged'   => false,
				)
			)
		),
		esc_html( $label ),
		$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- caller passes escaped markup.
		'' !== $title ? ' title="' . esc_attr( $title ) . '"' : ''
	);
}

/**
 * A search picker for admin selects that would otherwise list every user or
 * service.
 *
 * Create Order rendered 399 services and two lists of 355 users on load
 * (Basecamp 10337161480); a 10k-user site renders a page of options. The
 * picker is a real <select> - so the form posts it and existing scripts read
 * its selected option as before - holding only the current choice, with a
 * search box above it that refills the options from wpss_admin_search
 * (Admin::ajax_admin_search) as the admin types. admin.js wires every
 * [data-wpss-search] on the page.
 *
 * @since 1.8.0
 *
 * @param array{type: string, name: string, id: string, placeholder: string, selected?: int, selected_label?: string, required?: bool, search_label?: string} $args Picker options. type: 'user', 'seller' or 'service'; placeholder: the empty option.
 * @return void
 */
function wpss_admin_search_select( array $args ): void {
	$selected = (int) ( $args['selected'] ?? 0 );
	?>
	<span class="wpss-search-select" data-wpss-search="<?php echo esc_attr( $args['type'] ); ?>">
		<input type="search" class="wpss-search-select__input" autocomplete="off"
			aria-controls="<?php echo esc_attr( $args['id'] ); ?>"
			aria-label="<?php echo esc_attr( $args['search_label'] ?? __( 'Search', 'wp-sell-services' ) ); ?>"
			placeholder="<?php echo esc_attr( $args['search_label'] ?? __( 'Search', 'wp-sell-services' ) ); ?>">
		<select name="<?php echo esc_attr( $args['name'] ); ?>" id="<?php echo esc_attr( $args['id'] ); ?>"<?php echo empty( $args['required'] ) ? '' : ' required'; ?>>
			<option value=""><?php echo esc_html( $args['placeholder'] ); ?></option>
			<?php if ( $selected ) : ?>
				<option value="<?php echo esc_attr( (string) $selected ); ?>" selected><?php echo esc_html( $args['selected_label'] ?? '#' . $selected ); ?></option>
			<?php endif; ?>
		</select>
	</span>
	<?php
}
