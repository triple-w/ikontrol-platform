<?php

namespace App\Models;

class Payment_methods_model extends Crud_model {

    protected $table = null;

    function __construct() {
        $this->table = 'payment_methods';
        parent::__construct($this->table);
    }

    //define different types of payment gateway settings
    function get_settings($type = "") {

        $settings = array(
            "stripe" => array(
                array("name" => "pay_button_text", "text" => app_lang("pay_button_text"), "type" => "text", "default" => "Stripe"),
                array("name" => "secret_key", "text" => "Secret Key", "type" => "text", "default" => ""),
                array("name" => "publishable_key", "text" => "Publishable Key", "type" => "text", "default" => ""),
                array("name" => "enable_stripe_ideal_payment", "text" => "Enable iDEAL Payment", "type" => "boolean", "default" => "0"),
                array("name" => "webhook_listener_link", "text" => app_lang("webhook_listener_link"), "type" => "regenerative_key_url", "initial_url" => get_uri("webhooks_listener/stripe_payment")),
            ),
            "client_wallet" => array(
                array("name" => "enable_client_wallet", "text" => app_lang("enable_client_wallet"), "type" => "boolean", "default" => "0"),
                array("name" => "auto_balance_invoice_payments", "text" => app_lang("auto_balance_invoice_payments"), "type" => "boolean", "default" => "0"),
            ),
            "paypal_payments_standard" => array(
                array("name" => "pay_button_text", "text" => app_lang("pay_button_text"), "type" => "text", "default" => "PayPal Standard"),
                array("name" => "client_id", "text" => app_lang("google_client_id"), "type" => "text", "default" => ""),
                array("name" => "client_secret", "text" => app_lang("google_client_secret"), "type" => "text", "default" => ""),
                array("name" => "paypal_live", "text" => "Paypal Live", "type" => "boolean", "default" => "0")
            ),
            "paytm" => array(
                array("name" => "pay_button_text", "text" => app_lang("pay_button_text"), "type" => "text", "default" => "Paytm"),
                array("name" => "paytm_testing_environment", "text" => app_lang("testing_environment"), "type" => "boolean", "default" => "0"),
                array("name" => "merchant_id", "text" => "Merchant ID", "type" => "text", "default" => ""),
                array("name" => "secret_key", "text" => "Secret Key", "type" => "text", "default" => ""),
                array("name" => "merchant_website", "text" => "Merchant Website", "type" => "text", "default" => ""),
                array("name" => "industry_type", "text" => "Industry Type", "type" => "text", "default" => ""),
            ),
        );

        $settings = app_hooks()->apply_filters('app_filter_payment_method_settings', $settings);

        if ($type && get_array_value($settings, $type)) {
            return get_array_value($settings, $type);
        } else {
            return array();
        }
    }

    function get_one_with_settings($id = 0) {
        $info = $this->get_one($id);
        return $this->_merge_online_settings_with_default($info);
    }

    function get_one_with_settings_by_type($type = "") {
        $info = $this->get_one_where(array("deleted" => 0, "type" => $type));
        return $this->_merge_online_settings_with_default($info);
    }

    function get_oneline_payment_method($type) {
        $info = $this->get_one_where(array("deleted" => 0, "type" => $type, "online_payable" => 1));
        return $this->_merge_online_settings_with_default($info);
    }

    private function _merge_online_settings_with_default($info) {
        $settings = $this->get_settings($info->type);
        $settings_data = $info->settings ? @unserialize($info->settings) : array();

        if (!is_array($settings_data)) {
            $settings_data = array();
        }

        if (is_array($settings)) {
            foreach ($settings as $setting) {
                $setting_name = is_array($setting) ? get_array_value($setting, "name") : "";
                $info->$setting_name = get_array_value($settings_data, $setting_name);
                if (!$info->$setting_name) {
                    $info->$setting_name = get_array_value($setting, "default");
                }
            }
        }

        return $info;
    }

