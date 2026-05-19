<?php
/**
 * Supporto WooCommerce Block Checkout (Gutenberg).
 *
 * Registra i campi italiani (invoice_type, CF, P.IVA, PEC, SDI) tramite la nuova
 * API `woocommerce_register_additional_checkout_field` (WC 8.6+) e li specchia
 * sui meta legacy `billing_*` / `_billing_*` per mantenere compatibilità con
 * tutti i lettori esistenti (PDF invoice plugins, email templates, admin columns).
 *
 * Filosofia:
 *  - Block Checkout = scrittura nel namespace `raffaello/`, lettura specchiata
 *    automaticamente in `billing_cf` etc. via hook woocommerce_set_additional_field_value.
 *  - Classic Checkout (Flux Checkout, default WC) = nessuna interferenza, continua
 *    a usare i nostri hook `woocommerce_billing_fields` esistenti.
 *  - Validazione condizionale (CF obbligatorio solo per certi invoice_type) =
 *    solo server-side, niente JS sidecar fragile.
 *
 * Limitazioni note:
 *  - Block API non supporta radio nativi → invoice_type diventa select dropdown.
 *  - Block API renderizza i campi in ordine di registrazione; usare priorità.
 *  - Non c'è modo standard di mostrare i campi solo per country=IT senza JS;
 *    qui i campi sono sempre visibili ma validati conditionally lato server.
 */

if (! defined('ABSPATH')) exit;

class Raffaello_Block_Checkout
{
	const NAMESPACE_ID = 'raffaello';
	const META_PREFIX  = '_wc_other/raffaello/';
	const MIGRATION_OPTION = 'raffaello_block_checkout_migrated';

	/** @var WC_Piva_Cf_Invoice_Ita */
	private $plugin;

	public function __construct(WC_Piva_Cf_Invoice_Ita $plugin)
	{
		$this->plugin = $plugin;
	}

	public function init()
	{
		// API disponibile solo da WC 8.6+. Se manca, esci silenziosamente —
		// il classic checkout continua a funzionare via woocommerce_billing_fields.
		if (! function_exists('woocommerce_register_additional_checkout_field')) {
			return;
		}

		add_action('woocommerce_blocks_loaded', array($this, 'register_fields'));
		add_action('woocommerce_set_additional_field_value', array($this, 'mirror_to_legacy_meta'), 10, 4);
		add_action('woocommerce_blocks_validate_location_contact_fields', array($this, 'validate_contact_fields'), 10, 3);

		// Migrazione lazy dei legacy user_meta → namespace block, una sola volta per utente.
		add_action('woocommerce_blocks_loaded', array($this, 'maybe_migrate_user_meta_lazy'));
	}

