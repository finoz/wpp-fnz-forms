<?php
/**
 * FNZ Forms – Mailer
 *
 * Handles email sending via wp_mail() and optional SMTP configuration.
 *
 * SMTP priority (first match wins):
 *   1. wp-config.php constants  (FNZ_SMTP_HOST, FNZ_SMTP_PORT, …)
 *   2. Admin UI settings        (stored in wp_options as 'fnz_smtp_config')
 *   3. No SMTP → wp_mail() uses PHP mail() as-is
 *
 * Recipients (first match wins):
 *   1. FNZ_FORMS_REDIRECT_TO constant / 'fnz_forms_redirect_to' filter (test mode: everything goes there)
 *   2. Admin UI override per form (wp_options 'fnz_forms_recipients')
 *   3. "to" in the form configuration
 */

defined( 'ABSPATH' ) || exit;

// ── SMTP configuration via constants or Admin UI ──────────────────────────────

add_action( 'phpmailer_init', static function ( PHPMailer\PHPMailer\PHPMailer $mailer ): void {

	// 1. wp-config.php constants take priority.
	if ( defined( 'FNZ_SMTP_HOST' ) ) {
		$host = FNZ_SMTP_HOST;
		$port = defined( 'FNZ_SMTP_PORT' )       ? (int) FNZ_SMTP_PORT       : 587;
		$enc  = defined( 'FNZ_SMTP_ENCRYPTION' ) ? FNZ_SMTP_ENCRYPTION       : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
		$user = defined( 'FNZ_SMTP_USERNAME' )   ? FNZ_SMTP_USERNAME         : '';
		$pass = defined( 'FNZ_SMTP_PASSWORD' )   ? FNZ_SMTP_PASSWORD         : '';
	} else {
		// 2. Admin UI (wp_options).
		$opt  = get_option( 'fnz_smtp_config', [] );
		$host = $opt['host']     ?? '';
		if ( empty( $host ) ) return; // Nothing configured.
		$port = isset( $opt['port'] )     ? (int) $opt['port']     : 587;
		$enc  = $opt['encryption']        ?? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
		$user = $opt['username']          ?? '';
		$pass = $opt['password']          ?? '';
	}

	$mailer->isSMTP();
	$mailer->Host       = $host;
	$mailer->Port       = $port;
	$mailer->SMTPSecure = $enc;
	$mailer->SMTPAuth   = true;
	$mailer->Username   = $user;
	$mailer->Password   = $pass;
} );

// ── Recipients ────────────────────────────────────────────────────────────────

/**
 * Normalise "a@x.it, b@x.it" into a clean comma-separated list of valid addresses.
 */
function fnz_forms_clean_addresses( string $raw ): string {
	$list = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $raw ) ) ) );
	return implode( ',', $list );
}

/**
 * Where a form is delivered: the admin override for that form, else "to" from the config.
 */
function fnz_forms_recipient( string $form_id, array $form ): string {

	$overrides = get_option( 'fnz_forms_recipients', [] );
	$raw       = ! empty( $overrides[ $form_id ] ) ? (string) $overrides[ $form_id ] : (string) ( $form['to'] ?? '' );
	$to        = fnz_forms_clean_addresses( $raw );

	/**
	 * Filter the recipient(s) of a form.
	 *
	 * @param string $to       Comma-separated addresses.
	 * @param string $form_id
	 * @param array  $form
	 */
	return (string) apply_filters( 'fnz_forms_recipient', $to, $form_id, $form );
}

/**
 * Test mode: when set, every email goes to this address instead of the real recipient.
 * Define FNZ_FORMS_REDIRECT_TO in wp-config.php on staging.
 */
function fnz_forms_redirect_to(): string {
	$to = defined( 'FNZ_FORMS_REDIRECT_TO' ) ? (string) FNZ_FORMS_REDIRECT_TO : '';
	return fnz_forms_clean_addresses( (string) apply_filters( 'fnz_forms_redirect_to', $to ) );
}

// ── Main send function ────────────────────────────────────────────────────────

/**
 * Build and dispatch the notification email.
 *
 * @param array  $form    Form config array.
 * @param string $form_id Form ID (used in fallback subject).
 * @param array  $data    Sanitized field data:
 *                        [ 'field_id' => [ 'label' => '...', 'value' => '...' ] ]
 * @param array  $context Resolved context (see fnz_forms_resolve_context()), may be empty.
 *
 * @return bool  True on success, false on failure.
 */
