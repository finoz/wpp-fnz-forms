<?php
/**
 * Plugin Name:  FNZ Forms
 * Description:  Lightweight JSON-configured contact forms with email notification.
 * Version:      1.2.0
 * Requires PHP: 8.0
 * Requires at least: 6.0
 * Author:       Finoz
 * License:      MIT
 * Text Domain:  fnz-forms
 */

defined( 'ABSPATH' ) || exit;

// ── Constants ─────────────────────────────────────────────────────────────────

define( 'FNZ_FORMS_VERSION', '1.2.0' );
define( 'FNZ_FORMS_DIR',     plugin_dir_path( __FILE__ ) );
define( 'FNZ_FORMS_URL',     plugin_dir_url( __FILE__ ) );

/**
 * GitHub repo for auto-updates (owner/repo).
 * Set this once before publishing. Can be overridden per-site via
 * wp-config.php constant or the 'fnz_forms_github_repo' filter.
 */
define( 'FNZ_FORMS_GITHUB_REPO', 'finoz/wpp-fnz-forms' );

/**
 * Default config path: wp-content/fnz-forms-config.json
 * Stored OUTSIDE the plugin folder so it survives updates.
 * Override with the filter 'fnz_forms_config_path'.
 */
define( 'FNZ_FORMS_CONFIG', WP_CONTENT_DIR . '/fnz-forms-config.json' );

// ── Frontend styles ───────────────────────────────────────────────────────────

add_action( 'wp_enqueue_scripts', static function (): void {
	// A theme that styles the forms itself returns false from this filter.
	if ( ! apply_filters( 'fnz_forms_enqueue_style', true ) ) {
		return;
	}

	wp_enqueue_style(
		'fnz-forms',
		FNZ_FORMS_URL . 'assets/fnz-forms.css',
		[],
		FNZ_FORMS_VERSION
	);
} );

// ── Includes ──────────────────────────────────────────────────────────────────

require_once FNZ_FORMS_DIR . 'includes/renderer.php';
require_once FNZ_FORMS_DIR . 'includes/mailer.php';
require_once FNZ_FORMS_DIR . 'includes/updater.php';

if ( is_admin() ) {
	require_once FNZ_FORMS_DIR . 'includes/admin.php';
}

// ── Config loader ─────────────────────────────────────────────────────────────

/**
 * Load and return the full config array (static-cached).
 *
 * Priority: 1) wp_options (edited via admin UI)
 *           2) file at FNZ_FORMS_CONFIG (or filter override)
 *           3) bundled config-example.json
 *
 * The result goes through the 'fnz_forms_config' filter, so a theme or
 * plugin can add or change forms in code (and keep them under version control).
 */
function fnz_forms_config(): array {
	static $cfg = null;

	if ( null !== $cfg ) {
		return $cfg;
	}

	$cfg = fnz_forms_load_config();

	/**
	 * Filter the whole forms configuration.
	 *
	 * @param array $cfg  [ 'forms' => [ id => [...] ], 'strings' => [...] ]
	 */
	$filtered = apply_filters( 'fnz_forms_config', $cfg );
	$cfg      = is_array( $filtered ) ? $filtered : $cfg;

	return $cfg;
}

/**
 * Read the raw config from the database, a file or the bundled example.
 */
function fnz_forms_load_config(): array {

	// 1. Admin UI / wp_options takes priority.
	$from_db = get_option( 'fnz_forms_config' );
	if ( $from_db ) {
		$decoded = json_decode( $from_db, true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}
	}

	// 2. File on disk (default or filter override).
	$path = apply_filters( 'fnz_forms_config_path', FNZ_FORMS_CONFIG );
	if ( ! is_readable( $path ) ) {
		// 3. Bundled example as last resort.
		$path = FNZ_FORMS_DIR . 'config-example.json';
	}

	$decoded = json_decode( file_get_contents( $path ), true ); // phpcs:ignore

	return is_array( $decoded ) ? $decoded : [];
}


/**
 * Return a single form config by ID, or null if not found.
 */
function fnz_forms_get_form( string $id ): ?array {
	return fnz_forms_config()['forms'][ $id ] ?? null;
}

// ── Fixed strings (overridable per site or per form) ─────────────────────────

/**
 * Return a user-facing string that is not part of a field definition.
 *
 * Override in the config, globally ("strings": { "key": "..." }) or per form
 * (the same object inside the form). Keys:
 *   security_failed, form_not_found, required_missing (%s = field labels),
 *   network_error, field_required, field_invalid, yes, sent_via, context_heading,
 *   default_success, default_error
 */
