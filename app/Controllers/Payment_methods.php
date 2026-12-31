<?php

namespace App\Controllers;

class Payment_methods extends Security_Controller {

    function __construct() {
        parent::__construct();
        $this->access_only_admin_or_settings_admin();
    }

    //load payment methods list
    function index() {
        return $this->template->rander("payment_methods/index");
    }

    //load payment method add/edit form
    function modal_form() {

        $this->validate_submitted_data(array(
            "id" => "numeric"
        ));

        $view_data['model_info'] = $this->Payment_methods_model->get_one_with_settings($this->request->getPost('id'));

        //get seetings associtated with this payment type
        $view_data['settings'] = $this->Payment_methods_model->get_settings($view_data['model_info']->type);
        $view_data['sat_payment_forms'] = array("" => "-");
        $view_data['sat_payment_form_code'] = "";
        $db = db_connect();
        if ($db->tableExists("sat_payment_forms")) {
            foreach ($db->table("sat_payment_forms")->where("is_active", 1)->where("code !=", "99")->orderBy("code")->get()->getResult() as $form) {
                $view_data['sat_payment_forms'][$form->code] = $form->code . " · " . $form->name;
            }
        }
        if ($view_data['model_info']->id && $db->tableExists("fiscal_payment_method_mappings")) {
            $mapping = $db->table("fiscal_payment_method_mappings")->where("payment_method_id", $view_data['model_info']->id)->get(1)->getRow();
            $view_data['sat_payment_form_code'] = $mapping->sat_payment_form_code ?? "";
        }
        $view_data['financial_accounts'] = array('' => '-');
        foreach ($db->table('financial_accounts')->where(array('deleted' => 0, 'is_active' => 1, 'currency' => 'MXN'))->orderBy('name')->get()->getResult() as $account) {
            $view_data['financial_accounts'][$account->id] = $account->name;
        }

        return $this->template->view('payment_methods/modal_form', $view_data);
    }