function fnz_send_mail( array $form, string $form_id, array $data, array $context = [] ): bool {

	$intended = fnz_forms_recipient( $form_id, $form );

	if ( empty( $intended ) ) {
		// Misconfigured form – log and bail.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( "[FNZ Forms] form '{$form_id}' has no recipient configured." ); // phpcs:ignore
		}
		return false;
	}

	$redirect = fnz_forms_redirect_to();
	$to       = $redirect ?: $intended;

	$from_email = sanitize_email( $form['from_email'] ?? get_bloginfo( 'admin_email' ) );
	$from_name  = sanitize_text_field( $form['from_name'] ?? get_bloginfo( 'name' ) );

	// {context} in the subject is the resolved label of the context, if any.
	$tokens            = $data;
	$tokens['context'] = [ 'label' => 'context', 'value' => $context['label'] ?? '' ];

	$subject = fnz_interpolate( $form['subject'] ?? "New form submission: {$form_id}", $tokens );
	$body    = fnz_build_body( $data, $context, $form, $redirect ? $intended : '' );

	if ( $redirect ) {
		$subject = '[TEST] ' . $subject;
	}

	$headers = [
		'Content-Type: text/plain; charset=UTF-8',
		sprintf( 'From: %s <%s>', $from_name, $from_email ),
	];

	// Set Reply-To to the submitter's email if an 'email' field exists.
	$reply_to = fnz_find_email_value( $data );
	if ( $reply_to ) {
		$headers[] = 'Reply-To: ' . $reply_to;
	}

	/** Last chance to change the message. */
	$subject = (string) apply_filters( 'fnz_forms_mail_subject', $subject, $form_id, $data, $context );
	$body    = (string) apply_filters( 'fnz_forms_mail_body',    $body,    $form_id, $data, $context );
	$headers = (array)  apply_filters( 'fnz_forms_mail_headers', $headers, $form_id, $data, $context );

	$sent = wp_mail( $to, $subject, $body, $headers );

	if ( $sent ) {
		/**
		 * Fires after the notification was handed to wp_mail().
		 *
		 * @param string $form_id
		 * @param array  $data
		 * @param array  $context
		 */
		do_action( 'fnz_forms_sent', $form_id, $data, $context );
	}

	return $sent;
}

// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Replace {field_id} tokens in a string with their submitted values.
 * Example subject: "Contact from {firstname} – {email}"
 * New lines are removed so a value can never add a header.
 */
function fnz_interpolate( string $tpl, array $data ): string {
	foreach ( $data as $id => $field ) {
		$tpl = str_replace( '{' . $id . '}', str_replace( [ "\r", "\n" ], ' ', (string) $field['value'] ), $tpl );
	}
	return $tpl;
}

/**
 * Build a plain-text email body from the submitted fields.
 *
 * @param array  $data     Sanitized field data.
 * @param array  $context  Resolved context, may be empty.
 * @param array  $form     Form config (for overridable strings).
 * @param string $intended The real recipient, only in test mode (so it is not lost).
 */
function fnz_build_body( array $data, array $context = [], array $form = [], string $intended = '' ): string {
	$lines = [];

	if ( $intended ) {
		$lines[] = '[TEST] ' . $intended;
		$lines[] = '';
	}

	foreach ( $data as $field ) {
		$value   = ( '1' === $field['value'] ) ? fnz_forms_string( 'yes', $form ) : $field['value'];
		$lines[] = $field['label'] . ': ' . $value;
	}

	if ( $context ) {
		$lines[] = '';
		$lines[] = fnz_forms_string( 'context_heading', $form ) . ': ' . ( $context['label'] ?? '' );
		if ( ! empty( $context['url'] ) ) {
			$lines[] = $context['url'];
		}
		foreach ( (array) ( $context['lines'] ?? [] ) as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
	}

	$lines[] = '';
	$lines[] = '---';
	$lines[] = fnz_forms_string( 'sent_via', $form ) . ' (' . home_url() . ')';
	return implode( "\n", $lines );
}

/**
 * Return the first field value that looks like an email address, or empty string.
 */
function fnz_find_email_value( array $data ): string {
	if ( isset( $data['email']['value'] ) && is_email( $data['email']['value'] ) ) {
		return $data['email']['value'];
	}
	// Fallback: scan all values.
	foreach ( $data as $field ) {
		if ( is_email( $field['value'] ) ) {
			return $field['value'];
		}
	}
	return '';
}
