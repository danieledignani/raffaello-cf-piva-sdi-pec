<?php
/**
 * Cleanup dei campi billing italiani salvati in user_meta.
 *
 * Comando WP-CLI: `wp raffaello cleanup`
 *
 * Modalità:
 *   --dry-run     (default) mostra cosa farebbe senza scrivere
 *   --live        applica le modifiche al database
 *   --notify      invia email agli utenti con campi richiesti mancanti dopo cleanup
 *                 (sicuro anche in dry-run: senza --live non spedisce nulla)
 *   --user=ID     limita l'esecuzione a un singolo utente (debug)
 *
 * Esempi:
 *   wp raffaello cleanup
 *   wp raffaello cleanup --live
 *   wp raffaello cleanup --live --notify
 *
 * Regole conservative: vedi commento di Raffaello_Billing_Cleanup_Command::process_user.
 *
 * Caricato solo se WP_CLI è disponibile (vedi raffaello-wc-cf-piva.php).
 */

if (! defined('ABSPATH')) exit;
if (! defined('WP_CLI') || ! WP_CLI) return;

class Raffaello_Billing_Cleanup_Command
{
	/** @var WC_Piva_Cf_Invoice_Ita */
	private $plugin;

	private $dry_run = true;
	private $notify  = false;

	private $stats = array(
		'users_processed'  => 0,
		'users_changed'    => 0,
		'normalized'       => 0,
		'cf_piva_swapped'  => 0,
		'pec_fixed'        => 0,
		'cleared_garbage'  => 0,
		'emails_sent'      => 0,
		'emails_skipped'   => 0,
		'manual_review'    => 0,
	);

	/** Valori "spazzatura" da azzerare quando trovati in qualunque campo italiano. */
	private $garbage_stoplist = array(
		'no', 'nessuna', 'nessuno', 'roma', 'milano', 'napoli', 'firenze',
		'-', '_', '.', '0', '00', '000', '0000', '00000', '000000',
		'pec', 'cf', 'piva',
		'na', 'n.a.', 'nd', 'n.d.',
		'-//-', '???', 'xxx',
	);

	/**
	 * Entry point del comando WP-CLI.
	 *
	 * ## OPTIONS
	 *
	 * [--live]
	 * : Applica le modifiche al database. Senza questa flag è dry-run.
	 *
	 * [--notify]
	 * : Invia email agli utenti con campi richiesti mancanti. In dry-run le email
	 *   vengono solo elencate, non spedite.
	 *
	 * [--user=<id>]
	 * : Processa un singolo utente per debug.
	 */
	public function __invoke($args, $assoc_args)
	{
		global $wcpivacf_IT;

		if (! ($wcpivacf_IT instanceof WC_Piva_Cf_Invoice_Ita)) {
			WP_CLI::error('Plugin raffaello-cf-piva-sdi-pec non istanziato. Verifica che sia attivo.');
		}
		$this->plugin  = $wcpivacf_IT;
		$this->dry_run = ! isset($assoc_args['live']);
		$this->notify  = isset($assoc_args['notify']);

		WP_CLI::line(sprintf(
			'Modalità: %s%s',
			$this->dry_run ? WP_CLI::colorize('%YDRY-RUN%n') : WP_CLI::colorize('%RLIVE (scrittura DB)%n'),
			$this->notify ? ($this->dry_run ? ' + EMAIL (preview)' : ' + EMAIL') : ''
		));

		$user_ids = $this->fetch_target_users(isset($assoc_args['user']) ? (int) $assoc_args['user'] : null);
		WP_CLI::line(sprintf('Utenti da analizzare: %d', count($user_ids)));

		$progress = WP_CLI\Utils\make_progress_bar('Cleanup', count($user_ids));
		foreach ($user_ids as $user_id) {
			$this->process_user((int) $user_id);
			$progress->tick();
		}
		$progress->finish();

		$this->print_report();
	}

	/**
	 * Recupera gli utenti che hanno almeno un campo italiano non vuoto.
	 * Evita di scansionare tutti gli utenti WP — solo quelli rilevanti.
	 */
	private function fetch_target_users($single_user = null)
	{
		global $wpdb;

		if ($single_user !== null) {
			return array($single_user);
		}

		return $wpdb->get_col($wpdb->prepare(
			"SELECT DISTINCT user_id
			 FROM {$wpdb->usermeta}
			 WHERE meta_key IN (%s, %s, %s, %s)
			   AND meta_value <> ''",
			'billing_cf',
			'billing_piva',
			'billing_sdi',
			'billing_pec'
		));
	}