	/**
	 * Registra i 5 campi italiani nel block checkout.
	 *
	 * Location 'contact': appare in cima al checkout, una sola volta (non duplicato
	 * tra billing/shipping). Adatto a dati fiscali che logicamente appartengono
	 * all'ordine indipendentemente dall'indirizzo di spedizione.
	 */
	public function register_fields()
	{
		woocommerce_register_additional_checkout_field(array(
			'id'                => self::NAMESPACE_ID . '/invoice_type',
			'label'             => __('Tipo fattura', 'raffaello-cf-piva-sdi-pec'),
			'location'          => 'contact',
			'required'          => true,
			'type'              => 'select',
			'options'           => array(
				array('value' => 'private_invoice',        'label' => __('Invoice with Fiscal Code', 'raffaello-cf-piva-sdi-pec')),
				array('value' => 'professionist_invoice',  'label' => __('Invoice with VAT number + Fiscal Code', 'raffaello-cf-piva-sdi-pec')),
				array('value' => 'invoice',                'label' => __('Invoice', 'raffaello-cf-piva-sdi-pec')),
				array('value' => 'private_school_invoice', 'label' => __('Private School', 'raffaello-cf-piva-sdi-pec')),
			),
		));

		woocommerce_register_additional_checkout_field(array(
			'id'                => self::NAMESPACE_ID . '/cf',
			'label'             => __('Fiscal Code', 'raffaello-cf-piva-sdi-pec'),
			'location'          => 'contact',
			'required'          => false,
			'type'              => 'text',
			'attributes'        => array(
				'maxLength'        => '16',
				'autoCapitalize'   => 'characters',
				'autoComplete'     => 'off',
			),
			'sanitize_callback' => array($this, 'sanitize_cf'),
			'validate_callback' => array($this, 'validate_cf_callback'),
		));

		woocommerce_register_additional_checkout_field(array(
			'id'                => self::NAMESPACE_ID . '/piva',
			'label'             => __('VAT', 'raffaello-cf-piva-sdi-pec'),
			'location'          => 'contact',
			'required'          => false,
			'type'              => 'text',
			'attributes'        => array(
				'maxLength'    => '13',
				'pattern'      => '(IT)?[0-9]{11}',
				'autoComplete' => 'off',
			),
			'sanitize_callback' => array($this, 'sanitize_piva'),
			'validate_callback' => array($this, 'validate_piva_callback'),
		));

		woocommerce_register_additional_checkout_field(array(
			'id'                => self::NAMESPACE_ID . '/pec',
			'label'             => __('PEC', 'raffaello-cf-piva-sdi-pec'),
			'location'          => 'contact',
			'required'          => false,
			'type'              => 'text',
			'attributes'        => array(
				'maxLength'    => '254',
				'inputMode'    => 'email',
				'autoComplete' => 'email',
			),
			'sanitize_callback' => array($this, 'sanitize_pec'),
			'validate_callback' => array($this, 'validate_pec_callback'),
		));

		woocommerce_register_additional_checkout_field(array(
			'id'                => self::NAMESPACE_ID . '/sdi',
			'label'             => __('PA CODE', 'raffaello-cf-piva-sdi-pec'),
			'location'          => 'contact',
			'required'          => false,
			'type'              => 'text',
			'attributes'        => array(
				'maxLength'      => '7',
				'autoCapitalize' => 'characters',
				'autoComplete'   => 'off',
			),
			'sanitize_callback' => array($this, 'sanitize_sdi'),
			'validate_callback' => array($this, 'validate_sdi_callback'),
		));
	}

	// ============== SANITIZE CALLBACKS ==============

	public function sanitize_cf($value)
	{
		return strtoupper(trim((string) $value));
	}

	public function sanitize_piva($value)
	{
		// 1) strip whitespace 2) strip prefisso IT (case-insensitive)
		// così il valore stored è canonicamente "11 cifre" anche se l'utente
		// scrive "IT01835920669" o "01835920669".
		$value = preg_replace('/\s+/', '', (string) $value);
		return preg_replace('/^IT/i', '', $value);
	}

	public function sanitize_pec($value)
	{
		return trim((string) $value);
	}

	public function sanitize_sdi($value)
	{
		return strtoupper(trim((string) $value));
	}

	// ============== VALIDATE CALLBACKS (per-field, formato) ==============
	// Ritornano WP_Error per errore o true se valido. Validazione di FORMATO
	// (la conditional logic "questo campo è required per invoice_type X"
	// avviene in validate_contact_fields() che vede l'intera form).

	public function validate_cf_callback($value)
	{
		if ($value === '') return true; // empty = consentito qui, conditional altrove
		if (! $this->plugin->check_cf($value)) {
			return new WP_Error('raffaello_cf_invalid', __('Tax Identification Number is not correct', 'raffaello-cf-piva-sdi-pec'));
		}
		return true;
	}

	public function validate_piva_callback($value)
	{
		if ($value === '') return true;
		if (! $this->plugin->check_piva($value)) {
			return new WP_Error('raffaello_piva_invalid', __('VAT Number is not correct', 'raffaello-cf-piva-sdi-pec'));
		}
		return true;
	}

	public function validate_pec_callback($value)
	{
		if ($value === '') return true;
		if (! $this->plugin->check_pec($value)) {
			return new WP_Error('raffaello_pec_invalid', __('PEC is not a valid email address', 'raffaello-cf-piva-sdi-pec'));
		}
		return true;
	}

	public function validate_sdi_callback($value)
	{
		if ($value === '') return true;
		if (! $this->plugin->check_sdi($value)) {
			return new WP_Error('raffaello_sdi_invalid', __('PA Code (SDI) is not correct: must be 6 or 7 uppercase alphanumeric characters', 'raffaello-cf-piva-sdi-pec'));
		}
		return true;
	}

