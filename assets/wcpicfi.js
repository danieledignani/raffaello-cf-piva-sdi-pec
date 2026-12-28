/**
 * Frontend JS per i campi italiani al checkout.
 *
 * Due responsabilità:
 *
 * 1) Visibility/required dei campi (CF/P.IVA/PEC/SDI) in base al tipo fattura.
 *    Logica originale storica, mantenuta invariata.
 *
 * 2) Validazione client-side con setCustomValidity() + messaggio inline rosso.
 *    Serve a bloccare il passaggio di step in Flux Checkout (multi-step) prima
 *    che l'utente arrivi al pagamento e veda l'errore solo lì. setCustomValidity
 *    fa fallire form.checkValidity() — Flux respetta il check HTML5 nativo per
 *    decidere se permettere la transizione di step.
 *
 *    Implementiamo gli stessi algoritmi del PHP (regex CF, Luhn P.IVA con strip
 *    IT prefix, regex SDI, regex email PEC). Il carattere di controllo del CF
 *    resta server-side per evitare duplicazione di logica pesante: la
 *    validazione client filtra solo errori grossolani di formato.
 */

(function () {
	'use strict';

	var i18n = window.wcpicfi || {};

	// ============== Validazione (puri, senza side-effects) ==============

	function stripITPrefix(piva) {
		return String(piva).replace(/^IT\s*/i, '').trim();
	}

	function validateCF(value) {
		value = String(value).trim().toUpperCase();
		if (value === '') return null;
		return /^[A-Z]{6}[0-9L-NP-V]{2}[A-Z][0-9L-NP-V]{2}[A-Z][0-9L-NP-V]{3}[A-Z]$/.test(value);
	}

	function validatePIVA(value) {
		value = stripITPrefix(value);
		if (value === '') return null;
		if (!/^[0-9]{11}$/.test(value)) return false;
		var sum = 0;
		for (var i = 0; i < 11; i++) {
			var digit = parseInt(value.charAt(i), 10);
			if (i % 2 === 0) {
				sum += digit;
			} else {
				var doubled = digit * 2;
				sum += doubled > 9 ? doubled - 9 : doubled;
			}
		}
		return sum % 10 === 0;
	}

	function validateSDI(value) {
		value = String(value).trim().toUpperCase();
		if (value === '') return null;
		return /^[A-Z0-9]{6,7}$/.test(value);
	}

	function validatePEC(value) {
		value = String(value).trim();
		if (value === '') return null;
		if (value.length > 254) return false;
		return /^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/.test(value);
	}

	// ============== UI feedback ==============
	// setCustomValidity('') = field considerato valido dal browser
	// setCustomValidity('msg') = field invalido, browser blocca submit + Flux step
	//
	// Per evitare DOPPI messaggi (uno di WC "campo richiesto" + uno nostro custom)
	// riusiamo lo stesso <span class="error"> che WC/Flux già creano. Così c'è
	// un solo messaggio e lo styling è quello del tema, coerente con gli altri
	// campi del checkout.

	function getOrCreateErrorSpan($wrapper) {
		var $err = $wrapper.find('> span.error').first();
		if ($err.length === 0) {
			$err = jQuery('<span class="error" aria-hidden="true" aria-live="polite"></span>');
			$wrapper.append($err);
		}
		return $err;
	}

	function applyValidationState($wrapper, inputEl, isValid, errorMessage) {
		var $err = getOrCreateErrorSpan($wrapper);

		if (isValid === null) {
			// Campo vuoto: non tocchiamo l'errore, lasciamo che la logica WC
			// "validate-required" gestisca eventuale "campo richiesto".
			inputEl.setCustomValidity('');
			return;
		}
		if (isValid) {
			inputEl.setCustomValidity('');
			$wrapper.removeClass('woocommerce-invalid woocommerce-invalid-required-field');
			$wrapper.addClass('woocommerce-validated');
			// Nascondiamo l'errore (text empty + aria-hidden true): se WC dovesse
			// re-injectarlo, il nostro prossimo evento blur lo rigestisce.
			$err.attr('aria-hidden', 'true').text('');
			return;
		}
		// Invalid: sovrascrivi il messaggio di WC col nostro più specifico.
		inputEl.setCustomValidity(errorMessage);
		$wrapper.removeClass('woocommerce-validated');
		$wrapper.addClass('woocommerce-invalid woocommerce-invalid-required-field');
		$err.attr({ 'aria-hidden': 'false', 'aria-live': 'polite' }).text(errorMessage);
	}

	function attachValidator(fieldId, validator, errorKey) {
		var msg = i18n[errorKey] || 'Invalid';
		// Event delegation per sopravvivere ai re-render AJAX di WC (update_checkout).
		jQuery(document).on('blur change input', '#' + fieldId, function () {
			var $wrapper = jQuery('#' + fieldId + '_field');
			var result = validator(this.value);
			applyValidationState($wrapper, this, result, msg);
		});
	}

	// ============== Visibility/required logica (storica) ==============

	function applyInvoiceTypeVisibility() {
		var $ = jQuery;
		if ($('#billing_country').val() !== 'IT') return;

		var type = $("input[name='billing_invoice_type']:checked").val();
		switch (type) {
			case 'invoice':
			case 'private_school_invoice':
				$('#billing_company_field').show().addClass('validate-required');
				$('#billing_piva_field').show().addClass('validate-required');
				$('.woocommerce #billing_pec_field').show().addClass('validate-required');
				$('.woocommerce #billing_sdi_field').show().removeClass('validate-required');
				$('.woocommerce #billing_cf_field').hide().removeClass('validate-required');
				appendRequiredAbbr('#billing_piva_field');
				appendRequiredAbbr('#billing_company_field');
				appendRequiredAbbr('#billing_pec_field');
				break;
			case 'professionist_invoice':
				$('#billing_company_field').show().removeClass('validate-required');
				$('#billing_piva_field').show().addClass('validate-required');
				$('.woocommerce #billing_pec_field').show().addClass('validate-required');
				$('#billing_cf_field').show().addClass('validate-required');
				$('.woocommerce #billing_sdi_field').show().removeClass('validate-required');
				appendRequiredAbbr('#billing_piva_field');
				appendRequiredAbbr('#billing_cf_field');
				appendRequiredAbbr('#billing_pec_field');
				$('.woocommerce #billing_company_field abbr.required').remove();
				break;
			case 'private_invoice':
			default:
				$('#billing_company_field').hide().removeClass('validate-required');
				$('.woocommerce #billing_piva_field').hide().removeClass('validate-required');
				$('.woocommerce #billing_pec_field').show().removeClass('validate-required');
				$('.woocommerce #billing_sdi_field').hide().removeClass('validate-required');
				$('.woocommerce #billing_cf_field').show().addClass('validate-required');
				appendRequiredAbbr('#billing_cf_field');
				$('.woocommerce #billing_pec_field abbr.required').remove();
				break;
		}
	}

	function appendRequiredAbbr(selector) {
		var $label = jQuery(selector + ' label');
		if ($label.find('abbr.required').length === 0) {
			$label.append('<abbr class="required" title="obbligatorio">*</abbr>');
		}
	}

	// ============== Init ==============

	jQuery(document).ready(function ($) {
		$('.force_required label').append('<abbr class="required" title="obbligatorio">*</abbr>');

		$(document).on('change', '#billing_invoice_type_field', applyInvoiceTypeVisibility);

		attachValidator('billing_cf',   validateCF,   'incorrect_cf');
		attachValidator('billing_piva', validatePIVA, 'incorrect_piva');
		attachValidator('billing_pec',  validatePEC,  'incorrect_pec');
		attachValidator('billing_sdi',  validateSDI,  'incorrect_sdi');

		$(window).on('load', function () {
			$('#billing_invoice_type_field').change();
		});
	});

})();
