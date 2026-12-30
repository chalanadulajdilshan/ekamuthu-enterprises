<?php
include '../../class/include.php';
header('Content-Type: application/json; charset=UTF-8');

$data = json_decode(file_get_contents("php://input"), true);
$AUTH_USER = new User(NULL);
if (!$AUTH_USER->authenticate()) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Please sign in before using the ARN form.']);
    exit();
}

// ---------- Check BL No Exists ----------
if (isset($_POST['check_bl_no'])) {
    $bl_no = trim($_POST['check_bl_no']);
    if (empty($bl_no)) {
        echo json_encode(['status' => 'not_exists']);
        exit();
    }

    $ARN = new ArnMaster(NULL);
    $supplierId = (int) ($_POST['supplier_id'] ?? 0);
    $exists = $supplierId > 0
        ? $ARN->isSupplierBlNoExists($supplierId, $bl_no)
        : $ARN->isBlNoExists($bl_no);

    echo json_encode(['status' => $exists ? 'exists' : 'not_exists']);
    exit();
}

// ---------- Create ARN ----------
if (isset($data['create'])) {
    $db = Database::getInstance();
    $connection = $db->DB_CON;
    $transactionStarted = false;
    $lockName = null;
    $lockAcquired = false;
    $response = ['status' => 'error', 'message' => 'ARN posting failed; no changes were committed.'];

    try {
        $isCompanyArnAdjust = ($data['company_arn_adjust'] ?? false) === true;
        $supplierId = ($data['supplier'] ?? '') === 'COMPANY_ARN_ADJUST' ? 0 : (int) ($data['supplier'] ?? 0);
        $invoiceNo = trim((string) ($data['bl_no'] ?? ''));
        $departmentId = (int) ($data['department_id'] ?? 0);
        $categoryId = (int) ($data['category'] ?? 0);
        $deliveryDate = trim((string) ($data['delivery_date'] ?? ''));
        $invoiceDate = trim((string) ($data['invoice_date'] ?? ''));
        $companyImport = null;
        $scannerNonce = trim((string) ($data['scanner_import_nonce'] ?? ''));
        $isScannerImport = $scannerNonce !== '';

        if (!$isCompanyArnAdjust && ($supplierId < 1 || $invoiceNo === '')) {
            throw new InvalidArgumentException('Select a company supplier and enter an invoice number.');
        }
        if ($departmentId < 1 || $categoryId < 1 || $deliveryDate === '') {
            throw new InvalidArgumentException('Select the ARN department and category, and enter the actual delivery date.');
        }
        if (strlen($deliveryDate) > 15 || ($invoiceDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $invoiceDate))) {
            throw new InvalidArgumentException('Enter valid invoice and delivery dates.');
        }
        if ($isScannerImport) {
            $companyImport = $_SESSION['company_arn_scanner_import'] ?? null;
            if ($isCompanyArnAdjust || !is_array($companyImport)
                || !hash_equals((string) ($companyImport['nonce'] ?? ''), $scannerNonce)
                || !isset($companyImport['accepted_at'])
                || time() - (int) $companyImport['accepted_at'] > 1800
                || (string) ($companyImport['invoice']['number'] ?? '') !== $invoiceNo
                || $invoiceDate === ''
                || (int) ($data['purchase_order_id'] ?? 0) !== 0
                || (string) ($data['payment_type'] ?? '') !== '2') {
                throw new InvalidArgumentException('The company ARN handoff is invalid or expired. Review the invoice again.');
            }
        }

        $money = static function ($value, $field) {
            if ((!is_string($value) && !is_int($value) && !is_float($value))
                || !is_numeric($value)
                || !preg_match('/^-?\d+(?:\.\d{1,2})?$/', trim((string) $value))) {
                throw new InvalidArgumentException($field . ' must be a valid amount with at most two decimals.');
            }
            $number = (float) $value;
            if (!is_finite($number) || abs($number) > 99999999.99) {
                throw new InvalidArgumentException($field . ' is outside the supported ARN amount range.');
            }
            return round($number, 2);
        };
        $integerQuantity = static function ($value, $field, $allowNegative = false) {
            if ((!is_string($value) && !is_int($value) && !is_float($value)) || !is_numeric($value)) {
                throw new InvalidArgumentException($field . ' must be a whole stock quantity.');
            }
            $number = (float) $value;
            if (!is_finite($number) || floor($number) !== $number || abs($number) > 2147483647
                || (!$allowNegative && $number < 0)) {
                throw new InvalidArgumentException($field . ' must be a whole stock quantity supported by this database.');
            }
            return (int) $number;
        };

        if (!is_array($data['items'] ?? null) || count($data['items']) < 1) {
            throw new InvalidArgumentException('Add at least one valid ARN item.');
        }

        if ($supplierId > 0) {
            $lockName = 'arn:' . substr(hash('sha256', $supplierId . "\0" . $invoiceNo), 0, 59);
            $lockStatement = mysqli_prepare($connection, 'SELECT GET_LOCK(?, 10) AS acquired');
            if (!$lockStatement) {
                throw new RuntimeException('Could not acquire the invoice submission lock.');
            }
            mysqli_stmt_bind_param($lockStatement, 's', $lockName);
            mysqli_stmt_execute($lockStatement);
            $lockResult = mysqli_stmt_get_result($lockStatement);
            $lockRow = $lockResult ? mysqli_fetch_assoc($lockResult) : null;
            mysqli_stmt_close($lockStatement);
            if ((int) ($lockRow['acquired'] ?? 0) !== 1) {
                throw new InvalidArgumentException('This invoice is being submitted by another user. Wait and retry.');
            }
            $lockAcquired = true;
        }

        if (!$connection->begin_transaction()) {
            throw new RuntimeException('Could not start the ARN database transaction.');
        }
        $transactionStarted = true;
        $db->transactionActive = true;

        $supplierOutstanding = 0.0;
        if ($supplierId > 0) {
            $supplierStatement = mysqli_prepare($connection, 'SELECT outstanding FROM supplier_master WHERE id = ? FOR UPDATE');
            if (!$supplierStatement) {
                throw new RuntimeException('Could not lock the selected supplier.');
            }
            mysqli_stmt_bind_param($supplierStatement, 'i', $supplierId);
            mysqli_stmt_execute($supplierStatement);
            $supplierResult = mysqli_stmt_get_result($supplierStatement);
            $supplierRow = $supplierResult ? mysqli_fetch_assoc($supplierResult) : null;
            mysqli_stmt_close($supplierStatement);
            if (!$supplierRow) {
                throw new InvalidArgumentException('The selected supplier no longer exists.');
            }
            $supplierOutstanding = (float) ($supplierRow['outstanding'] ?? 0);

            $duplicateStatement = mysqli_prepare(
                $connection,
                'SELECT id FROM arn_master WHERE supplier_id = ? AND bl_no = ? LIMIT 1 FOR UPDATE'
            );
            if (!$duplicateStatement) {
                throw new RuntimeException('Could not check the supplier invoice number.');
            }
            mysqli_stmt_bind_param($duplicateStatement, 'is', $supplierId, $invoiceNo);
            mysqli_stmt_execute($duplicateStatement);
            $duplicateResult = mysqli_stmt_get_result($duplicateStatement);
            $duplicate = $duplicateResult && mysqli_fetch_assoc($duplicateResult);
            mysqli_stmt_close($duplicateStatement);
            if ($duplicate) {
                throw new InvalidArgumentException('This invoice number already has an ARN for the selected supplier.');
            }
        }

        $trackingResult = $db->readQuery('SELECT `arn_id` FROM `document_tracking` WHERE `status` = 1 LIMIT 1 FOR UPDATE');
        $trackingRow = $trackingResult ? mysqli_fetch_assoc($trackingResult) : null;
        if (!$trackingRow) {
            throw new RuntimeException('The active ARN document counter is missing.');
        }
        $nextArnId = (int) $trackingRow['arn_id'] + 1;
        $arnPrefix = (string) ($data['arn_no'] ?? '');
        if (!$isCompanyArnAdjust && preg_match('/^(.*\/)\d+$/', $arnPrefix, $arnParts)) {
            $arnPrefix = $arnParts[1] . $nextArnId;
        } elseif (!$isCompanyArnAdjust) {
            throw new InvalidArgumentException('The ARN number format is invalid. Reload the ARN form.');
        }

        $preparedItems = [];
        $totalArnCents = 0;
        $totalDiscountCents = 0;
        $expectedDiscountCents = 0;
        $totalReceivedQty = 0;
        $totalOrderQty = 0;
        $scannerIndexes = [];
        $unitConfirmations = array_map('intval', is_array($data['scanner_unit_confirmations'] ?? null)
            ? $data['scanner_unit_confirmations'] : []);

        foreach (array_values($data['items']) as $index => $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('An ARN item is malformed.');
            }
            $itemId = (int) ($item['item_id'] ?? 0);
            if ($itemId < 1) {
                throw new InvalidArgumentException('Select a valid company Item Master product for every ARN line.');
            }
            $recQty = $integerQuantity($item['rec_qty'] ?? null, 'Received quantity', $isCompanyArnAdjust);
            if ($recQty === 0 || ($isScannerImport && $recQty < 1)) {
                throw new InvalidArgumentException('Received quantity must be a non-zero whole number; scanner receipts cannot be negative.');
            }
            $orderQty = $integerQuantity($item['order_qty'] ?? 0, 'Order quantity');

            $itemStatement = mysqli_prepare(
                $connection,
                'SELECT id, list_price, invoice_price, is_active, note, discount FROM item_master WHERE id = ? FOR UPDATE'
            );
            if (!$itemStatement) {
                throw new RuntimeException('Could not lock the selected company product.');
            }
            mysqli_stmt_bind_param($itemStatement, 'i', $itemId);
            mysqli_stmt_execute($itemStatement);
            $itemResult = mysqli_stmt_get_result($itemStatement);
            $itemMasterRow = $itemResult ? mysqli_fetch_assoc($itemResult) : null;
            mysqli_stmt_close($itemStatement);
            if (!$itemMasterRow || (int) $itemMasterRow['is_active'] !== 1) {
                throw new InvalidArgumentException('A selected company product is missing or inactive.');
            }

            $listPrice = $isScannerImport
                ? $money($item['list_price'] ?? null, 'Gross invoice list price')
                : $money($item['list_price'] ?? null, 'List price');
            $invoicePrice = $isScannerImport
                ? $money($itemMasterRow['invoice_price'], 'Company selling price')
                : $money($item['invoice_price'] ?? null, 'Selling price');
            $actualCost = $money($item['actual_cost'] ?? null, 'Actual cost');
            $unitTotal = $money($item['unit_total'] ?? null, 'ARN line total');
            if ($listPrice <= 0 || $invoicePrice <= 0 || $actualCost <= 0 || $actualCost > $listPrice) {
                throw new InvalidArgumentException('Item prices are invalid or the actual cost exceeds the company list price.');
            }
            $calculatedLineTotal = round($actualCost * $recQty, 2);
            if (abs($calculatedLineTotal - $unitTotal) > 0.01) {
                throw new InvalidArgumentException('An ARN line total does not reconcile to its actual cost and quantity.');
            }

            $discounts = [];
            foreach (['dis1', 'dis2', 'dis3', 'dis4', 'dis5', 'dis6', 'dis7', 'dis8'] as $discountField) {
                $discount = $money($item[$discountField] ?? 0, 'Discount');
                if ($discount < 0 || $discount > 100) {
                    throw new InvalidArgumentException('Discount percentages must be between zero and one hundred.');
                }
                $discounts[$discountField] = $discount;
            }

            if ($isScannerImport) {
                $lineIndex = $item['scanner_line_index'] ?? null;
                if (!is_int($lineIndex) || isset($scannerIndexes[$lineIndex])
                    || !isset($companyImport['invoice']['items'][$lineIndex])) {
                    throw new InvalidArgumentException('Every scanner invoice line must be added exactly once.');
                }
                $sourceLine = $companyImport['invoice']['items'][$lineIndex];
                if (($sourceLine['company_item_id'] ?? null) !== $itemId
                    || ItemMaster::receivingUnits($itemMasterRow['note']) !== ($sourceLine['units'] ?? null)
                    || (float)$itemMasterRow['discount'] !== 0.0) {
                    throw new InvalidArgumentException('Company product, conversion or configured discount changed. Review the mapping again.');
                }
                $sourcePrice = $money($sourceLine['unit_price'] ?? null, 'Reviewed invoice unit price');
                $grossSourcePrice = $money($sourceLine['gross_unit_price'] ?? $sourceLine['unit_price'], 'Reviewed gross invoice unit price');
                $fixedSourceDiscount = $money($sourceLine['fixed_discount'] ?? 0, 'Reviewed fixed line discount');
                $percentageSourceDiscount = $money($sourceLine['discount_percentage'] ?? 0, 'Reviewed discount percentage');

                if ($grossSourcePrice !== $listPrice) {
                    throw new InvalidArgumentException('The ARN gross unit price differs from the reviewed invoice gross unit price.');
                }

                $nativePercentage = 0.0;
                if ($fixedSourceDiscount !== 0.0 || $percentageSourceDiscount !== 0.0) {
                    if ($percentageSourceDiscount !== 0.0) {
                        $nativePercentage = round($percentageSourceDiscount, 2);
                    } else {
                        $grossLine = round($grossSourcePrice * $recQty, 2);
                        if ($grossLine <= 0) {
                            throw new InvalidArgumentException('Fixed discount mapping requires a valid gross line amount.');
                        }
                        $nativePercentage = round(($fixedSourceDiscount / $grossLine) * 100, 2);
                    }

                    $recomputedFixed = round($grossSourcePrice * $recQty * $nativePercentage / 100, 2);
                    $recomputedNetUnit = round($grossSourcePrice * (1 - $nativePercentage / 100), 2);
                    $recomputedLine = round($recomputedNetUnit * $recQty, 2);
                    $sourceLineTotal = $money($sourceLine['line_total'] ?? null, 'Reviewed invoice line total');
                    $expectedDiscountCents += (int) round((abs($fixedSourceDiscount) > 0.00001
                        ? $fixedSourceDiscount
                        : $recomputedFixed) * 100);

                    if ($fixedSourceDiscount !== 0.0 && abs($recomputedFixed - $fixedSourceDiscount) > 0.02) {
                        throw new InvalidArgumentException('Percentage and fixed discount values do not reconcile.');
                    }
                    if (abs($recomputedNetUnit - $sourcePrice) > 0.01
                        || abs($recomputedNetUnit - $actualCost) > 0.01
                        || abs($recomputedLine - $sourceLineTotal) > 0.02) {
                        throw new InvalidArgumentException('Discounted net unit cost or line total does not reconcile.');
                    }
                } elseif (abs($grossSourcePrice - $sourcePrice) > 0.01) {
                    throw new InvalidArgumentException('A gross unit differs from net unit without an approved discount mapping.');
                }

                $discounts['dis1'] = 0.0;
                $discounts['dis2'] = $nativePercentage;
                $discounts['dis3'] = 0.0;
                $discounts['dis4'] = 0.0;
                $discounts['dis5'] = 0.0;
                $discounts['dis6'] = 0.0;
                $discounts['dis7'] = 0.0;
                $discounts['dis8'] = 0.0;

                if ($recQty !== (int) $sourceLine['quantity'] || $actualCost !== $sourcePrice
                    || !in_array($lineIndex, $unitConfirmations, true)) {
                    throw new InvalidArgumentException('A scanner line differs from its reviewed quantity or cost, or its stock unit was not confirmed.');
                }
                $scannerIndexes[$lineIndex] = true;
            }

            $totalArnCents += (int) round($calculatedLineTotal * 100);
            $totalDiscountCents += (int) round(max(0, $listPrice - $actualCost) * $recQty * 100);
            $totalReceivedQty += $recQty;
            $totalOrderQty += $orderQty;
            $preparedItems[] = [
                'item_id' => $itemId,
                'order_qty' => $orderQty,
                'received_qty' => $recQty,
                'list_price' => $listPrice,
                'invoice_price' => $invoicePrice,
                'actual_cost' => $actualCost,
                'unit_total' => $calculatedLineTotal,
                'discounts' => $discounts,
            ];
        }

        if ($isScannerImport) {
            $expectedIndexes = range(0, count($companyImport['invoice']['items']) - 1);
            $postedIndexes = array_keys($scannerIndexes);
            sort($postedIndexes);
            if ($postedIndexes !== $expectedIndexes || count($preparedItems) !== count($expectedIndexes)) {
                throw new InvalidArgumentException('Every reviewed scanner line must be added exactly once.');
            }
            $expectedTotal = $money($companyImport['invoice']['grand_total'] ?? null, 'Reviewed invoice total');
            if (abs($totalArnCents - (int) round($expectedTotal * 100)) > 1
                || abs($totalArnCents - (int) round($money($data['scanner_expected_total'] ?? null, 'Reviewed invoice total') * 100)) > 1) {
                throw new InvalidArgumentException('The ARN total does not match the reviewed invoice total.');
            }
            if (abs($totalDiscountCents - $expectedDiscountCents) > 1) {
                throw new InvalidArgumentException('The ARN discount does not reconcile to the reviewed invoice discounts.');
            }
            $confirmedIndexes = array_values(array_unique($unitConfirmations));
            sort($confirmedIndexes);
            if ($confirmedIndexes !== $expectedIndexes) {
                throw new InvalidArgumentException('Confirm the stock unit for every scanner invoice line.');
            }
        }

        $totalArn = $totalArnCents / 100;
        if (abs($totalArn - $money($data['total_arn'] ?? null, 'ARN total')) > 0.01) {
            throw new InvalidArgumentException('The submitted ARN total does not match the validated item lines.');
        }

        $ARN = new ArnMaster(NULL);
        if ($isCompanyArnAdjust) {
            $companyName = $_SESSION['company_name'] ?? 'COMPANY';
            $ARN->arn_no = (string) ($data['arn_no'] ?? '') . '/' . $companyName;
        } else {
            $ARN->arn_no = $arnPrefix;
        }
        $ARN->supplier_id = $supplierId;
        $ARN->lc_tt_no = $data['lc_no'] ?? '';
        $ARN->ci_no = $data['ci_no'] ?? '';
        $ARN->bl_no = $invoiceNo;
        $ARN->pi_no = $data['pi_no'] ?? '';
        $ARN->brand = $data['brand'] ?? '';
        $ARN->category = $categoryId;
        $ARN->country = $data['country'] ?? '';
        $ARN->order_by = $data['order_by'] ?? '';
        $ARN->purchase_type = $data['purchase_type'] ?? '';
        $ARN->arn_status = $data['arn_status'] ?? '';
        $ARN->credit_note_amount = $money($data['credit_note_amount'] ?? 0, 'Credit note');
        $ARN->delivery_date = $deliveryDate;
        $ARN->invoice_date = $invoiceDate;
        $ARN->entry_date = $data['entry_date'] ?? date('Y-m-d');
        $ARN->total_arn_value = $totalArn;
        $ARN->sub_arn_value = $totalArn;
        $ARN->total_discount = $totalDiscountCents / 100;
        $ARN->total_received_qty = $totalReceivedQty;
        $ARN->total_order_qty = $totalOrderQty;
        $ARN->department = $departmentId;
        $ARN->po_no = $data['po_no'] ?? '';
        $ARN->po_date = $data['purchase_date'] ?? '';
        $ARN->payment_type = $isScannerImport ? '2' : ($data['payment_type'] ?? '');
        $ARN->paid_amount = 0;
        $ARN->is_cancelled = 0;

        $arnId = $ARN->create();
        if (!$arnId) {
            throw new InvalidArgumentException('This invoice number already has an ARN for the selected supplier.');
        }

        $audit = new AuditLog(NULL);
        $audit->ref_id = $arnId;
        $audit->ref_code = $ARN->arn_no;
        $audit->action = 'CREATE';
        $audit->description = 'CREATE ARN NO #' . $ARN->arn_no . ($isCompanyArnAdjust ? ' (Company ARN Adjust - No Payment Required)' : '');
        $audit->user_id = (int) $_SESSION['id'];
        $audit->created_at = date('Y-m-d H:i:s');
        if (!$audit->create()) {
            throw new RuntimeException('Could not write the ARN audit record.');
        }

        if (!(new DocumentTracking(null))->incrementDocumentId('arn')) {
            throw new RuntimeException('Could not advance the ARN document counter.');
        }

        foreach ($preparedItems as $item) {
            $itemId = $item['item_id'];
            $recQty = $item['received_qty'];
            $ARN_ITEM = new ArnItem(NULL);
            $ARN_ITEM->arn_id = $arnId;
            $ARN_ITEM->pi_no = (string) ($data['pi_no'] ?? '');
            $ARN_ITEM->item_code = $itemId;
            $ARN_ITEM->order_qty = $item['order_qty'];
            $ARN_ITEM->received_qty = $recQty;
            $ARN_ITEM->discount_1 = $item['discounts']['dis1'];
            $ARN_ITEM->discount_2 = $item['discounts']['dis2'];
            $ARN_ITEM->discount_3 = $item['discounts']['dis3'];
            $ARN_ITEM->discount_4 = $item['discounts']['dis4'];
            $ARN_ITEM->discount_5 = $item['discounts']['dis5'];
            $ARN_ITEM->discount_6 = $item['discounts']['dis6'];
            $ARN_ITEM->discount_7 = $item['discounts']['dis7'];
            $ARN_ITEM->discount_8 = $item['discounts']['dis8'];
            $ARN_ITEM->final_cost = $item['actual_cost'];
            $ARN_ITEM->unit_total = $item['unit_total'];
            $ARN_ITEM->list_price = $item['list_price'];
            $ARN_ITEM->invoice_price = $item['invoice_price'];
            $ARN_ITEM->is_cancelled = 0;
            if (!$ARN_ITEM->create()) {
                throw new RuntimeException('Could not create an ARN item.');
            }

            if ($recQty > 0) {
                $stockStatement = mysqli_prepare(
                    $connection,
                    'SELECT id FROM stock_master WHERE item_id = ? AND department_id = ? ORDER BY id LIMIT 1 FOR UPDATE'
                );
                if (!$stockStatement) {
                    throw new RuntimeException('Could not lock the stock record.');
                }
                mysqli_stmt_bind_param($stockStatement, 'ii', $itemId, $departmentId);
                mysqli_stmt_execute($stockStatement);
                $stockResult = mysqli_stmt_get_result($stockStatement);
                $stockRow = $stockResult ? mysqli_fetch_assoc($stockResult) : null;
                mysqli_stmt_close($stockStatement);
                if ($stockRow) {
                    $stockUpdate = mysqli_prepare($connection, 'UPDATE stock_master SET quantity = quantity + ?, is_active = 1 WHERE id = ?');
                    if (!$stockUpdate) {
                        throw new RuntimeException('Could not prepare the stock quantity update.');
                    }
                    $stockId = (int) $stockRow['id'];
                    mysqli_stmt_bind_param($stockUpdate, 'ii', $recQty, $stockId);
                    $stockUpdated = mysqli_stmt_execute($stockUpdate) && mysqli_stmt_affected_rows($stockUpdate) === 1;
                    mysqli_stmt_close($stockUpdate);
                    if (!$stockUpdated) {
                        throw new RuntimeException('Could not update stock quantity.');
                    }
                } else {
                    $stockMaster = new StockMaster();
                    $stockMaster->item_id = $itemId;
                    $stockMaster->department_id = $departmentId;
                    $stockMaster->quantity = $recQty;
                    $stockMaster->created_at = date('Y-m-d H:i:s');
                    $stockMaster->is_active = 1;
                    if (!$stockMaster->create()) {
                        throw new RuntimeException('Could not create the stock quantity record.');
                    }
                }

                $stockLot = new StockItemTmp();
                $stockLot->arn_id = $arnId;
                $stockLot->item_id = $itemId;
                $stockLot->qty = $recQty;
                $stockLot->cost = $item['actual_cost'];
                $stockLot->list_price = $item['list_price'];
                $stockLot->invoice_price = $item['invoice_price'];
                $stockLot->department_id = $departmentId;
                $stockLot->status = 1;
                $stockLot->is_cancelled = 0;
                if (!$stockLot->create()) {
                    throw new RuntimeException('Could not create the stock lot.');
                }

                if (!$isScannerImport) {
                    $ITEM_master = new ItemMaster($itemId);
                    $ITEM_master->list_price = $item['list_price'];
                    $ITEM_master->invoice_price = $item['invoice_price'];
                    if (!$ITEM_master->update()) {
                        throw new RuntimeException('Could not update company product prices.');
                    }
                }

                $stockTransaction = new StockTransaction(NULL);
                $stockTransaction->item_id = $itemId;
                $stockTransaction->type = 2;
                $stockTransaction->date = date('Y-m-d');
                $stockTransaction->qty_in = $recQty;
                $stockTransaction->qty_out = 0;
                $stockTransaction->remark = 'ARN #' . $ARN->arn_no . ' received';
                $stockTransaction->created_at = date('Y-m-d H:i:s');
                if (!$stockTransaction->create()) {
                    throw new RuntimeException('Could not write the stock movement.');
                }
            } elseif ($recQty < 0) {
                $deductQty = abs($recQty);
                $deductResult = (new StockItemTmp())->deductFromLatestArnLots($itemId, $departmentId, $deductQty);
                if (empty($deductResult['success'])) {
                    throw new InvalidArgumentException($deductResult['message'] ?? 'Insufficient stock lots for the ARN adjustment.');
                }
                $adjustResponse = (new StockMaster())->adjustQuantity(
                    $itemId,
                    $departmentId,
                    $deductQty,
                    'deductions',
                    'Company ARN adjust #' . $ARN->arn_no
                );
                if (!is_array($adjustResponse) || ($adjustResponse['status'] ?? '') !== 'success') {
                    throw new RuntimeException($adjustResponse['message'] ?? 'Could not adjust stock.');
                }
            }
        }

        $purchaseOrderId = (int) ($data['purchase_order_id'] ?? 0);
        if ($purchaseOrderId > 0 && !$isScannerImport) {
            $poStatement = mysqli_prepare($connection, 'UPDATE purchase_orders SET status = 1 WHERE id = ?');
            if (!$poStatement) {
                throw new RuntimeException('Could not prepare the purchase order update.');
            }
            mysqli_stmt_bind_param($poStatement, 'i', $purchaseOrderId);
            $poUpdated = mysqli_stmt_execute($poStatement) && mysqli_stmt_affected_rows($poStatement) === 1;
            mysqli_stmt_close($poStatement);
            if (!$poUpdated) {
                throw new RuntimeException('Could not update the selected purchase order.');
            }
        }

        if ($supplierId > 0) {
            $newOutstanding = $supplierOutstanding + $totalArn;
            $supplierUpdate = mysqli_prepare($connection, 'UPDATE supplier_master SET outstanding = ? WHERE id = ?');
            if (!$supplierUpdate) {
                throw new RuntimeException('Could not prepare the supplier outstanding update.');
            }
            mysqli_stmt_bind_param($supplierUpdate, 'di', $newOutstanding, $supplierId);
            $supplierUpdated = mysqli_stmt_execute($supplierUpdate) && mysqli_stmt_affected_rows($supplierUpdate) === 1;
            mysqli_stmt_close($supplierUpdate);
            if (!$supplierUpdated) {
                throw new RuntimeException('Could not update the supplier outstanding balance.');
            }
        }

        if (!$connection->commit()) {
            throw new RuntimeException('Could not commit the ARN transaction.');
        }
        $transactionStarted = false;
        $db->transactionActive = false;
        if ($isScannerImport) {
            unset($_SESSION['company_arn_scanner_import']);
        }
        $response = ['status' => 'success', 'arn_id' => $arnId, 'supplier_id' => $supplierId];
    } catch (Throwable $error) {
        if ($transactionStarted) {
            try {
                $connection->rollback();
                $db->transactionActive = false;
            } catch (Throwable $rollbackError) {
                error_log('ARN rollback failed: ' . $rollbackError->getMessage());
            }
        }
        error_log('ARN posting failed: ' . $error->getMessage());
        if ($error instanceof InvalidArgumentException) {
            $response['message'] = $error->getMessage();
        }
        http_response_code(422);
    } finally {
        if ($lockAcquired && $lockName !== null) {
            $releaseStatement = mysqli_prepare($connection, 'SELECT RELEASE_LOCK(?)');
            if ($releaseStatement) {
                mysqli_stmt_bind_param($releaseStatement, 's', $lockName);
                mysqli_stmt_execute($releaseStatement);
                mysqli_stmt_close($releaseStatement);
            }
        }
    }

    echo json_encode($response);
    exit();
}

