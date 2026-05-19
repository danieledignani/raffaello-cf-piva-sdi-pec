

jQuery(document).ready(function($) {
  
	// jQuery("#billing_invoice_type").select2({minimumResultsForSearch: Infinity});
	jQuery(".force_required label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
	jQuery("#billing_invoice_type_field").change(function(){
	    if(jQuery('#billing_country').val() != 'IT') return;
		switch(jQuery("input[name='billing_invoice_type']:checked").val()){
			case 'invoice':

                jQuery('#billing_company_field').show();
                jQuery('#billing_piva_field').show();
                jQuery(".woocommerce #billing_pec_field").show();
                jQuery(".woocommerce #billing_sdi_field").show();                
                
                jQuery(".woocommerce #billing_cf_field").hide();

                // for flux validation
                jQuery('#billing_company_field').addClass('validate-required');
                jQuery('#billing_piva_field').addClass('validate-required');
                jQuery(".woocommerce #billing_pec_field").addClass('validate-required');

                jQuery(".woocommerce #billing_sdi_field").removeClass('validate-required');    
                jQuery(".woocommerce #billing_cf_field").removeClass('validate-required');                


                if(!jQuery('.woocommerce #billing_piva_field label abbr.required').length){
                    jQuery(".woocommerce #billing_piva_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                if(!jQuery('.woocommerce #billing_company_field label abbr.required').length){
                    jQuery(".woocommerce #billing_company_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                if(!jQuery('.woocommerce #billing_pec_field label abbr.required').length){
                    jQuery(".woocommerce #billing_pec_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                break;

			case 'private_school_invoice':

                jQuery('#billing_company_field').show();
                jQuery('#billing_piva_field').show();
                jQuery(".woocommerce #billing_pec_field").show();
                jQuery(".woocommerce #billing_sdi_field").show();

                jQuery(".woocommerce #billing_cf_field").hide();


                // for flux validation
                jQuery('#billing_company_field').addClass('validate-required');
                jQuery('#billing_piva_field').addClass('validate-required');
                jQuery(".woocommerce #billing_pec_field").addClass('validate-required');

                jQuery(".woocommerce #billing_sdi_field").removeClass('validate-required');    
                jQuery(".woocommerce #billing_cf_field").removeClass('validate-required');      


                if(!jQuery('.woocommerce #billing_piva_field label abbr.required').length){
                    jQuery(".woocommerce #billing_piva_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                if(!jQuery('.woocommerce #billing_company_field label abbr.required').length){
                    jQuery(".woocommerce #billing_company_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                if(!jQuery('.woocommerce #billing_pec_field label abbr.required').length){
                    jQuery(".woocommerce #billing_pec_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                break;

			case 'professionist_invoice':

                jQuery('#billing_company_field').show();
                jQuery('#billing_piva_field').show();
                jQuery('#billing_cf_field').show();
				jQuery(".woocommerce #billing_pec_field").show();
                jQuery(".woocommerce #billing_sdi_field").show();

                // for flux validation
                jQuery('#billing_company_field').addClass('validate-required');
                jQuery('#billing_piva_field').addClass('validate-required');
                jQuery(".woocommerce #billing_pec_field").addClass('validate-required');
                jQuery(".woocommerce #billing_cf_field").addClass('validate-required');      

                jQuery(".woocommerce #billing_sdi_field").removeClass('validate-required');    

                if(!jQuery('.woocommerce #billing_piva_field label abbr.required').length){
                    jQuery(".woocommerce #billing_piva_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                if(!jQuery('.woocommerce #billing_cf_field label abbr.required').length){
                    jQuery(".woocommerce #billing_cf_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                if(jQuery('.woocommerce #billing_company_field label abbr.required').length){
                    jQuery(".woocommerce #billing_company_field abbr.required").remove();
                }
                if(!jQuery('.woocommerce #billing_pec_field label abbr.required').length){
                    jQuery(".woocommerce #billing_pec_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                break;

			case 'private_invoice':
            default:

                jQuery('#billing_company_field').hide();
                jQuery(".woocommerce #billing_piva_field").hide();
                jQuery(".woocommerce #billing_pec_field").show();
                jQuery(".woocommerce #billing_sdi_field").hide();
                jQuery(".woocommerce #billing_cf_field").show();

                // for flux validation
                jQuery(".woocommerce #billing_cf_field").addClass('validate-required');      
                
                jQuery(".woocommerce #billing_pec_field").removeClass('validate-required');
                jQuery('#billing_piva_field').removeClass('validate-required');
                jQuery('#billing_company_field').removeClass('validate-required');
                jQuery(".woocommerce #billing_sdi_field").removeClass('validate-required');    

                if(!jQuery('.woocommerce #billing_cf_field label abbr.required').length){
                    jQuery(".woocommerce #billing_cf_field label").append("<abbr class=\"required\" title=\"obbligatorio\">*</abbr>");
                }
                if(jQuery('.woocommerce #billing_pec_field label abbr.required').length){
                    jQuery(".woocommerce #billing_pec_field abbr.required").remove();
                }
                break;
		}
    });
    jQuery(window).on("load", function (){
		jQuery("#billing_invoice_type_field").change();
	});
});