	/**
	 * Validazione cross-field: emula la stessa logica di
	 * WC_Piva_Cf_Invoice_Ita::piva_checkout_field_process().
	 *
	 * Vede tutti i campi 'contact' insieme e può rifiutare l'ordine se un campo
	 * required per il tipo di fattura selezionato è vuoto.
	 *
	 * @param WP_Error $errors  Oggetto errore cumulativo (chiamato per ref).
	 * @param array    $fields  Tutti i valori dei campi del gruppo 'contact'.
	 * @param string   $group   'billing', 'shipping', o 'other' (per location:contact = 'other').
	 */
	public function validate_contact_fields($errors, $fields, $group)
	{
		$invoice_type = $fields[self::NAMESPACE_ID . '/invoice_type'] ?? '';
		$cf           = $fields[self::NAMESPACE_ID . '/cf']           ?? '';
		$piva         = $fields[self::NAMESPACE_ID . '/piva']         ?? '';
		$pec          = $fields[self::NAMESPACE_ID . '/pec']          ?? '';

		$pivaTypes = array('invoice', 'private_school_invoice', 'professionist_invoice');
		$cfTypes   = array('private_invoice', 'professionist_invoice');

		if (in_array($invoice_type, $pivaTypes, true)) {
			if ($piva === '') {
				$errors->add('raffaello_piva_required', __('VAT Number is required for the selected invoice type', 'raffaello-cf-piva-sdi-pec'));
			}
			if ($pec === '') {
				$errors->add('raffaello_pec_required', __('PEC is required for the selected invoice type', 'raffaello-cf-piva-sdi-pec'));
			}
		}

		if (in_array($invoice_type, $cfTypes, true)) {
			if ($cf === '') {
				$errors->add('raffaello_cf_required', __('Fiscal Code is required for the selected invoice type', 'raffaello-cf-piva-sdi-pec'));
			}
		}
	}

	/**
	 * Specchia i valori dai meta block (`_wc_other/raffaello/{field}`) ai meta
	 * legacy (`billing_{field}` su WC_Customer, `_billing_{field}` su WC_Order).
	 *
	 * Risultato: tutti i punti del plugin (e di plugin esterni) che leggono
	 * `$order->get_meta('_billing_cf')` o `get_user_meta($id, 'billing_cf', true)`
	 * continuano a funzionare anche quando l'ordine arriva dal Block Checkout.
	 */
	public function mirror_to_legacy_meta($key, $value, $group, $wc_object)
	{
		if (strpos($key, self::NAMESPACE_ID . '/') !== 0) {
			return;
		}
		$field = substr($key, strlen(self::NAMESPACE_ID . '/'));
		// Whitelist: solo campi che gestiamo, per evitare collisioni casuali.
		if (! in_array($field, array('invoice_type', 'cf', 'piva', 'pec', 'sdi'), true)) {
			return;
		}

		if ($wc_object instanceof WC_Order) {
			$wc_object->update_meta_data('_billing_' . $field, $value);
		} elseif ($wc_object instanceof WC_Customer) {
			$user_id = $wc_object->get_id();
			if ($user_id > 0) {
				update_user_meta($user_id, 'billing_' . $field, $value);
			}
		}
	}

	/**
	 * Migrazione lazy: copia per ogni utente loggato i legacy user_meta
	 * `billing_*` → `_wc_other/raffaello/*` UNA volta sola. Senza questo step,
	 * gli utenti esistenti vedrebbero campi vuoti la prima volta nel Block Checkout.
	 *
	 * Usa un flag user_meta `_raffaello_block_meta_migrated` per evitare ripetizioni.
	 * Sicura: scrive solo se il campo target è vuoto, mai sovrascrive.
	 */
	public function maybe_migrate_user_meta_lazy()
	{
		if (! is_user_logged_in()) return;
		$user_id = get_current_user_id();
		if ($user_id <= 0) return;
		if (get_user_meta($user_id, '_raffaello_block_meta_migrated', true)) return;

		foreach (array('invoice_type', 'cf', 'piva', 'pec', 'sdi') as $field) {
			$legacy = get_user_meta($user_id, 'billing_' . $field, true);
			if ($legacy === '' || $legacy === false) continue;

			$new_key = self::META_PREFIX . $field;
			if (get_user_meta($user_id, $new_key, true) === '') {
				update_user_meta($user_id, $new_key, $legacy);
			}
		}
		update_user_meta($user_id, '_raffaello_block_meta_migrated', 1);
	}
}