// ---------- Delete ARN ----------
if (isset($_POST['delete']) && isset($_POST['id'])) {
    $ARN = new ArnMaster($_POST['id']);
    $result = $ARN->delete();

    if ($result) {
        echo json_encode(['status' => 'success']);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Failed to delete ARN.']);
    }
    exit();
}

if (isset($_POST['arn_id'])) {
    $arn_id = intval($_POST['arn_id']);
    $ARN = new ArnMaster(null);
    $items = $ARN->getByArnId($arn_id);
    echo json_encode($items);
}

if (isset($_POST['arn_id_cancel'])) {
    $arn_id = intval($_POST['arn_id_cancel']);
    $ARN = new ArnMaster(null);

    $result = $ARN->cancelArn($arn_id);

    if ($result) {
        echo json_encode(['status' => 'success']);
    } else {
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to cancel ARN. Please try again.'
        ]);
    }
    exit;
}

if (isset($_POST['brand_id'], $_POST['category_id'])) {
    $brandId = (int)$_POST['brand_id'];
    $categoryId = (int)$_POST['category_id'];

    $brandWiseDis = new BrandWiseDis();
    $discounts = $brandWiseDis->getByBrand($brandId, $categoryId);
    
    $discount_01 = 0;
    $discount_02 = 0;
    $discount_03 = 0;
    
    if (!empty($discounts)) {
        $row = $discounts[0]; // first matching record
        $discount_01 = isset($row['discount_percent_01']) ? (float)$row['discount_percent_01'] : 0;
        $discount_02 = isset($row['discount_percent_02']) ? (float)$row['discount_percent_02'] : 0;
        $discount_03 = isset($row['discount_percent_03']) ? (float)$row['discount_percent_03'] : 0;
    }
    
    $total_discount = $discount_01 + $discount_02 + $discount_03;
  
    echo json_encode(['discount_01' => $discount_01, 'discount_02' => $discount_02, 'discount_03' => $discount_03, 'total_discount' => $total_discount]);
    exit();
}

