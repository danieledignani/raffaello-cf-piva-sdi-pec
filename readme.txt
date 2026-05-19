=== Plugin Name ===
Tags: woocommerce, e-commerce, partita iva, codice fiscale, woo,fattura PDF, ricevuta PDF, WooCommerce PDF, Woocommerce PDF Invoices & Packing Slips, Fattura elettronica, XML, Fatturazione elettronica, dot4all   
Requires at least: 5.0.0
Requires PHP: 8
Tested up to: 6.0
Requires WooCommerce at least: 9.0
Stable tag: 1.1.0

Il plugin che ti permette di rendere WooCommerce adatto al mercato italiano con l’inserimento del C.F. e della Partita IVA

== Description ==

Rende Woocommerce adeguato al mercato italiano e permette la gestione della Fatturazione Elettronica. Aggiunge i campi P.IVA, CF, PEC e Codice Identificativo in base alla tipologia di fattura richiesta. Fondamentale per Aziende, Ditte Individuali, Liberi Professionisti e Privati. Possibilità di generare anche Ricevute.
<br /><br /> 
Versione di Woocommerce richiesta: 9.0<br />
Testato fino alla versione di Woocommerce: 10.0.4<br /><br />

Grazie al plugin è possibile:

* Aggiungere i campi relativi alla Fatturazione Elettronica: Codice Identificativo e PEC utili per l'export della <b>Fattura Elettronica in XML possibile con la versione PRO in vigore dal 1 gennaio 2019</b>
* Check VIES delle partite iva comunitarie automatico al checkout - in caso di azienda comunitaria rimuove l'imposta al checkout
* Inserire in fase di checkout i campi Codice Fiscale e Partita IVA
* Scegliere la tipologia di cliente (Privato, Azienda, Libero Professionista) che sta effettuando l’acquisto
* Modificare in amministrazione i campi Codice Fiscale e Partita IVA
* Ricevere nel dettaglio ordine e via mail i campi C.F e P.IVA creati
* Generare automaticamente la fattura/ricevuta lato amministrazione grazie al plugin WooCommerce PDF Invoices & Packing Slips</i>.
Credits & Copyrights: labdav • the plugin is a fork of WooCommerce PDF Invoices Italian Add-on
<br />

Per acquistare la versione PRO vai <a href="http://dot4all.it/prodotto/plugin-woocommerce-p-iva-e-codice-fiscale-per-italia-pro/" title="plugin woocommerce partita iva e codice fiscale per italia PRO" alt="plugin woocommerce partita iva e codice fiscale per italia PRO">sul sito ufficiale</a>

= Translations in your language =

* English
* Italian (it_IT)
* Our plugin is certified fully [WPML Compatible](https://wpml.org/documentation/getting-started-guide/string-translation/).

== Installation ==

1. Caricare la cartelle del plugin all'interno di `/wp-content/plugins/` oppure installare il plugin attraverso la sezione WordPress plugins.
1. Attivare il plugin attraverso la sezione 'Plugins' di WordPress.

== Changelog ==

= 1.0.2 =

FIX check_cf errore validazione

= 1.0.1 =

FIX bug generazione numero ricevuta nello stato cancellato
NEW Variabile [order_year] per ricevute da usare nel prefisso
FIX script js
NEW campo pec visibile non obbligatorio per privato 
FIX campo ricevuta nascosto in admin se Woocommerce Invoice & Packing Slips disattivato

FIX billing_cf - Order properties should not be accessed directly
FIX billing_piva - Order properties should not be accessed directly
FIX billing_invoice_type - Order properties should not be accessed directly
FIX bug numerazione ricevute - fatture sull'invio delle stesse nella  mail cliente 
FIX bug intestazione ricevuta mail cliente
FIX bug numerazione ricevute quando è visualizzata la colonna del numero fatture tramite amministrazione di Woocommerce Invoice & Packaging Slips

= 1.1.0 =

ADD compatibility with WooCommerce HPOS