<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class QueryPress_Admin {

	const PAGE_FIELDS   = 'querypress';
	const PAGE_SETTINGS = 'querypress-settings';

	public static function init() {
		// Priority 9: the top-level menu must exist before WordPress adds the records list (priority 10).
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'register_late_submenus' ), 11 );
		add_filter( 'parent_file', array( __CLASS__, 'highlight_menu' ) );

		add_action( 'admin_post_querypress_save_field', array( __CLASS__, 'handle_save_field' ) );
		add_action( 'admin_post_querypress_delete_field', array( __CLASS__, 'handle_delete_field' ) );
		add_action( 'admin_post_querypress_save_settings', array( __CLASS__, 'handle_save_settings' ) );
	}

	/* ---------------------------------------------------------------------
	 * Menu
	 * ------------------------------------------------------------------ */

	public static function register_menu() {
		add_menu_page(
			__( 'Live Search', 'paco-live-search' ),
			__( 'Live Search', 'paco-live-search' ),
			'manage_options',
			self::PAGE_FIELDS,
			array( __CLASS__, 'render_fields_page' ),
			'dashicons-search',
			30
		);

		// Same slug as the parent: renames the first submenu item.
		add_submenu_page(
			self::PAGE_FIELDS,
			__( 'Fields', 'paco-live-search' ),
			__( 'Fields', 'paco-live-search' ),
			'manage_options',
			self::PAGE_FIELDS,
			array( __CLASS__, 'render_fields_page' )
		);
	}

	public static function register_late_submenus() {
		$tax = get_taxonomy( QueryPress_Plugin::TAXONOMY );
		$cap = $tax ? $tax->cap->manage_terms : 'manage_categories';

		add_submenu_page(
			self::PAGE_FIELDS,
			__( 'Categories', 'paco-live-search' ),
			__( 'Categories', 'paco-live-search' ),
			$cap,
			'edit-tags.php?taxonomy=' . QueryPress_Plugin::TAXONOMY . '&post_type=' . QueryPress_Plugin::CPT
		);

		add_submenu_page(
			self::PAGE_FIELDS,
			__( 'Settings', 'paco-live-search' ),
			__( 'Settings', 'paco-live-search' ),
			'manage_options',
			self::PAGE_SETTINGS,
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Keeps the QueryPress menu open while editing categories.
	 */
	public static function highlight_menu( $parent_file ) {
		global $current_screen, $submenu_file;

		if ( $current_screen && QueryPress_Plugin::TAXONOMY === $current_screen->taxonomy ) {
			$parent_file  = self::PAGE_FIELDS;
			$submenu_file = 'edit-tags.php?taxonomy=' . QueryPress_Plugin::TAXONOMY . '&post_type=' . QueryPress_Plugin::CPT;
		}

		return $parent_file;
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function require_cap() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'paco-live-search' ), '', array( 'response' => 403 ) );
		}
	}

	private static function redirect( $page, $msg ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => $page,
					'msg'  => $msg,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Reads a text value from $_POST. Call only after the nonce was checked.
	 */
	private static function post_text( $name ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The nonce is verified by the caller before this helper is used.
		if ( ! isset( $_POST[ $name ] ) || ! is_scalar( $_POST[ $name ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Short texts such as "$" or "m²": at most 12 characters.
	 */
	private static function short_text( $text ) {
		$text = trim( (string) $text );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 12, 'UTF-8' ) : substr( $text, 0, 12 );
	}

	/**
	 * Turns any text into a valid field key: lowercase, no accents, underscores.
	 */
	private static function make_key( $text ) {
		return str_replace( '-', '_', sanitize_title( $text ) );
	}

	private static function get_messages() {
		return array(
			'field_saved'     => array( 'success', __( 'Field saved.', 'paco-live-search' ) ),
			'field_updated'   => array( 'success', __( 'Field updated.', 'paco-live-search' ) ),
			'field_deleted'   => array( 'success', __( 'Field deleted. Values already saved in your records are kept.', 'paco-live-search' ) ),
			'field_error'     => array( 'error', __( 'The label is required. If you set a key, it can only contain lowercase letters, numbers and underscores (max. 40).', 'paco-live-search' ) ),
			'field_duplicate' => array( 'error', __( 'That key already exists. Use a different one.', 'paco-live-search' ) ),
			'field_notfound'  => array( 'error', __( 'Field not found.', 'paco-live-search' ) ),
			'settings_saved'  => array( 'success', __( 'Settings saved.', 'paco-live-search' ) ),
		);
	}

	private static function render_notice() {
		$code     = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$messages = self::get_messages();

		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $messages[ $code ][0] ),
			esc_html( $messages[ $code ][1] )
		);
	}

	/* ---------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------ */

	public static function handle_save_field() {
		self::require_cap();
		check_admin_referer( 'querypress_save_field', 'querypress_nonce' );

		$editing = ! empty( $_POST['querypress_editing'] );
		$label   = self::post_text( 'querypress_label' );
		$key     = self::make_key( self::post_text( 'querypress_key' ) );
		$type    = sanitize_key( self::post_text( 'querypress_type' ) );

		// No key typed: build it from the label ("Teléfono" -> "telefono").
		if ( '' === $key && ! $editing ) {
			$key = self::make_key( $label );
		}

		if ( '' === $label || ! preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
			self::redirect( self::PAGE_FIELDS, 'field_error' );
		}

		$types = QueryPress_Plugin::get_field_types();
		if ( ! isset( $types[ $type ] ) ) {
			$type = 'text';
		}

		$flags = array(
			'searchable'   => ! empty( $_POST['querypress_searchable'] ),
			'filterable'   => ! empty( $_POST['querypress_filterable'] ),
			'show_in_card' => ! empty( $_POST['querypress_show_in_card'] ),
			'prefix'       => self::short_text( self::post_text( 'querypress_prefix' ) ),
			'suffix'       => self::short_text( self::post_text( 'querypress_suffix' ) ),
		);

		$fields = QueryPress_Plugin::get_fields();

		if ( $editing ) {
			foreach ( $fields as $i => $field ) {
				if ( isset( $field['key'] ) && $field['key'] === $key ) {
					// Key and type are locked once created.
					$fields[ $i ] = array_merge( $field, array( 'label' => $label ), $flags );
					update_option( QueryPress_Plugin::OPTION_FIELDS, $fields, false );
					self::redirect( self::PAGE_FIELDS, 'field_updated' );
				}
			}
			self::redirect( self::PAGE_FIELDS, 'field_notfound' );
		}

		foreach ( $fields as $field ) {
			if ( isset( $field['key'] ) && $field['key'] === $key ) {
				self::redirect( self::PAGE_FIELDS, 'field_duplicate' );
			}
		}

		$fields[] = array_merge(
			array(
				'key'     => $key,
				'label'   => $label,
				'type'    => $type,
				'options' => array(),
			),
			$flags
		);

		update_option( QueryPress_Plugin::OPTION_FIELDS, $fields, false );
		self::redirect( self::PAGE_FIELDS, 'field_saved' );
	}

	public static function handle_delete_field() {
		self::require_cap();

		$key = isset( $_GET['key'] ) ? sanitize_key( wp_unslash( $_GET['key'] ) ) : '';
		if ( '' === $key ) {
			self::redirect( self::PAGE_FIELDS, 'field_notfound' );
		}

		check_admin_referer( 'querypress_delete_field_' . $key );

		$remaining = array();
		foreach ( QueryPress_Plugin::get_fields() as $field ) {
			if ( ! isset( $field['key'] ) || $field['key'] !== $key ) {
				$remaining[] = $field;
			}
		}

		update_option( QueryPress_Plugin::OPTION_FIELDS, $remaining, false );
		self::redirect( self::PAGE_FIELDS, 'field_deleted' );
	}

	public static function handle_save_settings() {
		self::require_cap();
		check_admin_referer( 'querypress_save_settings', 'querypress_nonce' );

		$defaults = QueryPress_Plugin::get_defaults();
		$current  = QueryPress_Plugin::get_settings();

		$stored = get_option( QueryPress_Plugin::OPTION_SETTINGS, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$slug     = sanitize_title( self::post_text( 'querypress_slug' ) );
		$singular = self::post_text( 'querypress_label_singular' );
		$plural   = self::post_text( 'querypress_label_plural' );
		$per_page = absint( self::post_text( 'querypress_per_page' ) );
		$per_page = max( 1, min( 100, $per_page ? $per_page : 10 ) );

		$results_page = absint( self::post_text( 'querypress_results_page' ) );
		if ( $results_page && 'page' !== get_post_type( $results_page ) ) {
			$results_page = 0;
		}

		$new = array_merge(
			$stored,
			array(
				'slug'                     => $slug,
				'label_singular'           => $singular,
				'label_plural'             => $plural,
				'results_per_page'         => $per_page,
				'results_page'             => $results_page,
				'delete_data_on_uninstall' => empty( $_POST['querypress_delete_data'] ) ? 0 : 1,
			)
		);

		// An empty slug falls back to the default, so compare the effective values.
		$effective_slug = '' === $slug ? $defaults['slug'] : $slug;
		if ( $effective_slug !== $current['slug'] ) {
			$new['needs_flush'] = 1; // Rewrite rules are refreshed on the next request.
		}

		update_option( QueryPress_Plugin::OPTION_SETTINGS, $new, true );
		self::redirect( self::PAGE_SETTINGS, 'settings_saved' );
	}

	/* ---------------------------------------------------------------------
	 * Pages
	 * ------------------------------------------------------------------ */

	public static function render_fields_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$fields = QueryPress_Plugin::get_fields();
		$types  = QueryPress_Plugin::get_field_types();

		$editing = null;
		if ( isset( $_GET['edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$editing = QueryPress_Plugin::get_field( sanitize_key( wp_unslash( $_GET['edit'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$is_edit = is_array( $editing );

		$v = array(
			'key'          => $is_edit ? $editing['key'] : '',
			'label'        => $is_edit && isset( $editing['label'] ) ? $editing['label'] : '',
			'type'         => $is_edit && isset( $editing['type'] ) ? $editing['type'] : 'text',
			'searchable'   => $is_edit ? ! empty( $editing['searchable'] ) : true,
			'filterable'   => $is_edit ? ! empty( $editing['filterable'] ) : false,
			'show_in_card' => $is_edit ? ! empty( $editing['show_in_card'] ) : true,
			'prefix'       => $is_edit && isset( $editing['prefix'] ) ? $editing['prefix'] : '',
			'suffix'       => $is_edit && isset( $editing['suffix'] ) ? $editing['suffix'] : '',
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Search fields', 'paco-live-search' ); ?></h1>

			<?php self::render_notice(); ?>

			<p>
				<?php esc_html_e( 'Fields are the attributes your records have (for example price, phone, brand or city). Show the search on any page with the shortcode:', 'paco-live-search' ); ?>
				<code>[querypress]</code>
			</p>

			<div class="card" style="max-width:100%;margin-top:20px;">
				<h2><?php echo $is_edit ? esc_html__( 'Edit field', 'paco-live-search' ) : esc_html__( 'Add new field', 'paco-live-search' ); ?></h2>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="querypress_save_field">
					<?php wp_nonce_field( 'querypress_save_field', 'querypress_nonce' ); ?>
					<?php if ( $is_edit ) : ?>
						<input type="hidden" name="querypress_editing" value="1">
						<input type="hidden" name="querypress_key" value="<?php echo esc_attr( $v['key'] ); ?>">
					<?php endif; ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="querypress_label"><?php esc_html_e( 'Label', 'paco-live-search' ); ?></label></th>
							<td>
								<input type="text" name="querypress_label" id="querypress_label" class="regular-text" required value="<?php echo esc_attr( $v['label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Phone', 'paco-live-search' ); ?>">
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="querypress_key"><?php esc_html_e( 'Key (slug)', 'paco-live-search' ); ?></label></th>
							<td>
								<?php if ( $is_edit ) : ?>
									<code><?php echo esc_html( $v['key'] ); ?></code>
									<p class="description"><?php esc_html_e( 'The key cannot be changed once the field is created.', 'paco-live-search' ); ?></p>
								<?php else : ?>
									<input type="text" name="querypress_key" id="querypress_key" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. phone', 'paco-live-search' ); ?>">
									<p class="description"><?php esc_html_e( 'Optional. Lowercase letters, numbers and underscores. If you leave it empty it is created from the label. It cannot be changed later.', 'paco-live-search' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="querypress_type"><?php esc_html_e( 'Field type', 'paco-live-search' ); ?></label></th>
							<td>
								<select name="querypress_type" id="querypress_type" <?php disabled( $is_edit ); ?>>
									<?php foreach ( $types as $type_key => $type_label ) : ?>
										<option value="<?php echo esc_attr( $type_key ); ?>" <?php selected( $v['type'], $type_key ); ?>><?php echo esc_html( $type_label ); ?></option>
									<?php endforeach; ?>
								</select>
								<?php if ( $is_edit ) : ?>
									<p class="description"><?php esc_html_e( 'The type cannot be changed once the field is created.', 'paco-live-search' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="querypress_prefix"><?php esc_html_e( 'Prefix', 'paco-live-search' ); ?></label></th>
							<td>
								<input type="text" name="querypress_prefix" id="querypress_prefix" class="small-text" maxlength="12" value="<?php echo esc_attr( $v['prefix'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. $', 'paco-live-search' ); ?>">
								<p class="description"><?php esc_html_e( 'Optional. Shown before the value, for example $.', 'paco-live-search' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="querypress_suffix"><?php esc_html_e( 'Suffix', 'paco-live-search' ); ?></label></th>
							<td>
								<input type="text" name="querypress_suffix" id="querypress_suffix" class="small-text" maxlength="12" value="<?php echo esc_attr( $v['suffix'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. €', 'paco-live-search' ); ?>">
								<p class="description"><?php esc_html_e( 'Optional. Shown after the value, for example €, m² or km.', 'paco-live-search' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Options', 'paco-live-search' ); ?></th>
							<td>
								<label><input type="checkbox" name="querypress_searchable" value="1" <?php checked( $v['searchable'] ); ?>> <?php esc_html_e( 'Searchable (included in the search box)', 'paco-live-search' ); ?></label><br>
								<label><input type="checkbox" name="querypress_filterable" value="1" <?php checked( $v['filterable'] ); ?>> <?php esc_html_e( 'Filterable (shown as a filter)', 'paco-live-search' ); ?></label><br>
								<label><input type="checkbox" name="querypress_show_in_card" value="1" <?php checked( $v['show_in_card'] ); ?>> <?php esc_html_e( 'Show in the results card', 'paco-live-search' ); ?></label>
							</td>
						</tr>
					</table>

					<p class="submit">
						<button type="submit" class="button button-primary">
							<?php echo $is_edit ? esc_html__( 'Update field', 'paco-live-search' ) : esc_html__( 'Save field', 'paco-live-search' ); ?>
						</button>
						<?php if ( $is_edit ) : ?>
							<a class="button" href="<?php echo esc_url( add_query_arg( 'page', self::PAGE_FIELDS, admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Cancel', 'paco-live-search' ); ?></a>
						<?php endif; ?>
					</p>
				</form>
			</div>

			<div class="card" style="max-width:100%;margin-top:20px;">
				<h2><?php esc_html_e( 'Existing fields', 'paco-live-search' ); ?></h2>

				<?php if ( empty( $fields ) ) : ?>
					<p><?php esc_html_e( 'You have not created any fields yet.', 'paco-live-search' ); ?></p>
				<?php else : ?>
					<div style="overflow-x:auto;">
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Key', 'paco-live-search' ); ?></th>
									<th><?php esc_html_e( 'Label', 'paco-live-search' ); ?></th>
									<th><?php esc_html_e( 'Type', 'paco-live-search' ); ?></th>
									<th><?php esc_html_e( 'Searchable', 'paco-live-search' ); ?></th>
									<th><?php esc_html_e( 'Filterable', 'paco-live-search' ); ?></th>
									<th><?php esc_html_e( 'In card', 'paco-live-search' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'paco-live-search' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								foreach ( $fields as $field ) :
									if ( empty( $field['key'] ) ) {
										continue;
									}

									$edit_url = add_query_arg(
										array(
											'page' => self::PAGE_FIELDS,
											'edit' => $field['key'],
										),
										admin_url( 'admin.php' )
									);

									$delete_url = wp_nonce_url(
										add_query_arg(
											array(
												'action' => 'querypress_delete_field',
												'key'    => $field['key'],
											),
											admin_url( 'admin-post.php' )
										),
										'querypress_delete_field_' . $field['key']
									);

									$type_name = isset( $field['type'], $types[ $field['type'] ] ) ? $types[ $field['type'] ] : ( isset( $field['type'] ) ? $field['type'] : '' );
									?>
									<tr>
										<td><code><?php echo esc_html( $field['key'] ); ?></code></td>
										<td><?php echo esc_html( isset( $field['label'] ) ? $field['label'] : '' ); ?></td>
										<td><?php echo esc_html( $type_name ); ?></td>
										<td><?php echo ! empty( $field['searchable'] ) ? esc_html__( 'Yes', 'paco-live-search' ) : esc_html__( 'No', 'paco-live-search' ); ?></td>
										<td><?php echo ! empty( $field['filterable'] ) ? esc_html__( 'Yes', 'paco-live-search' ) : esc_html__( 'No', 'paco-live-search' ); ?></td>
										<td><?php echo ! empty( $field['show_in_card'] ) ? esc_html__( 'Yes', 'paco-live-search' ) : esc_html__( 'No', 'paco-live-search' ); ?></td>
										<td>
											<a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'paco-live-search' ); ?></a>
											|
											<a href="<?php echo esc_url( $delete_url ); ?>" style="color:#b32d2e;" onclick="return confirm('<?php echo esc_js( __( 'Delete this field? Values already saved in your records are kept, but will no longer be shown.', 'paco-live-search' ) ); ?>');"><?php esc_html_e( 'Delete', 'paco-live-search' ); ?></a>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$defaults  = QueryPress_Plugin::get_defaults();
		$effective = QueryPress_Plugin::get_settings();

		// Raw saved values, so an empty text keeps following the (translatable) default.
		$raw = get_option( QueryPress_Plugin::OPTION_SETTINGS, array() );
		$raw = is_array( $raw ) ? $raw : array();

		$slug_value     = isset( $raw['slug'] ) ? $raw['slug'] : '';
		$singular_value = isset( $raw['label_singular'] ) ? $raw['label_singular'] : '';
		$plural_value   = isset( $raw['label_plural'] ) ? $raw['label_plural'] : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Search settings', 'paco-live-search' ); ?></h1>

			<?php self::render_notice(); ?>

			<div class="card" style="max-width:100%;margin-top:20px;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="querypress_save_settings">
					<?php wp_nonce_field( 'querypress_save_settings', 'querypress_nonce' ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="querypress_slug"><?php esc_html_e( 'URL base', 'paco-live-search' ); ?></label></th>
							<td>
								<input type="text" name="querypress_slug" id="querypress_slug" class="regular-text" value="<?php echo esc_attr( $slug_value ); ?>" placeholder="<?php echo esc_attr( $defaults['slug'] ); ?>">
								<p class="description">
									<?php esc_html_e( 'Your records will have URLs like:', 'paco-live-search' ); ?>
									<code><?php echo esc_html( trailingslashit( home_url() ) . $effective['slug'] . '/' ); ?>...</code>
								</p>
								<p class="description"><?php esc_html_e( 'Changing this once your site is live changes the URL of existing records. If search engines already know them, set up redirects.', 'paco-live-search' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="querypress_label_singular"><?php esc_html_e( 'Name of one record', 'paco-live-search' ); ?></label></th>
							<td>
								<input type="text" name="querypress_label_singular" id="querypress_label_singular" class="regular-text" value="<?php echo esc_attr( $singular_value ); ?>" placeholder="<?php echo esc_attr( $defaults['label_singular'] ); ?>">
								<p class="description"><?php esc_html_e( 'For example: Business, Product, Property.', 'paco-live-search' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="querypress_label_plural"><?php esc_html_e( 'Name of all records', 'paco-live-search' ); ?></label></th>
							<td>
								<input type="text" name="querypress_label_plural" id="querypress_label_plural" class="regular-text" value="<?php echo esc_attr( $plural_value ); ?>" placeholder="<?php echo esc_attr( $defaults['label_plural'] ); ?>">
								<p class="description"><?php esc_html_e( 'For example: Businesses, Products, Properties.', 'paco-live-search' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="querypress_per_page"><?php esc_html_e( 'Results per page', 'paco-live-search' ); ?></label></th>
							<td>
								<input type="number" name="querypress_per_page" id="querypress_per_page" min="1" max="100" value="<?php echo esc_attr( (int) $effective['results_per_page'] ); ?>" class="small-text">
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="querypress_results_page"><?php esc_html_e( 'Results page', 'paco-live-search' ); ?></label></th>
							<td>
								<?php
								wp_dropdown_pages(
									array(
										'name'             => 'querypress_results_page',
										'id'               => 'querypress_results_page',
										'selected'         => (int) $effective['results_page'],
										'show_option_none' => esc_html__( 'None', 'paco-live-search' ),
										'option_none_value' => '0',
									)
								);
								?>
								<p class="description"><?php esc_html_e( 'Optional. Where the Back to results link on a record page goes when the visitor arrives from outside your site, for example from a search engine.', 'paco-live-search' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Uninstall', 'paco-live-search' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="querypress_delete_data" value="1" <?php checked( (int) $effective['delete_data_on_uninstall'], 1 ); ?>>
									<?php esc_html_e( 'Delete all the plugin data when the plugin is deleted', 'paco-live-search' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'This removes your fields, settings and every record. Leave it unchecked to keep your content if you reinstall the plugin.', 'paco-live-search' ); ?></p>
							</td>
						</tr>
					</table>

					<p class="submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'paco-live-search' ); ?></button>
					</p>
				</form>
			</div>
		</div>
		<?php
	}
}