	/**
	 * Applica le regole di cleanup a un singolo utente.
	 *
	 * REGOLE (in ordine, ciascuna idempotente):
	 *  1. Normalize trim + uppercase su CF/P.IVA/SDI. PEC solo trim (le email
	 *     mantengono case nel local-part secondo RFC, anche se nella pratica
	 *     i provider sono case-insensitive).
	 *  2. Se billing_cf contiene una P.IVA valida (regex 11 + Luhn) e billing_piva
	 *     è vuoto → swap.
	 *  3. Se billing_piva contiene un CF valido (regex + omocodia) e billing_cf
	 *     è vuoto → swap.
	 *  4. PEC: strip trailing dot, strip whitespace interni; se diventa valida la mantiene.
	 *  5. Spazzatura: valori in stoplist o singolo carattere → azzera il campo.
	 *  6. Email: se invoice_type richiede X ma X è vuoto/invalido → coda notifica.
	 */
	private function process_user($user_id)
	{
		$this->stats['users_processed']++;

		$original = array(
			'cf'   => (string) get_user_meta($user_id, 'billing_cf', true),
			'piva' => (string) get_user_meta($user_id, 'billing_piva', true),
			'sdi'  => (string) get_user_meta($user_id, 'billing_sdi', true),
			'pec'  => (string) get_user_meta($user_id, 'billing_pec', true),
		);
		$invoice_type = (string) get_user_meta($user_id, 'billing_invoice_type', true);

		// Rule 1: normalize
		$cf   = strtoupper(trim($original['cf']));
		$piva = strtoupper(trim($original['piva']));
		$sdi  = strtoupper(trim($original['sdi']));
		$pec  = trim($original['pec']);

		$changes = array();
		foreach (array('cf' => $cf, 'piva' => $piva, 'sdi' => $sdi, 'pec' => $pec) as $f => $v) {
			if ($original[$f] !== '' && $original[$f] !== $v) {
				$changes[] = "normalize.$f: '" . $this->preview($original[$f]) . "' → '" . $this->preview($v) . "'";
				$this->stats['normalized']++;
			}
		}

		// Rule 2 & 3: CF↔P.IVA swap
		if ($this->plugin->check_piva($cf) && $piva === '') {
			$changes[] = "swap.cf→piva: '$cf'";
			$piva = $cf;
			$cf   = '';
			$this->stats['cf_piva_swapped']++;
		}
		if ($this->plugin->check_cf($piva) && $cf === '') {
			$changes[] = "swap.piva→cf: '$piva'";
			$cf   = $piva;
			$piva = '';
			$this->stats['cf_piva_swapped']++;
		}

		// Rule 4: PEC fix typo
		if ($pec !== '' && ! $this->plugin->check_pec($pec)) {
			$candidate = preg_replace('/\s+/', '', rtrim($pec, '.'));
			if ($candidate !== $pec && $this->plugin->check_pec($candidate)) {
				$changes[] = "pec.fix-typo: '$pec' → '$candidate'";
				$pec = $candidate;
				$this->stats['pec_fixed']++;
			}
		}

		// Rule 5: garbage
		$fields = array('cf' => &$cf, 'piva' => &$piva, 'sdi' => &$sdi, 'pec' => &$pec);
		foreach ($fields as $name => &$value) {
			if ($value === '') continue;
			$lc = strtolower($value);
			if (in_array($lc, $this->garbage_stoplist, true) || strlen($value) === 1) {
				$changes[] = "clear.$name: '$value' (garbage)";
				$value = '';
				$this->stats['cleared_garbage']++;
			}
		}
		unset($value);

		// Cosa rimane invalido dopo cleanup → richiede review/email
		$invalid_after = $this->collect_invalid_fields($invoice_type, $cf, $piva, $sdi, $pec);
		if (! empty($invalid_after)) {
			$this->stats['manual_review']++;
		}

		// Persisti modifiche
		if (! empty($changes)) {
			$this->stats['users_changed']++;
			WP_CLI::debug(sprintf('User %d: %s', $user_id, implode(' | ', $changes)));

			if (! $this->dry_run) {
				if ($cf   !== $original['cf'])   update_user_meta($user_id, 'billing_cf', $cf);
				if ($piva !== $original['piva']) update_user_meta($user_id, 'billing_piva', $piva);
				if ($sdi  !== $original['sdi'])  update_user_meta($user_id, 'billing_sdi', $sdi);
				if ($pec  !== $original['pec'])  update_user_meta($user_id, 'billing_pec', $pec);
			}
		}

		// Email solo se NOTIFY è attivo e l'utente ha campi mancanti
		if ($this->notify && ! empty($invalid_after)) {
			$this->maybe_send_notification($user_id, $invalid_after);
		}
	}

	/**
	 * Determina quali campi sono REQUIRED per il tipo fattura scelto e ritorna
	 * un array dei field_name che sono vuoti o invalidi.
	 *
	 * Lo schema coincide con quello applicato in piva_checkout_field_process().
	 */
	private function collect_invalid_fields($invoice_type, $cf, $piva, $sdi, $pec)
	{
		$pivaTypes = array('invoice', 'private_school_invoice', 'professionist_invoice');
		$cfTypes   = array('private_invoice', 'professionist_invoice');

		$invalid = array();
		if (in_array($invoice_type, $pivaTypes, true)) {
			if (! $this->plugin->check_piva($piva)) $invalid[] = 'P.IVA';
			if (! $this->plugin->check_pec($pec))   $invalid[] = 'PEC';
		}
		if (in_array($invoice_type, $cfTypes, true)) {
			if (! $this->plugin->check_cf($cf)) $invalid[] = 'Codice Fiscale';
		}
		return $invalid;
	}