if (isset($_POST['filter'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $db = Database::getInstance();
    $draw = isset($_POST['draw']) ? intval($_POST['draw']) : 1;
    $start = isset($_POST['start']) ? intval($_POST['start']) : 0;
    $length = isset($_POST['length']) ? intval($_POST['length']) : 10;
    $searchValue = isset($_POST['search']['value']) ? $db->escapeString($_POST['search']['value']) : '';
    $orderColumn = isset($_POST['order'][0]['column']) ? intval($_POST['order'][0]['column']) : 1;
    $orderDir = isset($_POST['order'][0]['dir']) ? $db->escapeString($_POST['order'][0]['dir']) : 'asc';

    $columns = [
        0 => 'id',
        1 => 'arn_no',
        2 => 'invoice_date',
        3 => 'supplier_name',
        4 => 'payment_type',
        5 => 'total_arn_value',
        6 => 'paid_amount',
        7 => 'status'
    ];

    $orderBy = isset($columns[$orderColumn]) ? $columns[$orderColumn] : 'arn_no';

    $query = "SELECT SQL_CALC_FOUND_ROWS am.id, am.arn_no, am.invoice_date, cm.code, cm.name, am.purchase_type, am.total_arn_value, am.paid_amount,
              CASE WHEN am.is_cancelled = 1 THEN 'Cancelled' ELSE 'Active' END as status
              FROM arn_master am
              LEFT JOIN supplier_master cm ON am.supplier_id = cm.id
              WHERE 1=1";

    if (!empty($searchValue)) {
        $query .= " AND (am.arn_no LIKE '%$searchValue%' OR CONCAT(cm.code, ' - ', cm.name) LIKE '%$searchValue%')";
    }

    $query .= " ORDER BY $orderBy $orderDir LIMIT $start, $length";

    $result = $db->readQuery($query);

    $data = [];

    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $supplierName = (!empty($row['code']) && !empty($row['name'])) ? $row['code'] . ' - ' . $row['name'] : 'N/A';
            $data[] = [
                'id' => $row['id'],
                'arn_no' => $row['arn_no'],
                'invoice_date' => $row['invoice_date'],
                'supplier_name' => $supplierName,
                'payment_type' => $row['purchase_type'],
                'total_arn_value' => number_format($row['total_arn_value'], 2),
                'paid_amount' => number_format($row['paid_amount'], 2),
                'status' => $row['status']
            ];
        }

        $totalResult = $db->readQuery("SELECT FOUND_ROWS() as total");
        $totalRow = mysqli_fetch_assoc($totalResult);
        $totalRecords = $totalRow['total'];

        $response = [
            'draw' => $draw,
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $totalRecords,
            'data' => $data
        ];

        echo json_encode($response);
        exit();
    }
}


