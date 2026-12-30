<?php

class DocumentTracking
{
    public $id;
    public $company_code;
    public $accounting_year_start;
    public $accounting_year_end;
    public $item_id;
    public $invoice_id;
    public $cash_id;
    public $credit_id;
    public $quotation_id;
    public $po_id;
    public $pr_id;
    public $arn_id;
    public $payment_receipt_id;
    public $payment_receipt_supplier_id;
    public $sales_return_id;
    public $equipment_rent_id;
    public $equipment_rent_quotation_id;
    public $repair_job_id;
    public $issue_note_id;
    public $issue_return_id;
    public $gatepass_id;
    public $supplier_invoice_id;
    public $vat_percentage;
    public $created_at;
    public $updated_at;
    public $status;

    // Constructor to initialize the object using ID
    public function __construct($id = null)
    {
        if ($id) {
            $query = "SELECT * FROM `document_tracking` WHERE `id` = " . (int) $id;
            $db = Database::getInstance();
            $result = mysqli_fetch_assoc($db->readQuery($query));

            if ($result) {
                foreach ($result as $key => $value) {
                    $this->$key = $value;
                }
            }
        }
    }

    // Create a new document_tracking record
    public function create()
    {
        $query = "INSERT INTO `document_tracking` (
            `company_code`, `accounting_year_start`, `accounting_year_end`, `invoice_id`, `cash_id`, `credit_id`, `quotation_id`, `arn_id`, `vat_percentage`, `created_at`, `updated_at`
        ) VALUES (
            '{$this->company_code}', '{$this->accounting_year_start}', '{$this->accounting_year_end}', 
            '{$this->invoice_id}', '{$this->cash_id}', '{$this->credit_id}', '{$this->quotation_id}', '{$this->arn_id}', '{$this->vat_percentage}', 
            NOW(), NOW()
        )";

        $db = Database::getInstance();
        $result = $db->readQuery($query);

        if ($result) {
            return mysqli_insert_id($db->DB_CON);
        } else {
            return false;
        }
    }

    // Update an existing record
    public function update()
    {
        $query = "UPDATE `document_tracking` SET 
            `company_code` = '{$this->company_code}',
            `accounting_year_start` = '{$this->accounting_year_start}',
            `accounting_year_end` = '{$this->accounting_year_end}',
            `item_id` = '{$this->item_id}',
            `invoice_id` = '{$this->invoice_id}',
            `cash_id` = '{$this->cash_id}',
            `credit_id` = '{$this->credit_id}',
            `quotation_id` = '{$this->quotation_id}',
            `po_id` = '{$this->po_id}',
            `pr_id` = '{$this->pr_id}',
            `arn_id` = '{$this->arn_id}',
            `payment_receipt_id` = '{$this->payment_receipt_id}',
            `payment_receipt_supplier_id` = '{$this->payment_receipt_supplier_id}',
            `sales_return_id` = '{$this->sales_return_id}',
            `equipment_rent_id` = '{$this->equipment_rent_id}',
            `equipment_rent_quotation_id` = '{$this->equipment_rent_quotation_id}',
            `issue_return_id` = '{$this->issue_return_id}',
            `gatepass_id` = '{$this->gatepass_id}',
            `supplier_invoice_id` = '{$this->supplier_invoice_id}',
            `vat_percentage` = '{$this->vat_percentage}',
            `updated_at` = NOW()
        WHERE `id` = '{$this->id}'";

        $db = Database::getInstance();
        $result = $db->readQuery($query);

        if ($result) {
            return $this->__construct($this->id);
        } else {
            return false;
        }
    }

    // Delete a record by ID
    public function delete()
    {
        $query = "DELETE FROM `document_tracking` WHERE `id` = '{$this->id}'";
        $db = Database::getInstance();
        return $db->readQuery($query);
    }

    // Retrieve all records
    public function all()
    {
        $query = "SELECT * FROM `document_tracking` ORDER BY `id` DESC";
        $db = Database::getInstance();
        $result = $db->readQuery($query);
        $array_res = array();

        while ($row = mysqli_fetch_array($result)) {
            array_push($array_res, $row);
        }

        return $array_res;
    }

    // Get all records by company ID and accounting year range 
    public function getAllByCompanyAndYear($company_id, $year_start, $year_end)
    {
        $query = "SELECT `id` FROM `document_tracking` 
              WHERE `company_code` = '" . (int) $company_id . "'
              AND `accounting_year_start`  <= '" . $year_start . "'
              AND `accounting_year_end` >= '" . $year_end . "' and `status` = 1";


        $db = Database::getInstance();
        $result = $db->readQuery($query);
        $ids = [];

        while ($row = mysqli_fetch_array($result)) {
            $ids[] = $row['id'];
        }

        return $ids;
    }

    //update Ids
    public function incrementDocumentId($type)
    {
        $db = Database::getInstance();

        // Map accepted types to column names
        $columns = [
            'item' => 'item_id',
            'purchase' => 'po_id',
            'quotation' => 'quotation_id',
            'invoice' => 'invoice_id',
            'cash' => 'cash_id',
            'credit' => 'credit_id',
            'sales_return' => 'sales_return_id',
            'payment_receipt' => 'payment_receipt_id',
            'payment_receipt_supplier' => 'payment_receipt_supplier_id',
            'arn' => 'arn_id',
            'equipment_rent' => 'equipment_rent_id',
            'equipment_rent_quotation' => 'equipment_rent_quotation_id',
            'repair_job' => 'repair_job_id',
            'issue_note' => 'issue_note_id',
            'issue_return' => 'issue_return_id',
            'gatepass' => 'gatepass_id',
            'supplier_invoice' => 'supplier_invoice_id'
        ];

        // Check if valid type
        if (!array_key_exists($type, $columns)) {
            return false;
        }

        $column = $columns[$type];

        // Fetch current value
        $query = "SELECT `$column` FROM `document_tracking` WHERE `status` = 1 LIMIT 1 FOR UPDATE";

        $result = $db->readQuery($query);
        $row = mysqli_fetch_array($result);

        if ($row) {
            $current_val = (int) $row[$column];
            
            // Enforce minimum start for repair_job
            if ($type == 'repair_job' && $current_val < 5564) {
                $current_val = 5564;
            }

            $new_id = $current_val + 1;

            $update_query = "UPDATE `document_tracking` SET
                            `$column` = '$new_id',
                            `updated_at` = NOW()
                            WHERE `status` = 1";

            return $db->readQuery($update_query) ? $new_id : false;
        }

        return false;
    }
}
