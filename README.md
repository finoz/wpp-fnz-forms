# FNZ Forms

Lightweight WordPress plugin that renders configurable contact forms and sends submissions by email.

**Zero external dependencies** — no jQuery, no extra plugins, no composer packages. Uses only WordPress core + PHPMailer (already bundled in WP). PHP 8.0+, WP 6.0+.

---

## Quick start

1. Upload `fnz-forms/` to `wp-content/plugins/` and activate.
2. Go to **Settings → FNZ Forms** and paste your JSON config.
3. Add the shortcode to any page: `[fnz_form id="contact"]`
4. Configure SMTP in the same settings page so emails actually arrive.

---

## Shortcode

```
[fnz_form id="your_form_id"]
```

The `id` must match a key in the `forms` object of your config.

---

## Form configuration (JSON)

The full config lives in **Settings → FNZ Forms → Form configuration** (stored in the database). Alternatively you can place a file at `wp-content/fnz-forms-config.json` — but the admin UI always takes priority.

### Minimal example

```json
{
  "forms": {
    "contact": {
      "to": "info@example.com",
      "from_email": "noreply@example.com",
      "from_name": "My Website",
      "subject": "New contact from {email}",
      "fields": [
        { "id": "firstname", "type": "text",     "label": "First name", "required": true },
        { "id": "email",     "type": "email",    "label": "Email",      "required": true },
        { "id": "message",   "type": "textarea", "label": "Message",    "required": true }
      ]
    }
  }
}
```

### Form-level keys

| Key               | Required | Default                     | Description                                      |
|-------------------|----------|-----------------------------|--------------------------------------------------|
| `to`              | **yes**  | —                           | Recipient email address                          |
| `from_email`      | no       | Site admin email            | Sender address                                   |
| `from_name`       | no       | Site name                   | Sender display name                              |
| `subject`         | no       | `"New form submission: id"` | Supports `{field_id}` tokens (see below)         |
| `submit_label`    | no       | `"Submit"`                  | Submit button text                               |
| `success_message` | no       | `"Thank you! …"`            | Shown to user on success                         |
| `error_message`   | no       | `"Something went wrong. …"` | Shown if wp_mail() fails                         |
| `fields`          | no       | firstname, lastname, email, message | Array of field objects                 |

### Subject tokens

Use `{field_id}` in the `subject` string to inject submitted values:

```json
"subject": "Contact from {firstname} {lastname} – {email}"
```

### Field object keys

| Key           | Required | Default      | Description                                        |
|---------------|----------|--------------|----------------------------------------------------|
| `id`          | **yes**  | —            | Unique within the form; becomes the input `name`   |
| `type`        | **yes**  | —            | See field types below                              |
| `label`       | no       | same as `id` | Visible label text                                 |
| `placeholder` | no       | `""`         | Input placeholder (not used for select / radio)    |
| `required`    | no       | `false`      | HTML `required` + server-side validation           |
| `options`     | no       | —            | Required for `select` and `radio` types            |

### Field types

| Type       | HTML element                    | Notes                                             |
|------------|---------------------------------|---------------------------------------------------|
| `text`     | `<input type="text">`           |                                                   |
| `email`    | `<input type="email">`          | Validated as email server-side                    |
| `number`   | `<input type="number">`         | Non-numeric values rejected server-side           |
| `textarea` | `<textarea>`                    |                                                   |
| `select`   | `<select>`                      | Requires `options` array                          |
| `radio`    | `<input type="radio">`          | Group; requires `options` array                   |
| `checkbox` | `<input type="checkbox">`       | Single checkbox; value in email is `Yes` / blank  |

**`options` format** (for `select` and `radio`):

```json
"options": [
  { "value": "tech",   "label": "Technology" },
  { "value": "design", "label": "Design" }
]
```

---

## Generated HTML

The plugin loads a small stylesheet (`assets/fnz-forms.css`). A theme that styles the forms itself turns it off with `add_filter( 'fnz_forms_enqueue_style', '__return_false' );`.

```html
<!-- text / email / number -->
<div class="form-group">
  <input type="text" id="contact_firstname" name="contact_firstname" value="" placeholder="…" required>
  <label for="contact_firstname">First name</label>
</div>

<!-- textarea -->
<div class="form-group">
  <textarea id="contact_message" name="contact_message" placeholder="…" required></textarea>
  <label for="contact_message">Message</label>
</div>

<!-- select -->
<div class="form-group">
  <select id="contact_topic" name="contact_topic">
    <option value="">Topic of interest</option>
    <option value="tech">Technology</option>
  </select>
  <label for="contact_topic">Topic of interest</label>
</div>

<!-- checkbox -->
<div class="form-group form-group--boolean">
  <label for="contact_privacy">
    <input type="checkbox" id="contact_privacy" name="contact_privacy" required>
    <span>I accept the privacy policy.</span>
  </label>
</div>

<!-- radio group -->
<div class="form-group form-group--radio" role="group" aria-label="Format">
  <span class="form-group__legend">Format</span>
  <label for="contact_format_0">
    <input type="radio" id="contact_format_0" name="contact_format" value="weekly" required>
    <span>Weekly digest</span>
  </label>
</div>
```