    //save a payment method
    function save() {

        $this->validate_submitted_data(array(
            "id" => "numeric"
        ));
        
        $id = $this->request->getPost('id');
        $model_info = $this->Payment_methods_model->get_one($id);
        if ((int) ($model_info->online_payable ?? 0) === 1) {
            $available_on_invoice = $this->request->getPost('available_on_invoice') === '1' ? 1 : 0;
            $minimum_payment_amount = unformat_currency($this->request->getPost('minimum_payment_amount'));
        } else {
            // Manual methods do not expose online invoice settings. Preserve their stored online-only values.
            $available_on_invoice = $model_info->available_on_invoice;
            $minimum_payment_amount = $model_info->minimum_payment_amount;
        }
        $data = array(
            "title" => $this->request->getPost('title'),
            "description" => $this->request->getPost('description'),
            "available_on_invoice" => $available_on_invoice,
            "minimum_payment_amount" => $minimum_payment_amount,
            "default_financial_account_id" => $this->request->getPost('default_financial_account_id') ?: null
        );

        //get seetings associtated with this payment type
        $settings = $this->Payment_methods_model->get_settings($model_info->type);
        $settings_data = array();
        foreach ($settings as $setting) {
            $field_type = get_array_value($setting, "type");
            $settings_name = get_array_value($setting, "name");
            $value = $this->request->getPost($settings_name);

            if ($field_type == "boolean" && $value != "1") {
                $value = "0";
            }

            if ($field_type != "readonly") {
                $settings_data[$settings_name] = $value;
            }
        }

        $data["settings"] = serialize($settings_data);

        $db = db_connect();
        $defaultAccountId = (int) ($data['default_financial_account_id'] ?? 0);
        if ($defaultAccountId && ! $db->table('financial_accounts')->where(['id'=>$defaultAccountId,'deleted'=>0,'is_active'=>1,'currency'=>'MXN'])->countAllResults()) {
            echo json_encode(array("success" => false, "message" => "La cuenta predeterminada debe ser una cuenta MXN activa."));
            return;
        }
        $form_code = trim((string) $this->request->getPost("sat_payment_form_code"));
        $mappings = [];
        if ($db->tableExists("fiscal_payment_method_mappings")) {
            $mappings = $db->table("fiscal_payment_method_mappings")->where("payment_method_id", (int) $id)->get()->getResult();
            if (count($mappings) > 1) {
                echo json_encode(array("success" => false, "message" => "Existen mappings duplicados; se requiere revisión dirigida antes de guardar."));
                return;
            }
            if ($form_code === "99") {
                echo json_encode(array("success" => false, "message" => "La forma SAT 99 - Por definir no puede mapearse a un pago administrativo."));
                return;
            }
            if ($form_code !== "" && $db->table("sat_payment_forms")->where(array("code" => $form_code, "is_active" => 1))->countAllResults() !== 1) {
                echo json_encode(array("success" => false, "message" => "Selecciona una forma SAT activa."));
                return;
            }
        }

        $save_id = $this->Payment_methods_model->ci_save($data, $id);
        if ($save_id) {
            if ($db->tableExists("fiscal_payment_method_mappings")) {
                $existing_mapping = $mappings[0] ?? null;
                if ($form_code !== "") {
                    $mapping_data = array("payment_method_id" => $save_id, "sat_payment_form_code" => $form_code, "is_active" => 1, "updated_at" => get_current_utc_time());
                    if ($existing_mapping) {
                        $db->table("fiscal_payment_method_mappings")->where("id", $existing_mapping->id)->update($mapping_data);
                    } else {
                        $mapping_data["created_by"] = $this->login_user->id;
                        $mapping_data["created_at"] = get_current_utc_time();
                        $db->table("fiscal_payment_method_mappings")->insert($mapping_data);
                    }
                } elseif ($existing_mapping) {
                    $db->table("fiscal_payment_method_mappings")->where("id", $existing_mapping->id)->update(array("is_active" => 0, "updated_at" => get_current_utc_time()));
                }
            }
            echo json_encode(array("success" => true, "data" => $this->_row_data($save_id), 'id' => $save_id, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    //delete/undo a payment method
    function delete() {

        $this->validate_submitted_data(array(
            "id" => "numeric"
        ));

        $id = $this->request->getPost('id');
        if ($this->request->getPost('undo')) {
            if ($this->Payment_methods_model->delete($id, true)) {
                echo json_encode(array("success" => true, "data" => $this->_row_data($id), "message" => app_lang('record_undone')));
            } else {
                echo json_encode(array("success" => false, app_lang('error_occurred')));
            }
        } else {
            if ($this->Payment_methods_model->delete($id)) {
                echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
            } else {
                echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
            }
        }
    }

    //prepare payment method list data for datatable.
    function list_data() {
        $list_data = $this->Payment_methods_model->get_details()->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_row($data);
        }
        echo json_encode(array("data" => $result));
    }

    //get a payment method list row
    private function _row_data($id) {
        $options = array("id" => $id);
        $data = $this->Payment_methods_model->get_details($options)->getRow();
        return $this->_make_row($data);
    }

    //prepare payment method list row
    private function _make_row($data) {
        $title = "<div class='item-row' data-id='$data->id'><div class='float-start move-icon'><i data-feather='menu' class='icon-16'></i></div><div class='float-start'> $data->title</div></div>";
        $options = modal_anchor(get_uri("payment_methods/modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_payment_method'), "data-post-id" => $data->id));

        if (!$data->online_payable && $data->type !== "client_wallet") {
            $options .= js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_payment_method'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("payment_methods/delete"), "data-action" => "delete"));
        }

        return array(
            $data->sort,
            $title,
            $data->description,
            $data->online_payable ? ($data->available_on_invoice ? app_lang("yes") : app_lang("no")) : "-",
            $data->minimum_payment_amount ? to_decimal_format($data->minimum_payment_amount) : "-",
            $options
        );
    }

    //update the sort value for payment method
    function update_payment_method_sort_values($id = 0) {
        $sort_values = $this->request->getPost("sort_values");
        if ($sort_values) {
            //extract the values from the comma separated string
            $sort_array = explode(",", $sort_values);

            //update the value in db
            foreach ($sort_array as $value) {
                $sort_item = explode("-", $value); //extract id and sort value

                $id = get_array_value($sort_item, 0);
                $sort = get_array_value($sort_item, 1);

                $data = array("sort" => $sort);
                $this->Payment_methods_model->ci_save($data, $id);
            }
        }
    }

}

/* End of file payment_methods.php */
/* Location: ./app/controllers/payment_methods.php */