    function get_details($options = array()) {
        $table = $this->db->prefixTable('payment_methods');
        $sql = "SELECT * FROM $table WHERE deleted = 0";
        $bindings = array();
        foreach (['id', 'online_payable', 'available_on_invoice'] as $field) {
            if (! array_key_exists($field, $options)) continue;
            $value = $this->_get_clean_value($options, $field);
            if ($value !== '' && $value !== null) {
                $sql .= " AND $field = ?";
                $bindings[] = $value;
            }
        }
        return $this->db->query($sql . ' ORDER BY sort ASC', $bindings);
    }

    /** Methods that can back an administrative receipt; online methods retain their own availability flag. */
    public static function supportsAdministrativeReceipt($method, bool $manualOnly = false): bool {
        $deleted = (int) (is_array($method) ? ($method['deleted'] ?? 1) : ($method->deleted ?? 1));
        $online = (int) (is_array($method) ? ($method['online_payable'] ?? -1) : ($method->online_payable ?? -1));
        $available = (int) (is_array($method) ? ($method['available_on_invoice'] ?? 0) : ($method->available_on_invoice ?? 0));
        $type = (string) (is_array($method) ? ($method['type'] ?? '') : ($method->type ?? ''));
        $settingsRaw = (string) (is_array($method) ? ($method['settings'] ?? '') : ($method->settings ?? ''));
        if ($deleted !== 0 || ($online !== 0 && ($manualOnly || $online !== 1 || $available !== 1))) return false;
        if ($type === 'client_wallet') {
            $settings = @unserialize($settingsRaw, ['allowed_classes' => false]);
            if (! is_array($settings) || ! in_array($settings['enable_client_wallet'] ?? null, [1, '1', true], true)) return false;
        }
        return true;
    }

    public function get_administrative_payment_methods(bool $manualOnly = false): array {
        $methods = $this->db->table('payment_methods')->where('deleted', 0)->orderBy('sort', 'ASC')->get()->getResult();
        return array_values(array_filter($methods, static fn($method) => self::supportsAdministrativeReceipt($method, $manualOnly)));
    }

    function delete($id = 0, $undo = false) {

        $exists = $this->get_one_where(array("id" => $id));
        if ($exists->online_payable == 1) {
            //online payable types can't be deleted
            return false;
        } else {
            return parent::delete($id, $undo);
        }
    }

    function get_available_online_payment_methods() {

        $settings = $this->get_details(array("online_payable" => 1, "available_on_invoice" => 1))->getResult();

        $final_settings = array();
        foreach ($settings as $setting) {
            $final_settings[] = (array) $this->_merge_online_settings_with_default($setting);
        }
        return $final_settings;
    }

    function get_payment_methods_dropdown($is_add_payment_modal = false, $selected_payment_method = 0) {
        $options = array("deleted" => 0);
        $payment_methods_dropdown = array(array("id" => "", "text" => "- " . app_lang("payment_method") . " -"));
        if ($is_add_payment_modal) {
            // which payment method has been added manually
            $options["online_payable"] = 0;
            $payment_methods_dropdown = array();
        }

        $payment_methods = $is_add_payment_modal
            ? $this->get_administrative_payment_methods(true)
            : $this->get_all_where($options)->getResult();

        foreach ($payment_methods as $payment_method) {
            $is_selected = false;
            if ($payment_method->id == $selected_payment_method) {
                $is_selected = true;
            }

            if ($payment_method->type === "client_wallet") {

                // check the client_wallet settings 
                $client_wallet_payment_method_info = $this->get_one_with_settings_by_type("client_wallet");
                if (!($client_wallet_payment_method_info && $client_wallet_payment_method_info->enable_client_wallet)) {
                    continue;
                }
            }

            $payment_methods_dropdown[] = array("id" => $payment_method->id, "text" => $payment_method->title, "isSelected" => $is_selected);
        }

        return json_encode($payment_methods_dropdown);
    }
}