Note: `<label>` is placed **after** the input for text-like fields (to enable the CSS floating-label pattern), and **wraps** the input for boolean fields (checkbox / radio).

---

## SMTP

### Why PHP mail() often doesn't work

WordPress sends email via PHP's `mail()` by default. On most modern hosting and with all major providers (Gmail, Outlook, etc.) these emails are **blocked or spam-flagged** because the server IP is not authorised to send for your domain (SPF/DKIM fail). This is not a plugin problem — it affects the whole WordPress installation.

### Configure SMTP

Go to **Settings → FNZ Forms → SMTP settings** and fill in the credentials from your mail provider.

Recommended services with a free tier:

| Service               | Free tier      | Notes                       |
|-----------------------|----------------|-----------------------------|
| Brevo (ex-Sendinblue) | 300 emails/day | Easiest setup, recommended  |
| Mailgun               | 100 emails/day | Developer-friendly          |
| SendGrid              | 100 emails/day | Widely used                 |
| Gmail SMTP            | Personal use   | Requires an App Password    |

### Alternative: wp-config.php constants

If you prefer to keep credentials out of the database, add these lines to `wp-config.php` **above** `/* That's all, stop editing! */`:

```php
define( 'FNZ_SMTP_HOST',       'smtp.brevo.com' );
define( 'FNZ_SMTP_PORT',        587 );
define( 'FNZ_SMTP_ENCRYPTION', 'tls' ); // 'tls' (port 587) or 'ssl' (port 465)
define( 'FNZ_SMTP_USERNAME',   'your_login@example.com' );
define( 'FNZ_SMTP_PASSWORD',   'your_smtp_password' );
```

### Priority / fallback order

```
wp-config.php constants  ←  always wins if defined
        ↓
Admin UI (wp_options)    ←  used when no constants are set
        ↓
No SMTP                  ←  falls back to PHP mail() (unreliable)
```

The two methods can coexist on the same site: constants are useful on production servers where `wp-config.php` is managed by the dev team, while the Admin UI is more convenient for client-managed sites.

---

## Hidden fields, notes, context and hooks (1.2)

Everything here is optional: forms written for 1.1 work unchanged.

### More field types and keys

| Type / key        | Description                                                                                       |
|-------------------|---------------------------------------------------------------------------------------------------|
| `hidden`          | `<input type="hidden">`. With `"source": "page_url"` the script fills it with the current address at submit time (safe with caching). |
| `note`            | Static text, no input. `"html"` may contain links, `<strong>`, `<em>`, `<br>`; `{privacy_url}` and `{home_url}` are replaced. |
| `value`           | Initial value of a field.                                                                         |
| `readonly`        | Renders `readonly` on `text`, `email`, `number` and `textarea`.                                   |

### Context: what the request is about

The page sets `data-fnz-context='{"type":"prodotto","id":123}'` on the form before it is submitted. The browser only sends the type and the ID; the plugin asks the theme to resolve them, so the visitor cannot change what appears as "regarding" in the email:

```php
add_filter( 'fnz_forms_context', function ( $resolved, array $ctx, string $form_id, array $form ) {
	if ( 'prodotto' !== $ctx['type'] ) return $resolved;
	return [
		'label' => get_the_title( $ctx['id'] ),
		'url'   => get_permalink( $ctx['id'] ),
		'lines' => [ 'Codice' => get_post_meta( $ctx['id'], 'codice', true ) ],
	];
}, 10, 4 );
```

The email gets a "Regarding" block, and `{context}` in the `subject` is replaced with the label.

### Recipients and test mode

Settings > FNZ Forms > Recipients lets an administrator set the delivery address of each form without touching the JSON (several addresses: comma-separated). Empty = the `to` address in the configuration.

On staging, define in `wp-config.php`:

```php
define( 'FNZ_FORMS_REDIRECT_TO', 'you@example.com' );
```

Every email then goes to that address only, the subject starts with `[TEST]` and the body shows the real recipient.

### Fixed strings

Messages that are not part of a field can be translated or reworded in the configuration, globally or per form:

```json
{
  "strings": {
    "security_failed":  "Controllo di sicurezza non superato.",
    "required_missing": "Campi obbligatori mancanti: %s",
    "network_error":    "Errore di rete. Riprova.",
    "field_required":    "Campo obbligatorio.",
    "field_invalid":     "Controlla questo valore.",
    "yes":              "Sì",
    "context_heading":  "Riferito a",
    "sent_via":         "Inviato dal sito"
  },
  "forms": { }
}
```

### Filters, actions and events

| Name                         | Kind    | Purpose                                                                 |
|------------------------------|---------|-------------------------------------------------------------------------|
| `fnz_forms_config`           | filter  | Add or change forms in code (final say over database and file)          |
| `fnz_forms_context`          | filter  | Resolve the context (see above)                                         |
| `fnz_forms_recipient`        | filter  | Change the recipient(s) of a form                                       |
| `fnz_forms_redirect_to`      | filter  | Same as the `FNZ_FORMS_REDIRECT_TO` constant                            |
| `fnz_forms_mail_subject`, `fnz_forms_mail_body`, `fnz_forms_mail_headers` | filter | Last change to the email |
| `fnz_forms_enqueue_style`    | filter  | Return `false` to skip the plugin stylesheet                            |
| `fnz_forms_sent`             | action  | After the email was handed to `wp_mail()`                               |
| `fnz-forms:success`, `fnz-forms:error` | JS event | Dispatched on the form (bubbles), `detail.message` holds the text |
| `fnz-forms:invalid`          | JS event | Submit stopped by client-side validation                                |

### Inline validation

The form keeps `novalidate`: on submit the script checks every field with the browser's constraint validation (`required`, `type="email"`, ...), adds a `<p class="fnz-error" id="{field_id}_error">` inside the field's `.form-group`, sets `aria-invalid="true"` and `aria-describedby` on the field, and focuses the first invalid one. The error disappears as soon as the field becomes valid. Messages: strings `field_required` and `field_invalid`. Style `.fnz-error` and `[aria-invalid="true"]` in the theme.

---

## Security

### JSON config file (if using file-based config)

If you use a `wp-content/fnz-forms-config.json` file instead of the Admin UI, protect it from direct browser access.

**Apache** — add to `wp-content/.htaccess`:

```apache
<Files "fnz-forms-config.json">
  Require all denied
</Files>
```

**Nginx** — add to the server block:

```nginx
location = /wp-content/fnz-forms-config.json {
    deny all;
}
```

Or move the file above the webroot and point to it via filter:

```php
// In functions.php or a mu-plugin:
add_filter( 'fnz_forms_config_path', fn() => ABSPATH . '../fnz-forms-config.json' );
```

### Submission security

- Every REST request is verified with a WordPress nonce. The nonce is refreshed from the server before each submit, so full-page caching doesn't break the form.
- A hidden honeypot field silently discards bot submissions.
- All field values are sanitised and validated server-side regardless of client-side HTML validation.

### JavaScript

The form uses the Fetch API (vanilla JS, no jQuery). JavaScript is required — there is no server-side no-JS fallback.

---

## Auto-updates from GitHub

The plugin checks its own GitHub repository for new releases and shows the standard WordPress update notification — no extra configuration needed.

**One-time setup** (before you publish the plugin): open `fnz-forms.php` and set the repo slug:

```php
define( 'FNZ_FORMS_GITHUB_REPO', 'finoz/wpp-fnz-forms' );
```

After that, the update flow is: bump `Version:` in `fnz-forms.php` → create a GitHub release with a matching tag (e.g. `v1.1.0`) → WordPress detects the new version within 12 hours and shows the update notification → one-click update from Dashboard → Updates.

**Private repos** — add a token with `contents:read` scope in `wp-config.php`:

```php
define( 'FNZ_FORMS_GITHUB_TOKEN', 'ghp_xxxxxxxxxxxx' );
```

**Forks** — point to a different repo without touching plugin code:

```php
add_filter( 'fnz_forms_github_repo', fn() => 'other-user/my-fork' );
```

---

## Advanced

### Override config file path

```php
add_filter( 'fnz_forms_config_path', fn() => '/var/secrets/my-forms.json' );
```

---

## Changelog

### 1.2.0
- Field types `hidden` and `note`; keys `value` and `readonly`.
- Context resolved on the server (`data-fnz-context`, `fnz_forms_context`, `{context}` in the subject).
- Per-form recipients in the admin; `FNZ_FORMS_REDIRECT_TO` test mode.
- Fixed strings overridable through `strings` in the configuration.
- Inline validation with per-field messages (`.fnz-error`, `aria-invalid`), event `fnz-forms:invalid`.
- Filters `fnz_forms_config`, `fnz_forms_recipient`, `fnz_forms_mail_*`, `fnz_forms_enqueue_style`; action `fnz_forms_sent`; JS events `fnz-forms:success` and `fnz-forms:error`.

### 1.0.0
Initial release.