function fnz_forms_string( string $key, array $form = [] ): string {

	static $defaults = [
		'security_failed'  => 'Security check failed.',
		'form_not_found'   => 'Form not found.',
		'required_missing' => 'Required fields missing: %s',
		'network_error'    => 'Network error. Please try again.',
		'field_required'   => 'This field is required.',
		'field_invalid'    => 'Please check this value.',
		'yes'              => 'Yes',
		'sent_via'         => 'Sent via FNZ Forms',
		'context_heading'  => 'Regarding',
		'default_success'  => 'Thank you! Your message has been sent.',
		'default_error'    => 'Something went wrong. Please try again.',
	];

	$global = fnz_forms_config()['strings'] ?? [];

	return (string) ( $form['strings'][ $key ] ?? $global[ $key ] ?? $defaults[ $key ] ?? '' );
}

// ── Context (what the request is about) ──────────────────────────────────────

/**
 * Resolve the context sent by the browser ({ type, id }) into trusted data.
 *
 * The browser only sends a type and an ID. The label, URL and extra lines come
 * from the 'fnz_forms_context' filter, which the theme implements, so nothing the
 * visitor types can end up in the "regarding" part of the email.
 *
 * @return array{label:string,url:string,lines:array<string,string>}|array{}
 */
function fnz_forms_resolve_context( mixed $raw, string $form_id, array $form ): array {

	if ( ! is_array( $raw ) ) {
		return [];
	}

	$ctx = [
		'type' => sanitize_key( $raw['type'] ?? '' ),
		'id'   => absint( $raw['id'] ?? 0 ),
	];

	if ( '' === $ctx['type'] ) {
		return [];
	}

	/**
	 * Resolve a context.
	 *
	 * @param array|null $resolved  null, or [ 'label' => string, 'url' => string, 'lines' => [ label => value ] ]
	 * @param array      $ctx       [ 'type' => string, 'id' => int ]
	 * @param string     $form_id
	 * @param array      $form
	 */
	$resolved = apply_filters( 'fnz_forms_context', null, $ctx, $form_id, $form );

	if ( ! is_array( $resolved ) ) {
		return [];
	}

	$lines = [];
	foreach ( (array) ( $resolved['lines'] ?? [] ) as $label => $value ) {
		$lines[ sanitize_text_field( (string) $label ) ] = sanitize_text_field( (string) $value );
	}

	return [
		'label' => sanitize_text_field( $resolved['label'] ?? '' ),
		'url'   => esc_url_raw( $resolved['url'] ?? '' ),
		'lines' => $lines,
	];
}

// ── Shortcode: [fnz_form id="my_form"] ───────────────────────────────────────

add_shortcode( 'fnz_form', static function ( array $atts ): string {

	$atts = shortcode_atts( [ 'id' => '' ], $atts, 'fnz_form' );

	if ( '' === $atts['id'] ) {
		return '<!-- [fnz_form] missing id attribute -->';
	}

	$form = fnz_forms_get_form( $atts['id'] );

	if ( ! $form ) {
		return sprintf(
			'<!-- [fnz_form] form "%s" not found in config -->',
			esc_html( $atts['id'] )
		);
	}

	// Print the JS handler once, in the footer.
	add_action( 'wp_footer', 'fnz_forms_print_script', 20 );

	return fnz_render_form( $atts['id'], $form );
} );

// ── REST API endpoint ─────────────────────────────────────────────────────────

add_action( 'rest_api_init', static function (): void {

	register_rest_route( 'fnz-forms/v1', '/submit', [
		'methods'             => WP_REST_Server::CREATABLE,
		'callback'            => 'fnz_forms_handle_submit',
		'permission_callback' => '__return_true', // public endpoint – security via nonce
	] );

	// Lightweight endpoint that returns a fresh nonce (cache-busting).
	register_rest_route( 'fnz-forms/v1', '/nonce', [
		'methods'             => WP_REST_Server::READABLE,
		'callback'            => static fn() => new WP_REST_Response(
			[ 'nonce' => wp_create_nonce( 'fnz_submit' ) ]
		),
		'permission_callback' => '__return_true',
	] );
} );

/**
 * Handle a form submission via the REST API.
 */
