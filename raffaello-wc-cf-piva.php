<?php
/**
 * Plugin Name: Raffaello WooCommerce - Codice Fiscale - P.IVA - SDI - PEC
 * Description: Aggiunge i campi Codice Fiscale, P.IVA, SDI e PEC al checkout WooCommerce italiano.
 * Version: 1.6.3
 * Author: Daniele Dignani
 * Text Domain: raffaello-cf-piva-sdi-pec
 * Domain Path: /languages
 * WC requires at least: 6
 * WC tested up to: 8.3.0
 */

if (! defined('ABSPATH')) exit;

// Aggiornamento automatico da GitHub: legge la versione corrente da un JSON
// pubblicato nel repo e, se più alta di quella installata, scarica lo zip
// dalla release corrispondente. Vedi README in plugin-update-checker/.
require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';
\YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
	'https://raw.githubusercontent.com/danieledignani/raffaello-cf-piva-sdi-pec/master/.github/update-metadata/raffaello-cf-piva-sdi-pec.json',
	__FILE__,
	'raffaello-cf-piva-sdi-pec'
);

if (! class_exists('WC_Piva_Cf_Invoice_Ita')) :

	class WC_Piva_Cf_Invoice_Ita
	{
		public $plugin_basename;
		public $plugin_url;
		public $plugin_path;
		public $version = '1.6.3';

		// L-N and P-V replace digits when two people would get the same code (omocodia).
		public $regexCF   = "/^[A-Z]{6}[0-9L-NP-V]{2}[A-Z][0-9L-NP-V]{2}[A-Z][0-9L-NP-V]{3}[A-Z]$/i";
		public $regexPIVA = "/^([0-9]{11})$/i";

		// Codice destinatario SDI:
		// - 7 caratteri alfanumerici maiuscoli per B2B/privati (es. M5UXCR1)
		// - 6 caratteri alfanumerici maiuscoli per Pubblica Amministrazione (es. UFY9QR)
		// - "0000000" è il default per chi non ha SDI (sarà recapitato via PEC).
		// Riferimento: provvedimento Agenzia Entrate del 30/04/2018 (sezione "Codice destinatario").
		public $regexSDI = "/^[A-Z0-9]{6,7}$/";

		protected static $instance = null;

		/**
		 * Se true, la validazione checkout viene saltata.
		 * Dichiarato esplicitamente per evitare il deprecation warning di
		 * dynamic property assignment in PHP 8.2+. Esposto pubblico per
		 * retro-compatibilità con eventuale codice esterno che lo imposta.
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
			$this->plugin_url      = plugin_dir_url($this->plugin_basename);
			$this->plugin_path     = trailingslashit(dirname(__FILE__));
			$this->init();
			$this->init_hooks();
		}

		public function init()
		{
			// Traduzioni: load_plugin_textdomain cerca prima in /wp-content/languages/plugins/
			// poi in /languages locale del plugin. Il textdomain DEVE essere stringa letterale
			// (non costante) altrimenti gli strumenti di estrazione POT non lo riconoscono.
			load_plugin_textdomain('raffaello-cf-piva-sdi-pec', false, basename(dirname(__FILE__)) . '/languages');

			include_once 'includes/class-wcpdf-cfcheck.php';
			include_once 'includes/class-block-checkout.php';
		}

		private function init_hooks()
		{
			if (! $this->is_wc_active()) {
				add_action('admin_notices', array($this, 'check_wc'));
				return;
			}

			add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
			add_filter('woocommerce_billing_fields', array($this, 'billing_fields'), 10, 1);
			add_filter('woocommerce_admin_billing_fields', array($this, 'admin_billing_field'));
			add_action('woocommerce_checkout_process', array($this, 'piva_checkout_field_process'));

			// Normalizza il prefisso "IT" sulla P.IVA prima che WC scriva nei meta:
			// utenti che inseriscono "IT01835920669" vedranno salvato "01835920669"
			// (formato canonico per i meta italiani). Hook eseguito sui dati posted
			// dal classic checkout.
			add_filter('woocommerce_checkout_posted_data', array($this, 'normalize_checkout_posted_data'));
			// Same for the address form in My Account.
			add_filter('woocommerce_process_myaccount_field_billing_piva', array($this, 'strip_it_prefix'));
			add_action('woocommerce_checkout_create_order', array($this, 'clear_private_order_fields'));

			// Validazione anche quando l'utente modifica l'indirizzo dal proprio account.
			// woocommerce_after_save_address_validation è il filtro ufficiale: WC ha già fatto
			// le sue validazioni di base e il nostro hook può aggiungere le notice italiane.
			add_action('woocommerce_after_save_address_validation', array($this, 'save_address'), 10, 3);

			add_filter('woocommerce_order_formatted_billing_address', array($this, 'woocommerce_order_formatted_billing_address'), 10, 2);
			add_filter('woocommerce_my_account_my_address_formatted_address', array($this, 'my_account_my_address_formatted_address'), 10, 3);
			add_filter('woocommerce_formatted_address_replacements', array($this, 'formatted_address_replacements'), 10, 2);
			add_filter('woocommerce_localisation_address_formats', array($this, 'localisation_address_format'));
			add_filter('woocommerce_found_customer_details', array($this, 'found_customer_details'));
			add_filter('woocommerce_customer_meta_fields', array($this, 'customer_meta_fields'));

			// Colonne per la lista ordini legacy (post type shop_order).
			add_filter('manage_edit-shop_order_columns', array($this, 'custom_column'));
			add_action('manage_shop_order_posts_custom_column', array($this, 'custom_column_data'), 10, 2);

			// Colonne per la lista ordini HPOS (tabella wc_orders).
			add_filter('woocommerce_shop_order_list_table_columns', array($this, 'hpos_custom_column'));
			add_action('woocommerce_shop_order_list_table_custom_column', array($this, 'hpos_custom_column_data'), 10, 2);

			// Supporto Block Checkout (Gutenberg). Auto-detect dell'API WC 8.6+:
			// se non disponibile la classe esce silenziosamente lasciando solo il
			// classic checkout attivo (path Flux Checkout/Default).
			if (class_exists('Raffaello_Block_Checkout')) {
				(new Raffaello_Block_Checkout($this))->init();
			}
		}

		/**
		 * Verifica se WooCommerce è attivo (incluso multisite).
		 * Usa class_exists che è equivalente e più conciso del check sui plugin
		 * attivi: WC carica la sua classe principale solo quando è davvero attivo.
		 */
		public function is_wc_active()
		{
			return class_exists('WooCommerce');
		}

		public function check_wc()
		{
			$message = sprintf(
				/* translators: %1$s: opening <a> tag, %2$s: closing </a> tag */
				__('WooCommerce P.IVA e Codice Fiscale per Italia requires %1$sWooCommerce%2$s to be installed and activated!', 'raffaello-cf-piva-sdi-pec'),
				'<a href="https://wordpress.org/plugins/woocommerce/">',
				'</a>'
			);
			echo '<div class="error"><p>' . wp_kses($message, array('a' => array('href' => array()))) . '</p></div>';
		}

		public function enqueue_scripts()
		{
			if (is_checkout() || is_account_page()) {
				wp_enqueue_style('wcpicfi', plugin_dir_url(__FILE__) . 'assets/wcpicfi.css', null, $this->version);
				wp_enqueue_script('wcpicfi', plugin_dir_url(__FILE__) . 'assets/wcpicfi.js', array('jquery'), $this->version, true);
				wp_localize_script('wcpicfi', 'wcpicfi', array(
					'plugin_url'     => $this->plugin_url,
					'incorrect_cf'   => __('Tax Identification Number is not correct', 'raffaello-cf-piva-sdi-pec'),
					'incorrect_piva' => __('VAT Number is not correct', 'raffaello-cf-piva-sdi-pec'),
					'incorrect_pec'  => __('PEC is not a valid email address', 'raffaello-cf-piva-sdi-pec'),
					'incorrect_sdi'  => __('PA Code (SDI) is not correct: must be 6 or 7 uppercase alphanumeric characters', 'raffaello-cf-piva-sdi-pec'),
				));
			}
		}

		/**
		 * Estrae un valore tipo-safe da array di user_meta.
		 * get_user_meta() senza $single=true ritorna sempre array; questa helper
		 * normalizza il valore (prende il primo elemento se array) e gestisce
		 * eventuale serialization residua.
		 */
		private function get_value($array, $key, $default = '')
		{
			if (! is_array($array) || ! isset($array[$key])) {
				return $default;
			}

			$raw = $array[$key];
			$value = is_array($raw) ? (! empty($raw) ? reset($raw) : $default) : $raw;

			return maybe_unserialize($value);
		}

		/**
		 * Validazione CF: regex strutturale + carattere di controllo (incluso omocodia).
		 * Normalizza l'input (trim + uppercase) per evitare false negative dovute a
		 * whitespace o lowercase residui che la regex case-insensitive non risolve
		 * per il check del carattere di controllo.
		 */
		public function check_cf($value = '')
		{
			$value = strtoupper(trim((string) $value));
			if ($value === '' || ! preg_match($this->regexCF, $value)) {
				return false;
			}
			$cf = new RaffaelloCF_CodiceFiscale();
			$cf->SetCF($value);
			return (bool) $cf->GetCodiceValido();
		}

		/**
		 * Strip del prefisso "IT" (case-insensitive, con whitespace opzionale)
		 * dalla P.IVA. Convenzione: nei meta italiani salviamo le 11 cifre nude;
		 * il country code è gestito separatamente nella fattura elettronica XML.
		 */
		public function strip_it_prefix($value)
		{
			return preg_replace('/^IT\s*/i', '', trim((string) $value));
		}

		/**
		 * Filtro woocommerce_checkout_posted_data: normalizza P.IVA togliendo
		 * il prefisso IT prima che WC scriva su user_meta/order_meta. Senza
		 * questo hook avremmo DB inconsistente (alcuni "IT01835920669" altri
		 * "01835920669") che renderebbe i lettori downstream più fragili.
		 */
		public function normalize_checkout_posted_data($data)
		{
			if (isset($data['billing_piva']) && is_string($data['billing_piva'])) {
				$data['billing_piva'] = $this->strip_it_prefix($data['billing_piva']);
			}
			return $data;
		}

		/**
		 * Private customers don't see VAT and SDI, but the values in their profile are posted anyway.
		 * Only the order is cleared: the profile keeps them for the next business purchase.
		 */
		public function clear_private_order_fields($order)
		{
			if ($order->get_meta('_billing_invoice_type') === 'private_invoice') {
				$order->update_meta_data('_billing_piva', '');
				$order->update_meta_data('_billing_sdi', '');
			}
		}

		/**
		 * Validazione P.IVA italiana: 11 cifre + checksum Mod10 (Luhn modificato).
		 * Accetta opzionalmente il prefisso "IT" (es. IT01835920669) che viene
		 * strippato prima del check.
		 *
		 * Algoritmo Agenzia Entrate:
		 * - Cifre in posizione dispari (1, 3, 5, 7, 9, 11 — indice 0-based pari):
		 *   sommate come sono.
		 * - Cifre in posizione pari (2, 4, 6, 8, 10 — indice 0-based dispari):
		 *   raddoppiate; se il risultato supera 9 si sommano le due cifre
		 *   (equivalente a sottrarre 9).
		 * - La P.IVA è valida se (somma % 10) == 0.
		 *
		 * Riferimento: DM 23/12/1976 art. 4 e Risoluzione Ag. Entrate n. 250/E/2003.
		 */
		public function check_piva($value = '')
		{
			$value = $this->strip_it_prefix($value);
			if ($value === '' || ! preg_match($this->regexPIVA, $value)) {
				return false;
			}

			$sum = 0;
			for ($i = 0; $i < 11; $i++) {
				$digit = (int) $value[$i];
				if (($i % 2) === 0) {
					$sum += $digit;
				} else {
					$doubled = $digit * 2;
					$sum += $doubled > 9 ? $doubled - 9 : $doubled;
				}
			}
			return ($sum % 10) === 0;
		}

		/**
		 * Valida un codice destinatario SDI.
		 * Ammissibili 6 o 7 caratteri alfanumerici maiuscoli ([A-Z0-9]).
		 * Lunghezza > 7 viene rifiutata subito (early return) per evitare
		 * di passare per regex valori abnormi (es. payload sospetti via API).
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
		 * Validazione campi su "My Account → Indirizzo di fatturazione".
		 * woocommerce_after_save_address_validation passa $user_id, $address_type, $address
		 * — il filtro corretto perché eseguito DOPO il nonce check interno di WC.
		 */
		public function save_address($user_id, $address_type, $address)
		{
			if ($user_id <= 0 || $address_type !== 'billing') {
				return;
			}

			$this->piva_checkout_field_process();
		}

		public function billing_fields($fields)
		{
			$fields['billing_invoice_type'] = array(
				'label'    => __('Invoice type', 'raffaello-cf-piva-sdi-pec'),
				'required' => true,
				'class'    => array('radio'),
				'clear'    => false,
				'type'     => 'radio',
				'options'  => array(
					'private_invoice'        => __('Invoice with Fiscal Code', 'raffaello-cf-piva-sdi-pec'),
					'professionist_invoice'  => __('Invoice with VAT number + Fiscal Code', 'raffaello-cf-piva-sdi-pec'),
					'invoice'                => __('Invoice', 'raffaello-cf-piva-sdi-pec'),
					'private_school_invoice' => __('Private School', 'raffaello-cf-piva-sdi-pec'),
				),
				'default'  => 'private_invoice',
				'value'    => get_user_meta(get_current_user_id(), 'billing_invoice_type', true),
			);

			// Codice Fiscale: 16 caratteri alfanumerici. Maiuscolo automatico via CSS.
			// pattern client-side allinea alla regexCF server-side.
			$fields['billing_cf'] = array(
				'label'             => __('Fiscal Code', 'raffaello-cf-piva-sdi-pec'),
				'required'          => false,
				'class'             => array('form-row'),
				'clear'             => true,
				'maxlength'         => 16,
				'value'             => get_user_meta(get_current_user_id(), 'billing_cf', true),
				'custom_attributes' => array(
					'pattern'        => '[A-Za-z]{6}[0-9L-NP-Vl-np-v]{2}[A-Za-z][0-9L-NP-Vl-np-v]{2}[A-Za-z][0-9L-NP-Vl-np-v]{3}[A-Za-z]',
					'title'          => __('Fiscal Code: 16 alphanumeric characters', 'raffaello-cf-piva-sdi-pec'),
					'autocapitalize' => 'characters',
					'autocomplete'   => 'off',
				),
			);

			// Partita IVA italiana: 11 cifre, opzionalmente prefisso "IT" (totale 13 char).
			// Il prefisso viene strippato server-side prima di salvare per consistenza DB.
			// inputmode="text" perché "numeric" su mobile nasconde le lettere per il prefisso.
			$fields['billing_piva'] = array(
				'label'             => __('VAT', 'raffaello-cf-piva-sdi-pec'),
				'required'          => false,
				'clear'             => true,
				'class'             => array('form-row update_totals_on_change'),
				'maxlength'         => 13,
				'value'             => get_user_meta(get_current_user_id(), 'billing_piva', true),
				'custom_attributes' => array(
					'pattern'      => '(IT)?[0-9]{11}',
					'title'        => __('VAT: 11 digits (optionally prefixed with IT)', 'raffaello-cf-piva-sdi-pec'),
					'autocomplete' => 'off',
				),
			);

			// PEC: indirizzo email standard, type="email" attiva la keyboard email
			// su mobile e la validazione browser base. maxlength a 254 per RFC 5321.
			$fields['billing_pec'] = array(
				'label'             => __('PEC', 'raffaello-cf-piva-sdi-pec'),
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
			$fields['billing_sdi'] = array(
				'label'             => __('PA CODE', 'raffaello-cf-piva-sdi-pec'),
				'required'          => false,
				'clear'             => false,
				'class'             => array('form-row einvoice-group'),
				'maxlength'         => 7,
				'value'             => get_user_meta(get_current_user_id(), 'billing_sdi', true),
				'custom_attributes' => array(
					'pattern'        => '[A-Za-z0-9]{6,7}',
					'title'          => __('PA Code (SDI): 6 or 7 alphanumeric characters. Use 0000000 if you don\'t have an SDI code.', 'raffaello-cf-piva-sdi-pec'),
					'autocapitalize' => 'characters',
					'autocomplete'   => 'off',
				),
			);

			// Rimuove le opzioni invoice_type non popolate (label vuota = opzione non offerta).
			foreach (array('invoice', 'private_school_invoice', 'private_invoice', 'professionist_invoice') as $opt) {
				if (empty($fields['billing_invoice_type']['options'][$opt])) {
					unset($fields['billing_invoice_type']['options'][$opt]);
				}
			}

			if (
				! $this->force_required
				&& isset($_POST['billing_invoice_type'])
				&& isset($_POST['billing_country'])
				&& sanitize_text_field(wp_unslash($_POST['billing_country'])) === 'IT'
			) {
				$invoice_type = sanitize_text_field(wp_unslash($_POST['billing_invoice_type']));
				switch ($invoice_type) {
					case 'private_invoice':
						$fields['billing_cf']['required']      = true;
						$fields['billing_piva']['required']    = false;
						$fields['billing_company']['required'] = false;
						$fields['billing_pec']['required']     = false;
						$fields['billing_sdi']['required']     = false;
						break;

					case 'invoice':
					case 'private_school_invoice':
						$fields['billing_cf']['required']      = false;
						$fields['billing_piva']['required']    = true;
						$fields['billing_company']['required'] = true;
						$fields['billing_pec']['required']     = true;
						$fields['billing_sdi']['required']     = false;
						break;

					case 'professionist_invoice':
						$fields['billing_cf']['required']      = true;
						$fields['billing_piva']['required']    = true;
						$fields['billing_company']['required'] = false;
						$fields['billing_pec']['required']     = true;
						$fields['billing_sdi']['required']     = false;
						break;
				}
			}

			// Ordinamento campi checkout VIES ready.
			// Guard isset(): alcuni temi/plug-in rimuovono billing_phone/email/company,
			// scrivere senza guard genera warning "undefined index" su PHP 8+.
			if (isset($fields['billing_phone'])) {
				$fields['billing_phone']['clear'] = true;
				$fields['billing_phone']['class'] = array('form-row');
			}
			if (isset($fields['billing_email'])) {
				$fields['billing_email']['clear'] = true;
				$fields['billing_email']['class'] = array('form-row');
			}
			if (isset($fields['billing_city'])) {
				$fields['billing_city']['clear'] = true;
				$fields['billing_city']['class'] = array('form-row-first');
			}
			$fields['billing_cf']['clear'] = true;
			$fields['billing_cf']['class'] = array('form-row-wide');
			if (isset($fields['billing_company'])) {
				$fields['billing_company']['clear'] = true;
				$fields['billing_company']['class'] = array('form-row-wide');
			}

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

		public function admin_billing_field($fields)
		{
			$fields['invoice_type'] = array(
				'label'         => __('Invoice type', 'raffaello-cf-piva-sdi-pec'),
				'show'          => false,
				'wrapper_class' => 'form-field-wide',
				'type'          => 'select',
				'options'       => array(
					'invoice'                => __('Invoice', 'raffaello-cf-piva-sdi-pec'),
					'private_school_invoice' => __('Private School', 'raffaello-cf-piva-sdi-pec'),
					'private_invoice'        => __('Invoice with Fiscal Code', 'raffaello-cf-piva-sdi-pec'),
					'professionist_invoice'  => __('Invoice with VAT number + Fiscal Code', 'raffaello-cf-piva-sdi-pec'),
				),
			);
			$fields['cf']   = array('label' => __('Fiscal Code', 'raffaello-cf-piva-sdi-pec'), 'wrapper_class' => 'form-field-wide', 'show' => false);
			$fields['piva'] = array('label' => __('VAT', 'raffaello-cf-piva-sdi-pec'),         'wrapper_class' => 'form-field-wide', 'show' => false);
			$fields['pec']  = array('label' => __('PEC', 'raffaello-cf-piva-sdi-pec'),         'wrapper_class' => 'form-field-wide', 'show' => false);
			$fields['sdi']  = array('label' => __('PA CODE', 'raffaello-cf-piva-sdi-pec'),     'wrapper_class' => 'form-field-wide', 'show' => false);

			return $fields;
		}

		public function customer_meta_fields($fields)
		{
			$fields['billing']['fields']['billing_invoice_type'] = array(
				'label'       => __('Invoice type', 'raffaello-cf-piva-sdi-pec'),
				'type'        => 'radio',
				'options'     => array(
					'invoice'                => __('Invoice', 'raffaello-cf-piva-sdi-pec'),
					'private_school_invoice' => __('Private School', 'raffaello-cf-piva-sdi-pec'),
					'private_invoice'        => __('Invoice with Fiscal Code', 'raffaello-cf-piva-sdi-pec'),
					'professionist_invoice'  => __('Invoice with VAT number + Fiscal Code', 'raffaello-cf-piva-sdi-pec'),
				),
				'description' => '',
			);
			$fields['billing']['fields']['billing_cf']   = array('label' => __('Fiscal Code', 'raffaello-cf-piva-sdi-pec'), 'description' => '');
			$fields['billing']['fields']['billing_piva'] = array('label' => __('VAT number', 'raffaello-cf-piva-sdi-pec'),  'description' => '');
			$fields['billing']['fields']['billing_pec']  = array('label' => __('PEC', 'raffaello-cf-piva-sdi-pec'),         'description' => '');
			$fields['billing']['fields']['billing_sdi']  = array('label' => __('PA CODE', 'raffaello-cf-piva-sdi-pec'),     'description' => '');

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

			$invoice_type    = isset($_POST['billing_invoice_type']) ? sanitize_text_field(wp_unslash($_POST['billing_invoice_type'])) : '';
			$billing_country = isset($_POST['billing_country']) ? sanitize_text_field(wp_unslash($_POST['billing_country'])) : '';

			$pivaTypes = array('invoice', 'private_school_invoice', 'professionist_invoice');
			$cfTypes   = array('private_invoice', 'professionist_invoice');

			// P.IVA
			if (in_array($invoice_type, $pivaTypes, true)) {
				$billing_piva = preg_replace('/\s+/', '', sanitize_text_field(wp_unslash($_POST['billing_piva'] ?? '')));
				if (! empty($billing_piva) && ! $this->check_piva($billing_piva)) {
					wc_add_notice(
						sprintf(
							/* translators: %1$s: VAT number entered by user */
							__('VAT Number %1$s is not correct', 'raffaello-cf-piva-sdi-pec'),
							'<strong>' . esc_html($this->truncate_for_display(strtoupper($billing_piva))) . '</strong>'
						),
						'error'
					);
				}
			}

			// Codice Fiscale (solo per residenti IT)
			if (in_array($invoice_type, $cfTypes, true) && $billing_country === 'IT') {
				$billing_cf = preg_replace('/\s+/', '', sanitize_text_field(wp_unslash($_POST['billing_cf'] ?? '')));
				if (! empty($billing_cf) && ! $this->check_cf($billing_cf)) {
					wc_add_notice(
						sprintf(
							/* translators: %1$s: Tax ID number entered by user */
							__('Tax Identification Number %1$s is not correct', 'raffaello-cf-piva-sdi-pec'),
							'<strong>' . esc_html($this->truncate_for_display(strtoupper($billing_cf))) . '</strong>'
						),
						'error'
					);
				}
			}

			// PEC e SDI (richiesti per fatturazione elettronica B2B)
			if (in_array($invoice_type, $pivaTypes, true)) {
				$billing_pec = sanitize_text_field(wp_unslash($_POST['billing_pec'] ?? ''));
				if (! empty($billing_pec) && ! $this->check_pec($billing_pec)) {
					wc_add_notice(
						sprintf(
							/* translators: %1$s: PEC email entered by user */
							__('PEC %1$s is not a valid email address', 'raffaello-cf-piva-sdi-pec'),
							'<strong>' . esc_html($this->truncate_for_display($billing_pec)) . '</strong>'
						),
						'error'
					);
				}

				$billing_sdi = preg_replace('/\s+/', '', sanitize_text_field(wp_unslash($_POST['billing_sdi'] ?? '')));
				if (! empty($billing_sdi) && ! $this->check_sdi($billing_sdi)) {
					wc_add_notice(
						sprintf(
							/* translators: %1$s: SDI code entered by user */
							__('PA Code (SDI) %1$s is not correct: must be 6 or 7 uppercase alphanumeric characters', 'raffaello-cf-piva-sdi-pec'),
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

		/**
		 * Per la pagina My Account / Address i meta lato cliente NON hanno underscore:
		 * WC salva user_meta come 'billing_*' (versione precedente del plugin usava
		 * '_billing_*' — convenzione order_meta, sbagliata per user_meta — provocando
		 * la perdita dei dati italiani nel render dell'indirizzo).
		 */
		public function my_account_my_address_formatted_address($fields, $customer_id, $type)
		{
			if ($type === 'billing') {
				$fields['invoice_type'] = get_user_meta($customer_id, 'billing_invoice_type', true);
				$fields['cf']           = get_user_meta($customer_id, 'billing_cf', true);
				$fields['piva']         = get_user_meta($customer_id, 'billing_piva', true);
				$fields['pec']          = get_user_meta($customer_id, 'billing_pec', true);
				$fields['sdi']          = get_user_meta($customer_id, 'billing_sdi', true);
			}
			return $fields;
		}

		public function formatted_address_replacements($address, $args)
		{
			$address['{invoice_type}'] = '';
			$address['{cf}']           = '';
			$address['{piva}']         = '';
			$address['{pec}']          = '';
			$address['{sdi}']          = '';

			$invoice_type = $args['invoice_type'] ?? '';
			if (empty($invoice_type)) {
				return $address;
			}

			// Fallback ?? '' su tutte le chiavi: woocommerce_formatted_address_replacements
			// gira anche per indirizzi non-IT in cui le chiavi italiane non esistono.
			$country = $args['country'] ?? '';
			$cf      = strtoupper($args['cf']   ?? '');
			$piva    = strtoupper($args['piva'] ?? '');
			$pec     = $args['pec']             ?? '';
			$sdi     = strtoupper($args['sdi']  ?? '');

			switch ($invoice_type) {
				case 'private_invoice':
					$address['{cf}'] = __('Fiscal code', 'raffaello-cf-piva-sdi-pec') . ': ' . $cf;
					break;

				case 'invoice':
				case 'private_school_invoice':
					$address['{piva}'] = __('VAT', 'raffaello-cf-piva-sdi-pec') . ': ' . $country . $piva;
					$address['{pec}']  = __('PEC', 'raffaello-cf-piva-sdi-pec') . ': ' . $pec;
					$address['{sdi}']  = __('PA CODE', 'raffaello-cf-piva-sdi-pec') . ': ' . $sdi;
					break;

				case 'professionist_invoice':
					$address['{cf}']   = __('Fiscal code', 'raffaello-cf-piva-sdi-pec') . ': ' . $cf;
					$address['{piva}'] = __('VAT', 'raffaello-cf-piva-sdi-pec') . ': ' . $country . $piva;
					$address['{pec}']  = __('PEC', 'raffaello-cf-piva-sdi-pec') . ': ' . $pec;
					$address['{sdi}']  = __('PA CODE', 'raffaello-cf-piva-sdi-pec') . ': ' . $sdi;
					break;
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
		 */
		public function localisation_address_format($formats)
		{
			$formats['IT'] .= "\n\n{cf}\n\n{piva}\n\n{pec}\n\n{sdi}";
			return $formats;
		}

		public function found_customer_details($customer_data)
		{
			// L'endpoint AJAX woocommerce_get_customer_details verifica nonce e
			// capability internamente PRIMA di chiamare questo filtro, quindi non
			// serve un secondo check qui — è autorizzato dal core WC.
			$user_id = isset($_POST['user_id']) ? absint(wp_unslash($_POST['user_id'])) : 0;
			if ($user_id <= 0) {
				return $customer_data;
			}

			$umeta = get_user_meta($user_id);
			$customer_data['billing_invoice_type'] = $this->get_value($umeta, 'billing_invoice_type');
			$customer_data['billing_cf']           = $this->get_value($umeta, 'billing_cf');
			$customer_data['billing_piva']         = $this->get_value($umeta, 'billing_piva');
			$customer_data['billing_pec']          = $this->get_value($umeta, 'billing_pec');
			$customer_data['billing_sdi']          = $this->get_value($umeta, 'billing_sdi');
			return $customer_data;
		}

		/**
		 * Aggiunge la colonna "Invoice or Receipt" alla lista ordini legacy.
		 * Lasciata per retro-compatibilità con installazioni che NON hanno ancora
		 * attivato HPOS; verrà rimossa quando la migrazione a HPOS è completa.
		 */
		public function custom_column($columns)
		{
			return array_slice($columns, 0, 2, true)
				+ array('invoice_type' => '<span class="status_head tips" data-tip="' . esc_attr__('Invoice type', 'raffaello-cf-piva-sdi-pec') . '">' . esc_html__('Invoice or Receipt', 'raffaello-cf-piva-sdi-pec') . '</span>')
				+ array_slice($columns, 2, count($columns) - 1, true);
		}

		public function custom_column_data($column, $post_id)
		{
			if ($column !== 'invoice_type') {
				return $column;
			}
			$order = wc_get_order($post_id);
			$invoice_type = $order ? $order->get_meta('_billing_invoice_type') : '';
			$this->render_invoice_type_icon($invoice_type);
			return $column;
		}

		/** HPOS: aggiunge la colonna custom alla lista ordini. */
		public function hpos_custom_column($columns)
		{
			return array_slice($columns, 0, 2, true)
				+ array('invoice_type' => esc_html__('Invoice or Receipt', 'raffaello-cf-piva-sdi-pec'))
				+ array_slice($columns, 2, null, true);
		}

		/** HPOS: mostra i dati nella colonna custom. */
		public function hpos_custom_column_data($column, $order)
		{
			if ($column !== 'invoice_type' || ! is_a($order, 'WC_Order')) {
				return;
			}
			$this->render_invoice_type_icon($order->get_meta('_billing_invoice_type'));
		}

		/**
		 * Renderizza l'icona dashicon colorata associata al tipo fattura.
		 * Centralizzata per evitare duplicazione tra colonna legacy e HPOS.
		 * Il colore esce da esc_attr per evitare CSS-injection se in futuro
		 * il meta venisse manipolato esternamente.
		 */
		private function render_invoice_type_icon($invoice_type)
		{
			switch ($invoice_type) {
				case 'invoice':
					$label = __('Invoice', 'raffaello-cf-piva-sdi-pec');
					$color = 'f90000';
					break;
				case 'private_school_invoice':
					$label = __('Private School', 'raffaello-cf-piva-sdi-pec');
					$color = 'd48104';
					break;
				case 'private_invoice':
					$label = __('Invoice with Fiscal Code', 'raffaello-cf-piva-sdi-pec');
					$color = '270dff';
					break;
				case 'professionist_invoice':
					$label = __('Invoice with VAT number + Fiscal Code', 'raffaello-cf-piva-sdi-pec');
					$color = '0f6f02';
					break;
				default:
					$label = '-';
					$color = '';
			}
			printf(
				'<i style="color:#%s" class="dashicons dashicons-media-document tips" data-tip="%s"></i>',
				esc_attr($color),
				esc_attr($label)
			);
		}
	}

endif;

// Istanziazione su plugins_loaded (prio 20) — garantisce che WooCommerce sia già
// caricato (WC si registra a prio 10) e che is_wc_active() risponda correttamente.
// Mantenuto $wcpivacf_IT globale per retro-compatibilità con eventuale codice
// esterno che accede all'istanza tramite variabile globale.
add_action('plugins_loaded', function () {
	global $wcpivacf_IT;
	$wcpivacf_IT = WC_Piva_Cf_Invoice_Ita::instance();
}, 20);

// Declare compatibility with WooCommerce custom order tables (HPOS).
add_action('before_woocommerce_init', function () {
	if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			__FILE__,
			true
		);
	}
});
