<?php

class AuditLog
{
    public $id; 
    public $ref_id;
    public $ref_code;
    public $action;
    public $description;
    public $user_id;
    public $created_at;

    public function __construct($id = null)
    {
        if ($id) {
            $query = "SELECT * FROM `audit_log` WHERE `id` = " . (int) $id;
            $db = Database::getInstance();
            $result = mysqli_fetch_array($db->readQuery($query));

            if ($result) {
                $this->id = $result['id']; 
                $this->ref_id = $result['ref_id']; 
                $this->ref_code = $result['ref_code'];
                $this->action = $result['action'];
                $this->description = $result['description'];
                $this->user_id = $result['user_id'];
                $this->created_at = $result['created_at'];
            }
        }
    }

    public function create()
    {
        $db = Database::getInstance();
        $escape = static function ($value) use ($db) {
            return $db->escapeString((string) ($value ?? ''));
        };
        $query = "INSERT INTO `audit_log` (
             `ref_id`, `ref_code`, `action`, `description`, `user_id`, `created_at`
        ) VALUES (
            '" . (int) $this->ref_id . "', '{$escape($this->ref_code)}', '{$escape($this->action)}', '{$escape($this->description)}', '" . (int) $this->user_id . "', NOW()
        )";

 
        $result = $db->readQuery($query);

        if ($result) {
            return mysqli_insert_id($db->DB_CON);
        } else {
            return false;
        }
    }

    public function all()
    {
        $query = "SELECT * FROM `audit_log` ORDER BY `created_at` DESC";
        $db = Database::getInstance();
        $result = $db->readQuery($query);

        $array_res = [];
        while ($row = mysqli_fetch_array($result)) {
            $array_res[] = $row;
        }

        return $array_res;
    }

    public function delete()
    {
        $query = "DELETE FROM `audit_log` WHERE `id` = '$this->id'";
        $db = Database::getInstance();
        return $db->readQuery($query);
    }

    public function getLastID()
    {
        $query = "SELECT `id` FROM `audit_log` ORDER BY `id` DESC LIMIT 1";
        $db = Database::getInstance();
        $result = mysqli_fetch_array($db->readQuery($query));
        return $result['id'] ?? null;
    }

    public function getLogsByRef( $ref_code)
    {
        $query = "SELECT * FROM `audit_log`  
                  AND `ref_code` = '$ref_code' 
                  ORDER BY `created_at` DESC";

        $db = Database::getInstance();
        $result = $db->readQuery($query);

        $logs = [];
        while ($row = mysqli_fetch_array($result)) {
            $logs[] = $row;
        }

        return $logs;
    }
}

?>