function fnz_forms_handle_submit( WP_REST_Request $req ): WP_REST_Response {

	// ── 1. Nonce verification ─────────────────────────────────────────────────
	if ( ! wp_verify_nonce( $req->get_header( 'X-FNZ-Nonce' ), 'fnz_submit' ) ) {
		return new WP_REST_Response(
			[ 'success' => false, 'message' => fnz_forms_string( 'security_failed' ) ],
			403
		);
	}

	// ── 2. Resolve form ───────────────────────────────────────────────────────
	$params  = $req->get_json_params() ?? [];
	$form_id = sanitize_key( $params['form_id'] ?? '' );
	$form    = fnz_forms_get_form( $form_id );

	if ( ! $form ) {
		return new WP_REST_Response(
			[ 'success' => false, 'message' => fnz_forms_string( 'form_not_found' ) ],
			404
		);
	}

	// ── 3. Honeypot check (silent pass to not reveal detection) ───────────────
	if ( ! empty( $params[ '_hp_' . $form_id ] ) ) {
		return new WP_REST_Response(
			[ 'success' => true, 'message' => $form['success_message'] ?? 'Thank you!' ]
		);
	}

	// ── 4. Validate & sanitize fields ─────────────────────────────────────────
	$data   = [];
	$errors = [];

	foreach ( ( $form['fields'] ?? FNZ_DEFAULT_FIELDS ) as $field ) {
		$type = $field['type'] ?? 'text';

		// Static text, nothing to submit.
		if ( 'note' === $type ) {
			continue;
		}

		$key   = $form_id . '_' . $field['id'];
		$raw   = $params[ $key ] ?? '';
		$label = $field['label'] ?? $field['id'];

		$value = match ( $type ) {
			'email'    => sanitize_email( $raw ),
			'number'   => is_numeric( $raw ) ? $raw : '',
			'textarea' => sanitize_textarea_field( $raw ),
			'checkbox' => ! empty( $raw ) ? '1' : '0',
			'hidden'   => ( 'page_url' === ( $field['source'] ?? '' ) ) ? esc_url_raw( $raw ) : sanitize_text_field( $raw ),
			default    => sanitize_text_field( $raw ),
		};

		$is_empty = ( 'checkbox' === $type ) ? ( '1' !== $value ) : ( '' === $value );

		if ( ! empty( $field['required'] ) && $is_empty ) {
			$errors[] = $label;
		}

		$data[ $field['id'] ] = [ 'label' => $label, 'value' => $value ];
	}

	if ( $errors ) {
		return new WP_REST_Response( [
			'success' => false,
			'message' => sprintf(
				fnz_forms_string( 'required_missing', $form ),
				implode( ', ', $errors )
			),
		], 422 );
	}

	// ── 5. Context ────────────────────────────────────────────────────────────
	$context = fnz_forms_resolve_context( $params['context'] ?? null, $form_id, $form );

	// ── 6. Send mail ──────────────────────────────────────────────────────────
	$sent    = fnz_send_mail( $form, $form_id, $data, $context );
	$message = $sent
		? ( $form['success_message'] ?? fnz_forms_string( 'default_success', $form ) )
		: ( $form['error_message']   ?? fnz_forms_string( 'default_error', $form ) );

	return new WP_REST_Response( [ 'success' => $sent, 'message' => $message ], $sent ? 200 : 500 );
}

// ── Footer JS (printed only when a form shortcode is on the page) ─────────────

