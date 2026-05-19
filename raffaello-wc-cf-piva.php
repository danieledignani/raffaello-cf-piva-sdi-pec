<?php

/**

 * Plugin Name: Raffaello WooCommerce - Codice Fiscale - P.IVA - SDI - PEC
 * Description: Il plugin che aggiunge Codice Fiscale - PEC - SDI e P.IVA
 * Version: 1.1.0
 * Author: Daniele Dignani
 * Text Domain: raffaello-cf-piva-sdi-pec
 * Domain Path: /languages
 * WC requires at least: 6
 * WC tested up to: 8.3.0
 */
if (! defined('ABSPATH')) exit; // Exit if accessed directly

// Aggiornamento automatico da GitHub: legge la versione corrente da un JSON
// pubblicato nel repo e, se più alta di quella installata, scarica lo zip
// dalla release corrispondente. Vedi README in plugin-update-checker/.
require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';
$rwcpiUpdateChecker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
	'https://raw.githubusercontent.com/danieledignani/raffaello-cf-piva-sdi-pec/master/.github/update-metadata/raffaello-cf-piva-sdi-pec.json',
	__FILE__,
	'raffaello-cf-piva-sdi-pec'
);

if (!class_exists('WC_Piva_Cf_Invoice_Ita')) :
	define('WCPIVACF_IT_DOMAIN', 'raffaello-cf-piva-sdi-pec');

	class WC_Piva_Cf_Invoice_Ita
	{
		public $plugin_basename;
		public $plugin_url;
		public $plugin_path;
		public $settings;
		public $version = '1.1.0';
		public $regexCF = "/^[a-zA-Z]{6}\d{2}[a-zA-Z]{1}\d{2}[a-zA-Z]{1}\d{3}[a-zA-Z]{1}$/";
		public $regexPIVA = "/^([0-9]{11})$/i";

		// Codice destinatario SDI:
		// - 7 caratteri alfanumerici maiuscoli per B2B/privati (es. M5UXCR1)
		// - 6 caratteri alfanumerici maiuscoli per Pubblica Amministrazione (es. UFY9QR)
		// - "0000000" è il default per chi non ha SDI (sarà recapitato via PEC).
		// Riferimento: provvedimento Agenzia Entrate del 30/04/2018 (sezione "Codice destinatario").
		public $regexSDI = "/^[A-Z0-9]{6,7}$/";

		protected static $instance = null;

		/**
		 * Stato interno: se true, la validazione checkout è disabilitata.
		 * Dichiarato esplicitamente per evitare il deprecation warning di
		 * dynamic property assignment in PHP 8.2+.
		 */
		public $force_required = false;


		public static function instance()
		{
			if (is_null(self::$instance)) self::$instance = new self();
			return self::$instance;
		}

		public function __construct()
		{
			$this->plugin_basename = plugin_basename(__FILE__);
			$this->plugin_url = plugin_dir_url($this->plugin_basename);
			$this->plugin_path = trailingslashit(dirname(__FILE__));
			$this->init();
			$this->init_hooks();
		}


		public function init()
		{
			// Traduzioni: load_plugin_textdomain copre sia /languages locale del plugin
			// sia /wp-content/languages/plugins/. La precedente load_textdomain aveva
			// graffe letterali nel path ("/plugins/{slug}-it_IT.mo") che impedivano
			// di trovare il file di traduzione.
			load_plugin_textdomain(WCPIVACF_IT_DOMAIN, false, basename(dirname(__FILE__)) . '/languages');
			//LOAD SETTINGS
			include_once 'includes/class-wcpdf-cfcheck.php';
		}

		private function init_hooks()
		{

			//add_action( 'plugins_loaded', array( $this, 'init' ), 0 );
			if ($this->is_wc_active()) {
				add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
				add_action('admin_enqueue_scripts', array($this, 'load_custom_wp_admin_style'));
				add_filter('woocommerce_billing_fields', array($this, 'billing_fields'), 10, 1);
				add_filter('woocommerce_admin_billing_fields', array($this, 'admin_billing_field'));
				add_action('woocommerce_checkout_process', array($this, 'piva_checkout_field_process'));
				add_filter('woocommerce_order_formatted_billing_address', array($this, 'woocommerce_order_formatted_billing_address'), 10, 2);
				add_filter('woocommerce_my_account_my_address_formatted_address', array($this, 'my_account_my_address_formatted_address'), 10, 3);
				add_filter('woocommerce_formatted_address_replacements', array($this, 'formatted_address_replacements'), 10, 2);
				add_filter('woocommerce_localisation_address_formats', array($this, 'localisation_address_format'));
				add_filter('woocommerce_found_customer_details', array($this, 'found_customer_details'));
				add_filter('woocommerce_customer_meta_fields', array($this, 'customer_meta_fields'));

				// Colonne per la lista ordini legacy
				// TODO: Rimuovere quando non ci saranno più ordini legacy
				add_filter('manage_edit-shop_order_columns', array($this, 'custom_column'));
				add_action('manage_shop_order_posts_custom_column', array($this, 'custom_column_data'), 10, 2);

				// Colonne per la lista ordini HPOS
				add_filter('woocommerce_shop_order_list_table_columns', array($this, 'hpos_custom_column'));
				add_action('woocommerce_shop_order_list_table_custom_column', array($this, 'hpos_custom_column_data'), 10, 2);
			} else {
				add_action('admin_notices', array($this, 'check_wc'));
			}

			include_once(ABSPATH . 'wp-admin/includes/plugin.php');
		}

		/**
		 * Verifica se WooCommerce è attivo (incluso multisite).
		 * Usa class_exists che è equivalente e più conciso del check
		 * sui plugin attivi: WC carica la sua classe principale solo
		 * quando è davvero attivo.
		 *
		 * @return bool
		 */
		public function is_wc_active()
		{
			return class_exists('WooCommerce');
		}

		public function check_wc($fields)
		{
			$message = sprintf(
				/* translators: %1$s: opening <a> tag, %2$s: closing </a> tag */
				__('WooCommerce P.IVA e Codice Fiscale per Italia requires %1$sWooCommerce%2$s to be installed and activated!', WCPIVACF_IT_DOMAIN),
				'<a href="https://wordpress.org/plugins/woocommerce/">',
				'</a>'
			);
			echo '<div class="error"><p>' . wp_kses($message, array('a' => array('href' => array()))) . '</p></div>';
		}

		/**
		 * ENQUEUE SCRIPTS
		 */
		public function enqueue_scripts()
		{
			if (is_checkout() || is_account_page()) {

				wp_enqueue_style('wcpicfi', plugin_dir_url(__FILE__) . 'assets/wcpicfi.css', null, $this->version);
				wp_enqueue_script('wcpicfi', plugin_dir_url(__FILE__) . 'assets/wcpicfi.js', array('jquery'), $this->version);
				$params = array(
					'plugin_url' => $this->plugin_url,
					'incorrect_cf' => __('Tax Identification Number is not correct', WCPIVACF_IT_DOMAIN),
					'incorrect_piva' => __('VAT Number is not correct', WCPIVACF_IT_DOMAIN),
				);
				wp_localize_script('wcpicfi', 'wcpicfi', $params);
			}
		}

		/**
		 * ADMIN ENQUEUE SCRIPTS
		 */

		function load_custom_wp_admin_style($hook)
		{
			// Load only on ?page=mypluginname
			//wp_die($hook);
			if ($hook != 'woocommerce_page_wcpdf_IT_options_page') {
				return;
			}
			wp_enqueue_style('wcpicfia', plugins_url('assets/wcpicfi_admin.css', __FILE__));
		}

		/**
		 * Gets array value
		 *
		 * @param array $array
		 * @param string $key
		 * @param string $default
		 * @return mixed
		 */
		function get_value($array, $key, $default = '')
		{
			if (!is_array($array) || !isset($array[$key])) {
				return $default;
			}

			$raw = $array[$key];
			if (is_array($raw)) {
				$value = !empty($raw) ? reset($raw) : $default;
			} else {
				$value = $raw;
			}

			return maybe_unserialize($value);
		}
		/**
		 * VALIDATE CF validity by regex
		 * @param string $value - CF
		 * @return bool - validate value
		 */
		public function check_cf($value = '')
		{

			if (preg_match($this->regexCF, $value)) {
				$cf = new RaffaelloCF_CodiceFiscale();
				$cf->SetCF($value);
				if ($cf->GetCodiceValido()) {
					return true;
				} else {
					return false;
				}
			}
			return false;
		}
		/**
		 * VALIDATE PIVA validity by regex
		 * @param string $value - PIVA
		 * @return bool - validate value
		 */
		public function check_piva($value = '')
		{

			if (preg_match($this->regexPIVA, $value))
				return true;
			return false;
		}

		/**
		 * Valida un codice destinatario SDI.
		 * Ammissibili 6 o 7 caratteri alfanumerici maiuscoli ([A-Z0-9]).
		 * Lunghezza > 7 viene rifiutata subito (early return) per evitare
		 * di passare per regex valori abnormi (es. payload sospetti via API).
		 *
		 * @param string $value - codice destinatario SDI
		 * @return bool true se valido
		 */
		public function check_sdi($value = '')
		{
			$value = strtoupper(trim((string) $value));
			if ($value === '' || strlen($value) > 7) {
				return false;
			}
			return (bool) preg_match($this->regexSDI, $value);
		}

		/**
		 * Valida un indirizzo PEC (email). Usa is_email() di WordPress
		 * che fa il check RFC base; in più impone lunghezza massima 254
		 * (RFC 5321: max length di una mailbox local-part@domain).
		 *
		 * @param string $value - indirizzo PEC
		 * @return bool true se valido
		 */
		public function check_pec($value = '')
		{
			$value = trim((string) $value);
			if ($value === '' || strlen($value) > 254) {
				return false;
			}
			return is_email($value) !== false;
		}
		/**
		 * VALIDATE PIVA/CF validity for myaccount page
		 */
		public function save_address()
		{
			global $wp;

			if ('POST' !== strtoupper($_SERVER['REQUEST_METHOD'])) {
				return;
			}

			if (empty($_POST['action']) || 'edit_address' !== $_POST['action'] || empty($_POST['_wpnonce']) || ! wp_verify_nonce($_POST['_wpnonce'], 'woocommerce-edit_address')) {
				return;
			}

			$user_id = get_current_user_id();

			if ($user_id <= 0) {
				return;
			}
			$this->piva_checkout_field_process();
		}

		public function billing_fields($fields)
		{
			$fields['billing_invoice_type'] = array(
				'label' => __('Invoice type', WCPIVACF_IT_DOMAIN),
				'required'    => true,
				'optional'	  => false,
				'class'       => array('radio'),
				'clear'       => false,
				'type'        => 'radio',
				'options'     => array(
					'private_invoice' => __('Invoice with Fiscal Code', WCPIVACF_IT_DOMAIN),
					'professionist_invoice' => __('Invoice with VAT number + Fiscal Code', WCPIVACF_IT_DOMAIN),
					'invoice' => __('Invoice', WCPIVACF_IT_DOMAIN),
					'private_school_invoice' => __('Private School', WCPIVACF_IT_DOMAIN),
				),
				'default'	  => 'private_invoice',
				'value'       => get_user_meta(get_current_user_id(), 'billing_invoice_type', true)
			);

			// Codice Fiscale: 16 caratteri alfanumerici. Maiuscolo automatico via CSS.
			// pattern client-side allinea alla regexCF server-side.
			$fields['billing_cf'] = array(
				'label'             => __('Fiscal Code', WCPIVACF_IT_DOMAIN),
				'required'          => false,
				'optional'          => false,
				'class'             => array('form-row'),
				'clear'             => true,
				'maxlength'         => 16,
				'value'             => get_user_meta(get_current_user_id(), 'billing_cf', true),
				'custom_attributes' => array(
					'pattern'        => '[A-Za-z]{6}\d{2}[A-Za-z]\d{2}[A-Za-z]\d{3}[A-Za-z]',
					'title'          => __('Fiscal Code: 16 alphanumeric characters', WCPIVACF_IT_DOMAIN),
					'autocapitalize' => 'characters',
					'autocomplete'   => 'off',
				),
			);

			// Partita IVA italiana: 11 cifre. inputmode="numeric" mostra il tastierino
			// numerico su mobile. NB: la regex non gestisce il prefisso IT (sarebbe
			// 13 char) — se in futuro lo serve, allungare maxlength e regex.
			$fields['billing_piva'] = array(
				'label'             => __('VAT', WCPIVACF_IT_DOMAIN),
				'required'          => false,
				'optional'          => false,
				'clear'             => true,
				'class'             => array('form-row update_totals_on_change'),
				'maxlength'         => 11,
				'value'             => get_user_meta(get_current_user_id(), 'billing_piva', true),
				'custom_attributes' => array(
					'pattern'      => '[0-9]{11}',
					'inputmode'    => 'numeric',
					'title'        => __('VAT: 11 numeric digits', WCPIVACF_IT_DOMAIN),
					'autocomplete' => 'off',
				),
			);

			// PEC: indirizzo email standard, type="email" attiva la keyboard email
			// su mobile e la validazione browser base. maxlength a 254 per RFC 5321.
			$fields['billing_pec'] = array(
				'label'             => __('PEC', WCPIVACF_IT_DOMAIN),
				'required'          => false,
				'clear'             => false,
				'class'             => array('form-row einvoice-group'),
				'type'              => 'email',
				'maxlength'         => 254,
				'value'             => get_user_meta(get_current_user_id(), 'billing_pec', true),
				'custom_attributes' => array(
					'inputmode'    => 'email',
					'autocomplete' => 'email',
				),
			);

			// Codice destinatario SDI: 6 caratteri (PA) o 7 (B2B/privati).
			// "0000000" è il default per chi non ha SDI (recapito via PEC).
			// Il pattern accetta entrambi i casi. Maiuscolo automatico per UX.
			$fields['billing_sdi'] = array(
				'label'             => __('PA CODE', WCPIVACF_IT_DOMAIN),
				'required'          => false,
				'clear'             => false,
				'class'             => array('form-row einvoice-group'),
				'maxlength'         => 7,
				'value'             => get_user_meta(get_current_user_id(), 'billing_sdi', true),
				'custom_attributes' => array(
					'pattern'        => '[A-Za-z0-9]{6,7}',
					'title'          => __('PA Code (SDI): 6 or 7 alphanumeric characters. Use 0000000 if you don\'t have an SDI code.', WCPIVACF_IT_DOMAIN),
					'autocapitalize' => 'characters',
					'autocomplete'   => 'off',
				),
			);

			// Rimuove le opzioni invoice_type non popolate (label vuota = opzione non offerta).
			// Usiamo empty() invece di == null per gestire anche string vuote senza
			// generare warning "undefined key" su PHP 8+.
			foreach (array('invoice', 'private_school_invoice', 'private_invoice', 'professionist_invoice') as $opt) {
				if (empty($fields['billing_invoice_type']['options'][$opt])) {
					unset($fields['billing_invoice_type']['options'][$opt]);
				}
			}

			if (!$this->force_required
				&& isset($_POST['billing_invoice_type'])
				&& isset($_POST['billing_country'])
				&& sanitize_text_field(wp_unslash($_POST['billing_country'])) === 'IT') {
				$invoice_type = sanitize_text_field(wp_unslash($_POST['billing_invoice_type']));
				switch ($invoice_type) {
					case "private_invoice":
						$fields['billing_cf']['required'] = true;
						$fields['billing_piva']['required'] = false;
						$fields['billing_company']['required'] = false;
						$fields['billing_pec']['required'] = false;
						$fields['billing_sdi']['required'] = false;
						break;

					case "invoice":
						$fields['billing_cf']['required'] = false;
						$fields['billing_piva']['required'] = true;
						$fields['billing_company']['required'] = true;
						$fields['billing_pec']['required'] = true;
						$fields['billing_sdi']['required'] = false;
						break;

					case "private_school_invoice":
						$fields['billing_cf']['required'] = false;
						$fields['billing_piva']['required'] = true;
						$fields['billing_company']['required'] = true;
						$fields['billing_pec']['required'] = true;
						$fields['billing_sdi']['required'] = false;
						break;

					case "professionist_invoice":
						$fields['billing_cf']['required'] = true;
						$fields['billing_piva']['required'] = true;
						$fields['billing_company']['required'] = false;
						$fields['billing_pec']['required'] = true;
						$fields['billing_sdi']['required'] = false;
						break;
				}
			}
			// Ordinamento campi checkout VIES ready.
			// Bug precedente: 'clear' (bool) era sovrascritto con un array che
			// in realtà era una class CSS. Corretto: 'clear'=true e 'class'=array.
			$fields['billing_phone']['clear']   = true;
			$fields['billing_phone']['class']   = array('form-row');
			$fields['billing_email']['clear']   = true;
			$fields['billing_email']['class']   = array('form-row');
			$fields['billing_city']['clear']    = true;
			$fields['billing_city']['class']    = array('form-row-first');
			$fields['billing_cf']['clear']      = true;
			$fields['billing_cf']['class']      = array('form-row-first');
			$fields['billing_company']['clear'] = true;
			$fields['billing_company']['class'] = array('form-row-first');
			$fields['billing_company']['optional'] = false;

			$order = array(
				'billing_invoice_type',
				'billing_email',
				'billing_company',
				'billing_first_name',
				'billing_last_name',
				'billing_country',
				'billing_state',
				'billing_city',
				'billing_address_1',
				'billing_address_2',
				'billing_postcode',
				'billing_phone',
				'billing_piva',
				'billing_cf',
			);

			// Ordina i field secondo $order; quelli non in lista (es. billing_pec,
			// billing_sdi) restano dopo, nell'ordine originale.
			$ordered_fields = array();
			foreach ($order as $field) {
				if (isset($fields[$field])) {
					$ordered_fields[$field] = $fields[$field];
					unset($fields[$field]);
				}
			}
			foreach ($fields as $key => $field) {
				$ordered_fields[$key] = $field;
			}

			return $ordered_fields;
		}

		// def
		public function admin_billing_field($fields)
		{

			$fields['invoice_type'] = array(
				'label' => __('Invoice type', WCPIVACF_IT_DOMAIN),
				'show' => false,
				'wrapper_class' => 'form-field-wide',
				'type'        => 'select',
				'options'     => array(
					'invoice' => __('Invoice', WCPIVACF_IT_DOMAIN),
					'private_school_invoice' => __('Private School', WCPIVACF_IT_DOMAIN),
					'private_invoice' => __('Invoice with Fiscal Code', WCPIVACF_IT_DOMAIN),
					'professionist_invoice' => __('Invoice with VAT number + Fiscal Code', WCPIVACF_IT_DOMAIN),
				),
			);
			$fields['cf'] = array(
				'label' => __('Fiscal Code', WCPIVACF_IT_DOMAIN),
				'wrapper_class' => 'form-field-wide',
				'show' => false
			);
			$fields['piva'] = array(
				'label' => __('VAT', WCPIVACF_IT_DOMAIN),
				'wrapper_class' => 'form-field-wide',
				'show' => false
			);
			$fields['pec'] = array(
				'label' => __('PEC', WCPIVACF_IT_DOMAIN),
				'wrapper_class' => 'form-field-wide',
				'show' => false
			);
			$fields['sdi'] = array(
				'label' => __('PA CODE', WCPIVACF_IT_DOMAIN),
				'wrapper_class' => 'form-field-wide',
				'show' => false
			);

			return $fields;
		}
		/* Add fields in Edit User Page - def */
		public function customer_meta_fields($fields)
		{
			$fields['billing']['fields']['billing_invoice_type'] = array(
				'label'       => __('Invoice type', WCPIVACF_IT_DOMAIN),
				'type'        => 'radio',
				'options'     => array(
					'invoice' => __('Invoice', WCPIVACF_IT_DOMAIN),
					'private_school_invoice' => __('Private School', WCPIVACF_IT_DOMAIN),
					'private_invoice' => __('Invoice with Fiscal Code', WCPIVACF_IT_DOMAIN),
					'professionist_invoice' => __('Invoice with VAT number + Fiscal Code', WCPIVACF_IT_DOMAIN),
				),
				'description'       => ""
			);
			$fields['billing']['fields']['billing_cf'] = array(
				'label'       => __('Fiscal Code', WCPIVACF_IT_DOMAIN),
				'description'       => ""
			);
			$fields['billing']['fields']['billing_piva'] = array(
				'label'       => __('VAT number', WCPIVACF_IT_DOMAIN),
				'description'       => ""
			);
			$fields['billing']['fields']['billing_pec'] = array(
				'label'       => __('PEC', WCPIVACF_IT_DOMAIN),
				'description'       => ""
			);
			$fields['billing']['fields']['billing_sdi'] = array(
				'label'       => __('PA CODE', WCPIVACF_IT_DOMAIN),
				'description'       => ""
			);
			return $fields;
		}
		/**
		 * Valida i campi di fatturazione italiana al checkout.
		 *
		 * Tutti i valori da $_POST passano per wp_unslash + sanitize_text_field
		 * prima dell'uso. Nelle notifiche utente i valori vengono escape-ati con
		 * esc_html per evitare XSS in output: WC stampa wc_add_notice senza
		 * filtrare l'HTML che è esplicitamente permesso, quindi un attaccante
		 * che inserisce <script> nel campo lo vedrebbe eseguito.
		 *
		 * Validazioni eseguite per ogni invoice_type:
		 *   - private_invoice / professionist_invoice → CF obbligatorio (solo IT)
		 *   - invoice / private_school_invoice / professionist_invoice → P.IVA + PEC + SDI
		 *   - SDI ammette anche "0000000" (default chi non ha SDI)
		 */
		public function piva_checkout_field_process()
		{
			if ($this->force_required) {
				return;
			}

			$invoice_type   = isset($_POST['billing_invoice_type']) ? sanitize_text_field(wp_unslash($_POST['billing_invoice_type'])) : '';
			$billing_country = isset($_POST['billing_country']) ? sanitize_text_field(wp_unslash($_POST['billing_country'])) : '';

			$pivaTypes = array('invoice', 'private_school_invoice', 'professionist_invoice');
			$cfTypes   = array('private_invoice', 'professionist_invoice');

			// P.IVA
			if (in_array($invoice_type, $pivaTypes, true)) {
				$billing_piva = preg_replace('/\s+/', '', sanitize_text_field(wp_unslash($_POST['billing_piva'] ?? '')));
				if (!empty($billing_piva) && !$this->check_piva($billing_piva)) {
					wc_add_notice(
						sprintf(
							__('VAT Number %1$s is not correct', WCPIVACF_IT_DOMAIN),
							'<strong>' . esc_html($this->truncate_for_display(strtoupper($billing_piva))) . '</strong>'
						),
						'error'
					);
				}
			}

			// Codice Fiscale (solo per residenti IT)
			if (in_array($invoice_type, $cfTypes, true) && $billing_country === 'IT') {
				$billing_cf = preg_replace('/\s+/', '', sanitize_text_field(wp_unslash($_POST['billing_cf'] ?? '')));
				if (!empty($billing_cf) && !$this->check_cf($billing_cf)) {
					wc_add_notice(
						sprintf(
							__('Tax Identification Number %1$s is not correct', WCPIVACF_IT_DOMAIN),
							'<strong>' . esc_html($this->truncate_for_display(strtoupper($billing_cf))) . '</strong>'
						),
						'error'
					);
				}
			}

			// PEC e SDI (richiesti per fatturazione elettronica B2B)
			if (in_array($invoice_type, $pivaTypes, true)) {
				$billing_pec = sanitize_text_field(wp_unslash($_POST['billing_pec'] ?? ''));
				if (!empty($billing_pec) && !$this->check_pec($billing_pec)) {
					wc_add_notice(
						sprintf(
							__('PEC %1$s is not a valid email address', WCPIVACF_IT_DOMAIN),
							'<strong>' . esc_html($this->truncate_for_display($billing_pec)) . '</strong>'
						),
						'error'
					);
				}

				$billing_sdi = preg_replace('/\s+/', '', sanitize_text_field(wp_unslash($_POST['billing_sdi'] ?? '')));
				if (!empty($billing_sdi) && !$this->check_sdi($billing_sdi)) {
					wc_add_notice(
						sprintf(
							__('PA Code (SDI) %1$s is not correct: must be 6 or 7 uppercase alphanumeric characters', WCPIVACF_IT_DOMAIN),
							'<strong>' . esc_html($this->truncate_for_display(strtoupper($billing_sdi))) . '</strong>'
						),
						'error'
					);
				}
			}
		}

		/**
		 * Tronca un valore lungo per mostrarlo nelle notice di errore
		 * senza fare scrolling orizzontale infinito. Usato come ultima
		 * linea di difesa se l'utente prova a inserire stringhe abnormi
		 * (es. payload tipo 5000 caratteri).
		 */
		private function truncate_for_display($value, $max_len = 32)
		{
			$value = (string) $value;
			if (strlen($value) <= $max_len) {
				return $value;
			}
			return substr($value, 0, $max_len) . '…';
		}


		public function woocommerce_order_formatted_billing_address($fields, $order)
		{
			$fields['invoice_type'] = $order->get_meta('_billing_invoice_type');
			$fields['cf']           = $order->get_meta('_billing_cf');
			$fields['piva']         = $order->get_meta('_billing_piva');
			$fields['pec']          = $order->get_meta('_billing_pec');
			$fields['sdi']          = $order->get_meta('_billing_sdi');
			return $fields;
		}

		public function my_account_my_address_formatted_address($fields, $customer_id, $type)
		{

			if ($type == 'billing') {
				$fields['invoice_type'] = get_user_meta($customer_id, '_billing_invoice_type', true);
				$fields['cf'] = get_user_meta($customer_id, '_billing_cf', true);
				$fields['piva'] = get_user_meta($customer_id, '_billing_piva', true);
				$fields['pec'] = get_user_meta($customer_id, '_billing_pec', true);
				$fields['sdi'] = get_user_meta($customer_id, '_billing_sdi', true);
			}

			return $fields;
		}

		public function formatted_address_replacements($address, $args)
		{
			$address['{invoice_type}'] = '';
			$address['{cf}'] = '';
			$address['{piva}'] = '';
			$address['{pec}'] = '';
			$address['{sdi}'] = '';
			//print_r($_SESSION["invoice_type"]);
			//die();

			if (! empty($args['invoice_type'])) {
				switch ($args['invoice_type']) {
					case 'private_invoice':
						$address['{cf}'] =  __('Fiscal code', WCPIVACF_IT_DOMAIN) . ': ' . strtoupper($args['cf']);
						break;
					case 'invoice':
						$address['{piva}'] = __('VAT', WCPIVACF_IT_DOMAIN) . ": " . $args['country'] . strtoupper($args['piva']);
						$address['{pec}'] = __('PEC', WCPIVACF_IT_DOMAIN) . ": " . $args['pec'];
						$address['{sdi}'] = __('PA CODE', WCPIVACF_IT_DOMAIN) . ": " . strtoupper($args['sdi']);
						break;
					case 'private_school_invoice':
						$address['{piva}'] = __('VAT', WCPIVACF_IT_DOMAIN) . ": " . $args['country'] . strtoupper($args['piva']);
						$address['{pec}'] = __('PEC', WCPIVACF_IT_DOMAIN) . ": " . $args['pec'];
						$address['{sdi}'] = __('PA CODE', WCPIVACF_IT_DOMAIN) . ": " . strtoupper($args['sdi']);
						break;
					case 'professionist_invoice':
						$address['{cf}'] =  __('Fiscal code', WCPIVACF_IT_DOMAIN) . ': ' . strtoupper($args['cf']);
						$address['{piva}'] = __('VAT', WCPIVACF_IT_DOMAIN) . ": " . $args['country'] . strtoupper($args['piva']);
						$address['{pec}'] = __('PEC', WCPIVACF_IT_DOMAIN) . ": " . $args['pec'];
						$address['{sdi}'] = __('PA CODE', WCPIVACF_IT_DOMAIN) . ": " . strtoupper($args['sdi']);
						break;
				}
			}
			return $address;
		}

		/**
		 * Aggiunge i placeholder per i campi italiani al template indirizzo IT.
		 *
		 * Inseriamo SEMPRE tutti e quattro i placeholder ({cf}, {piva}, {pec}, {sdi}):
		 * la decisione su quali campi popolare effettivamente è demandata a
		 * formatted_address_replacements() in base ad $args['invoice_type'].
		 * I placeholder non popolati restano stringa vuota, e wc_get_formatted_address
		 * di WooCommerce rimuove le righe vuote consecutive nel post-processing.
		 *
		 * (Versioni precedenti del plugin usavano $_SESSION per scegliere il template:
		 * approccio fragile perché il formato è condiviso tra TUTTI gli indirizzi
		 * renderizzati nello stesso request, e conflittuale con page-cache.)
		 */
		public function localisation_address_format($formats)
		{
			$formats['IT'] .= "\n\n{cf}\n\n{piva}\n\n{pec}\n\n{sdi}";
			return $formats;
		}

		public function found_customer_details($customer_data)
		{
			$user_id = isset($_POST['user_id']) ? absint(wp_unslash($_POST['user_id'])) : 0;
			if ($user_id <= 0) {
				return $customer_data;
			}

			$umeta = get_user_meta($user_id);
			$customer_data['billing_invoice_type'] = $this->get_value($umeta, 'billing_invoice_type');
			$customer_data['billing_cf']   = $this->get_value($umeta, 'billing_cf');
			$customer_data['billing_piva'] = $this->get_value($umeta, 'billing_piva');
			$customer_data['billing_pec']  = $this->get_value($umeta, 'billing_pec');
			$customer_data['billing_sdi']  = $this->get_value($umeta, 'billing_sdi');
			return $customer_data;
		}



		/**
		 * ADD CUSTOM COLUMNS TO ORDER LISTS
		 * @param $columns
		 *
		 * @return array
		 */
		public function custom_column($columns)
		{
			$new_columns = array_slice($columns, 0, 2, true) +
				array('invoice_type' => '<span class="status_head tips" data-tip="' . __('Invoice type', WCPIVACF_IT_DOMAIN) . '">' . __('Invoice or Receipt', WCPIVACF_IT_DOMAIN) . '</span>') +
				array_slice($columns, 2, count($columns) - 1, true);
			return $new_columns;
		}

		/**
		 * ADD CUSTOM COLUMNS TO ORDER LISTS
		 * @param $column
		 * @param $post_id
		 *
		 * @return mixed
		 */
		public function custom_column_data($column, $post_id)
		{
			$order = wc_get_order($post_id);
			$invoice_type = $order ? $order->get_meta('_billing_invoice_type') : '';

			switch ($column) {
				case 'invoice_type':
					switch ($invoice_type) {
						case "invoice":
							$label = __('Invoice', WCPIVACF_IT_DOMAIN);
							$color = 'f90000';
							break;
						case "private_school_invoice":
							$label = __('Private School', WCPIVACF_IT_DOMAIN);
							$color = 'd48104';
							break;
						case "private_invoice":
							$label = __('Invoice with Fiscal Code', WCPIVACF_IT_DOMAIN);
							$color = '270dff ';
							break;
						case "professionist_invoice":
							$label = __('Invoice with VAT number + Fiscal Code', WCPIVACF_IT_DOMAIN);
							$color = '0f6f02';
							break;

						default:
							$label = '-';
							$color = '';
					}
					echo "<i style='color:#$color' class='dashicons dashicons-media-document tips' data-tip='$label'></i>";
					break;
			}
			return $column;
		}

		/**
		 * HPOS: aggiunge la colonna custom alla lista ordini
		 */
		public function hpos_custom_column($columns)
		{
			$new_columns = array_slice($columns, 0, 2, true) +
				array('invoice_type' => __('Invoice or Receipt', WCPIVACF_IT_DOMAIN)) +
				array_slice($columns, 2, null, true);
			return $new_columns;
		}

		/**
		 * HPOS: mostra i dati nella colonna custom
		 */
		public function hpos_custom_column_data($column, $order)
		{
			if ($column === 'invoice_type' && is_a($order, 'WC_Order')) {
				$invoice_type = $order->get_meta('_billing_invoice_type');
				switch ($invoice_type) {
					case "invoice":
						$label = __('Invoice', WCPIVACF_IT_DOMAIN);
						$color = 'f90000';
						break;
					case "private_school_invoice":
						$label = __('Private School', WCPIVACF_IT_DOMAIN);
						$color = 'd48104';
						break;
					case "private_invoice":
						$label = __('Invoice with Fiscal Code', WCPIVACF_IT_DOMAIN);
						$color = '270dff ';
						break;
					case "professionist_invoice":
						$label = __('Invoice with VAT number + Fiscal Code', WCPIVACF_IT_DOMAIN);
						$color = '0f6f02';
						break;
					default:
						$label = '-';
						$color = '';
				}
				echo "<i style='color:#$color' class='dashicons dashicons-media-document tips' data-tip='$label'></i>";
			}
		}
	}
endif;

$wcpivacf_IT = new WC_Piva_Cf_Invoice_Ita();

// Declare compatibility with WooCommerce custom order tables
add_action(
	'before_woocommerce_init',
	function () {
		if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}
);