	/**
	 * Invia email all'utente con lista dei campi da correggere.
	 *
	 * Throttling: registra _raffaello_cleanup_notified_at e non re-invia
	 * entro 30 giorni (evita spam su run ripetute).
	 */
	private function maybe_send_notification($user_id, $invalid_fields)
	{
		$user = get_userdata($user_id);
		if (! $user || empty($user->user_email)) {
			$this->stats['emails_skipped']++;
			return;
		}

		$already = (int) get_user_meta($user_id, '_raffaello_cleanup_notified_at', true);
		if ($already > 0 && (time() - $already) < 30 * DAY_IN_SECONDS) {
			WP_CLI::debug(sprintf('User %d: skip notify (già notificato %s)', $user_id, gmdate('Y-m-d', $already)));
			$this->stats['emails_skipped']++;
			return;
		}

		$subject = sprintf(
			/* translators: %s: site name */
			__('[%s] Aggiorna i tuoi dati di fatturazione', 'raffaello-cf-piva-sdi-pec'),
			wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
		);

		$account_url = wc_get_endpoint_url('edit-address', 'billing', wc_get_page_permalink('myaccount'));

		$lines = array(
			sprintf(__('Ciao %s,', 'raffaello-cf-piva-sdi-pec'), $user->display_name ?: $user->user_email),
			'',
			__('Abbiamo aggiornato il sistema di fatturazione del nostro sito e abbiamo notato che alcuni dei tuoi dati richiedono una correzione per poter completare correttamente i prossimi acquisti:', 'raffaello-cf-piva-sdi-pec'),
			'',
			'  • ' . implode("\n  • ", $invalid_fields),
			'',
			__('Puoi aggiornarli rapidamente da questa pagina:', 'raffaello-cf-piva-sdi-pec'),
			$account_url,
			'',
			__('Senza questa correzione, il sistema potrebbe non accettare il prossimo ordine. Ti basterà un minuto.', 'raffaello-cf-piva-sdi-pec'),
			'',
			__('Grazie per la collaborazione.', 'raffaello-cf-piva-sdi-pec'),
		);
		$body = implode("\n", $lines);

		if ($this->dry_run) {
			WP_CLI::log(sprintf('[DRY-RUN email] to %s — campi: %s', $user->user_email, implode(', ', $invalid_fields)));
			$this->stats['emails_sent']++; // contiamo "che sarebbero state inviate"
			return;
		}

		$sent = wp_mail($user->user_email, $subject, $body);
		if ($sent) {
			update_user_meta($user_id, '_raffaello_cleanup_notified_at', time());
			$this->stats['emails_sent']++;
		} else {
			$this->stats['emails_skipped']++;
			WP_CLI::warning(sprintf('Invio fallito per user %d (%s)', $user_id, $user->user_email));
		}

		// Rate limit soft: 100ms tra invii per non saturare SMTP/MTA del provider.
		usleep(100000);
	}

	private function preview($value, $max = 40)
	{
		$value = (string) $value;
		if (strlen($value) <= $max) return $value;
		return substr($value, 0, $max) . '…';
	}

	private function print_report()
	{
		WP_CLI::line('');
		WP_CLI::line('===== REPORT =====');
		WP_CLI::line(sprintf('Utenti analizzati:           %d', $this->stats['users_processed']));
		WP_CLI::line(sprintf('Utenti con modifiche:        %d', $this->stats['users_changed']));
		WP_CLI::line(sprintf('Normalizzazioni (trim/upper): %d', $this->stats['normalized']));
		WP_CLI::line(sprintf('Swap CF↔P.IVA:               %d', $this->stats['cf_piva_swapped']));
		WP_CLI::line(sprintf('PEC corrette (typo):         %d', $this->stats['pec_fixed']));
		WP_CLI::line(sprintf('Spazzatura azzerata:         %d', $this->stats['cleared_garbage']));
		WP_CLI::line(sprintf('Utenti con campi ancora KO:  %d', $this->stats['manual_review']));
		if ($this->notify) {
			WP_CLI::line(sprintf('Email inviate:               %d', $this->stats['emails_sent']));
			WP_CLI::line(sprintf('Email saltate:               %d', $this->stats['emails_skipped']));
		}
		WP_CLI::line('');

		if ($this->dry_run) {
			WP_CLI::success('Dry-run completato. Esegui con --live per applicare le modifiche.');
		} else {
			WP_CLI::success('Cleanup applicato al database.');
		}
	}
}

WP_CLI::add_command('raffaello cleanup', 'Raffaello_Billing_Cleanup_Command');