function fnz_forms_print_script(): void {

	$nonce_endpoint  = esc_js( rest_url( 'fnz-forms/v1/nonce' ) );
	$submit_endpoint = esc_js( rest_url( 'fnz-forms/v1/submit' ) );
	$initial_nonce   = esc_js( wp_create_nonce( 'fnz_submit' ) );
	$network_error   = wp_json_encode( fnz_forms_string( 'network_error' ) );
	$field_messages  = wp_json_encode( [
		'required' => fnz_forms_string( 'field_required' ),
		'invalid'  => fnz_forms_string( 'field_invalid' ),
	] );

	?>
	<script>
	(function () {
		'use strict';

		const SUBMIT_URL    = '<?php echo $submit_endpoint; ?>';
		const NONCE_URL     = '<?php echo $nonce_endpoint; ?>';
		const NETWORK_ERROR = <?php echo $network_error; ?>;
		const FIELD_MESSAGES = <?php echo $field_messages; ?>;
		let   currentNonce  = '<?php echo $initial_nonce; ?>';

		/** Refresh nonce from server (handles full-page-cache scenarios). */
		async function freshNonce() {
			try {
				const r = await fetch( NONCE_URL, { credentials: 'same-origin' } );
				const j = await r.json();
				if ( j.nonce ) currentNonce = j.nonce;
			} catch (_) { /* keep existing nonce */ }
		}

		/** Display feedback message below the form. */
		function showMessage( form, text, success ) {
			let el = form.querySelector( '.fnz-message' );
			if ( ! el ) {
				el = document.createElement( 'p' );
				el.className = 'fnz-message';
				form.appendChild( el );
			}
			el.textContent          = text;
			el.dataset.fnzSuccess   = success ? '1' : '0';
		}

		/** Show or clear the error of one field (.fnz-error after the field, aria-invalid on it). */
		function setFieldError( field, text ) {
			const group = field.closest( '.form-group' );
			let   el    = group && group.querySelector( '.fnz-error' );

			if ( ! text ) {
				field.removeAttribute( 'aria-invalid' );
				field.removeAttribute( 'aria-describedby' );
				if ( el ) el.remove();
				return;
			}

			if ( ! el && group ) {
				el = document.createElement( 'p' );
				el.className = 'fnz-error';
				el.id        = field.id + '_error';
				group.appendChild( el );
			}
			field.setAttribute( 'aria-invalid', 'true' );
			if ( el ) {
				el.textContent = text;
				field.setAttribute( 'aria-describedby', el.id );
			}
		}

		/** Native constraint validation (the form is novalidate): messages inline, focus on the first invalid field. */
		function validate( form ) {
			let first = null;

			form.querySelectorAll( 'input, textarea, select' ).forEach( function ( field ) {
				if ( field.type === 'hidden' || field.willValidate === false ) return;

				const v = field.validity;
				setFieldError( field, v.valid ? '' : ( v.valueMissing ? FIELD_MESSAGES.required : FIELD_MESSAGES.invalid ) );
				if ( ! v.valid && ! first ) first = field;
			} );

			if ( first ) first.focus();
			return ! first;
		}

		/** Tell the page what happened: fnz-forms:success / fnz-forms:error (bubbles from the form). */
		function emit( form, name, detail ) {
			form.dispatchEvent( new CustomEvent( 'fnz-forms:' + name, { bubbles: true, detail: detail } ) );
		}

		document.querySelectorAll( '.fnz-form' ).forEach( function ( form ) {

			// Clear a field's error as soon as the visitor fixes it.
			form.addEventListener( 'input', function ( e ) {
				if ( e.target.getAttribute && e.target.getAttribute( 'aria-invalid' ) && e.target.validity.valid ) {
					setFieldError( e.target, '' );
				}
			} );

			form.addEventListener( 'submit', async function ( e ) {
				e.preventDefault();

				if ( ! validate( form ) ) {
					emit( form, 'invalid', {} );
					return;
				}

				const btn = form.querySelector( '[type="submit"]' );
				if ( btn ) btn.disabled = true;

				// Refresh nonce before each submit (safe with caching).
				await freshNonce();

				// Starting page: filled now, so it is right even on cached pages.
				form.querySelectorAll( '[data-fnz-source="page_url"]' ).forEach( function ( el ) {
					el.value = window.location.href;
				} );

				// Build payload from FormData.
				const fd   = new FormData( form );
				const body = { form_id: form.dataset.fnzId };
				fd.forEach( function ( v, k ) { body[ k ] = v; } );

				// Context set by the page (data-fnz-context='{"type":"...","id":123}').
				if ( form.dataset.fnzContext ) {
					try { body.context = JSON.parse( form.dataset.fnzContext ); } catch (_) { /* ignore */ }
				}

				// Unchecked checkboxes are absent from FormData – mark them empty.
				form.querySelectorAll( 'input[type="checkbox"]' ).forEach( function ( cb ) {
					if ( ! cb.checked ) body[ cb.name ] = '';
				} );

				try {
					const res  = await fetch( SUBMIT_URL, {
						method:  'POST',
						headers: {
							'Content-Type': 'application/json',
							'X-FNZ-Nonce':  currentNonce,
						},
						body: JSON.stringify( body ),
					} );

					const json = await res.json();
					showMessage( form, json.message, json.success );
					emit( form, json.success ? 'success' : 'error', { message: json.message } );

					if ( json.success ) {
						form.reset();
					}
				} catch ( err ) {
					showMessage( form, NETWORK_ERROR, false );
					emit( form, 'error', { message: NETWORK_ERROR } );
				} finally {
					if ( btn ) btn.disabled = false;
				}
			} );
		} );
	})();
	</script>
	<?php
}
