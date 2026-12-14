<?php
require '../../config/db.php';
require '../../includes/notification_helper.php';
require '../../includes/sales_helpers.php';   // also loads fund_helpers.php and profit_rules.php (require_once)
require '../../includes/product_unit_helpers.php';
require_once '../../includes/sms_messages.php'; // NEW: customer SMS (MY MOTIVE SMS, messages 2 and 3)
require_once '../../includes/digital_payment_helpers.php'; // NEW: Digital Payment (MTN MoMo through XentriPay)
require_role(['Admin', 'Manager', 'Employee']);
header('Cache-Control: no-store, no-cache, must-revalidate'); // NEW (spec 22): Back never shows an old filled form from the cache
require_once '../../includes/price_approval.php'; // NEW (Customer First 3.5): the existing below-set-price approval, completed
pa_ensure($conn); pa_reason_ensure($conn); require_once '../../includes/sale_charges.php'; sc_ensure($conn); // NEW (Task 11 / 1.3): optional charges and VAT // NEW (Task 12): discount reason codes

$customers = mysqli_query($conn, 'SELECT id, name, phone FROM customers WHERE is_active = 1 ORDER BY name'); // CHANGED: phone, to fill in the Digital Payment pop-up
$customerList = [];
while ($c = mysqli_fetch_assoc($customers)) { $customerList[] = $c; }

$catalog = mysqli_query($conn, "SELECT id, item_type, product_name, product_code, selling_price, quantity, unit FROM products WHERE is_active = 1 ORDER BY item_type, product_name");
$catalogList = [];
while ($p = mysqli_fetch_assoc($catalog)) { $catalogList[] = $p; }
// NEW (Delegations): how each offering is fulfilled (Internal / Delegatable / External Only / Not Available).
$dlFulfil = []; try { $dlR = mysqli_query($conn, 'SELECT product_id, fulfilment, delegation_allowed FROM dl_offering_settings'); if ($dlR) { foreach (mysqli_fetch_all($dlR, MYSQLI_ASSOC) as $dlX) { $dlFulfil[(int) $dlX['product_id']] = $dlX['fulfilment'] === 'Delegatable' && !(int) $dlX['delegation_allowed'] ? 'Internal' : $dlX['fulfilment']; } } } catch (Throwable $e) { $dlFulfil = []; }

// NEW (Proforma): a proforma is a quotation kept outside `sales`; converting one fills this form and records the real sale once.
require_once __DIR__ . '/../../includes/proforma_helpers.php';
pf_ensure($conn);
require_once __DIR__ . '/../../includes/installment_helpers.php'; // NEW (Installments)
inst_ensure($conn);
$pfConvertId = (int) ($_POST['from_proforma'] ?? $_GET['from_proforma'] ?? 0);
$pfConvert = null; $pfConvertItems = [];
if ($pfConvertId) {
    if (!access_can('sales.proforma_convert', $conn)) { header('Location: proformas.php?error=' . urlencode('Only authorized users can convert a proforma into an invoice.')); exit; }
    $pfConvert = pf_get($conn, $pfConvertId);
    if (!$pfConvert || !in_array($pfConvert['status'], ['Open', 'Expired'], true)) { header('Location: proformas.php?error=' . urlencode('This proforma can no longer be converted (already converted or cancelled).')); exit; }
    $pfConvertItems = pf_items($conn, $pfConvertId);
}

$itemProductIds = array_map(function ($p) { return $p['id']; }, array_filter($catalogList, function ($p) { return $p['item_type'] === 'Item'; }));
$unitsMap = product_units_map($conn, $itemProductIds);

/* NEW (spec 22): one sale per form. Each New Sale form carries its own token; once a sale (or proforma) is saved
   with it, the same form cannot save again — a second click, a refresh or the browser's Back then Save opens the sale
   already recorded instead of recording it twice. */
if (!isset($_SESSION['sale_form_done']) || !is_array($_SESSION['sale_form_done'])) { $_SESSION['sale_form_done'] = []; }
$saleTokenDone = function (string $url) {
    $t = (string) ($_POST['sale_token'] ?? '');
    if ($t !== '') { $_SESSION['sale_form_done'][$t] = $url; if (count($_SESSION['sale_form_done']) > 40) { $_SESSION['sale_form_done'] = array_slice($_SESSION['sale_form_done'], -40, null, true); } }
};
if (isset($_POST['save'])) {
    $postedToken = (string) ($_POST['sale_token'] ?? '');
    if ($postedToken !== '' && isset($_SESSION['sale_form_done'][$postedToken])) {
        $done = (string) $_SESSION['sale_form_done'][$postedToken];
        header('Location: ' . $done . (strpos($done, '?') === false ? '?' : '&') . 'info=' . urlencode('This sale was already recorded. Nothing was recorded twice.'));
        exit;
    }
    $customerId = filter_input(INPUT_POST, 'customer_id', FILTER_VALIDATE_INT) ?: null;
    $saleDate = $_POST['sale_date'] ?? date('Y-m-d');
    $paymentMethod = $_POST['payment_method'] ?? '';
    $isProforma = $paymentMethod === 'Proforma'; // NEW (Proforma): saved as a quotation, not as a sale
    $isInstallment = !$isProforma && ($_POST['payment_option'] ?? 'full') === 'installment'; // NEW (Installments)
    $instFrequency = (string) ($_POST['inst_frequency'] ?? '');
    $instRows = $isInstallment ? inst_rows_from_post($_POST) : [];
    $pfPayRef = mb_substr(trim((string) ($_POST['payment_reference'] ?? '')), 0, 120); // NEW (Proforma conversion to a paid invoice)
    $digitalPaymentId = (int) filter_input(INPUT_POST, 'digital_payment_id', FILTER_VALIDATE_INT); // NEW: the CONFIRMED Digital Payment of this sale
    $discountAmount = filter_input(INPUT_POST, 'discount_amount', FILTER_VALIDATE_FLOAT);
    $discountAmount = $discountAmount === false || $discountAmount === null ? 0 : $discountAmount;
    $amountPaidInput = filter_input(INPUT_POST, 'amount_paid', FILTER_VALIDATE_FLOAT);
    $amountPaidInput = $amountPaidInput === false || $amountPaidInput === null ? 0 : $amountPaidInput;

    $catalogIds = $_POST['catalog_id'] ?? [];
    $quantities = $_POST['quantity'] ?? [];
    $unitChoices = $_POST['unit_choice'] ?? [];
    $unitPrices = $_POST['unit_price'] ?? [];

    $validDate = DateTime::createFromFormat('Y-m-d', $saleDate);
    $lineItems = [];
    $subtotal = 0;
    $lineError = null;

    // CHANGED: total base units requested per product across ALL lines. Previously each line was
    // checked against the full stock on its own, so the same product on two lines could oversell.
    $requestedBaseUnits = [];

    foreach ($catalogIds as $index => $catalogId) {
        $catalogId = (int) $catalogId;
        $qty = (int) ($quantities[$index] ?? 0);
        if ($catalogId <= 0 || $qty <= 0) { continue; }

        $found = null;
        foreach ($catalogList as $p) { if ((int) $p['id'] === $catalogId) { $found = $p; break; } }
        if (!$found) { continue; }

        $isService = $found['item_type'] === 'Service';
        // NEW (Delegations): an offering RISE MOTIVE cannot currently provide is not sold (record it as an unavailable request).
        if (($dlFulfil[$catalogId] ?? 'Internal') === 'Not Available') {
            $lineError = '"' . $found['product_name'] . '" is marked Not Available: RISE MOTIVE cannot provide it now. Record it in Delegations → Unavailable requests.';
            break;
        }
        $packLabel = 'Piece';
        $packSize = 1;

        if (!$isService) {
            // Re-validate the chosen unit server-side against this product's
            // actual defined units — never trust a client-submitted pack size.
            $productUnits = $unitsMap[$catalogId] ?? [];
            $selectedUnitName = trim($unitChoices[$index] ?? '');
            $matchedUnit = product_unit_match($productUnits, $selectedUnitName); // CHANGED: ignores stray spaces / capitals
            if (!$matchedUnit) {
                $lineError = 'Please select a valid unit for "' . $found['product_name'] . '".';
                break;
            }
            $packLabel = $matchedUnit['unit_name'];
            $packSize = $matchedUnit['pack_size'];

            // CHANGED: check the running total for this product, not just this line.
            $baseUnitsRequested = $qty * $packSize;
            $requestedBaseUnits[$catalogId] = ($requestedBaseUnits[$catalogId] ?? 0) + $baseUnitsRequested;
            if (!$isProforma && $requestedBaseUnits[$catalogId] > (int) $found['quantity']) { // a proforma (quotation) does not take stock
                $lineError = 'Not enough stock for "' . $found['product_name'] . '" (only ' . $found['quantity'] . ' ' . ($found['unit'] ?: 'units') . ' available, all lines for this product need ' . $requestedBaseUnits[$catalogId] . ').';
                break;
            }
        }

        $price = (float) ($unitPrices[$index] ?? 0);
        // NEW: a negative price would create negative revenue and fake profit.
        if ($price < 0) {
            $lineError = 'The price of "' . $found['product_name'] . '" cannot be negative.';
            break;
        }
        $lineTotal = $qty * $price;
        $subtotal += $lineTotal;
        $setPrice = round((float) $found['selling_price'] * $packSize, 2); // NEW (3.5): the set price of this line (RM Offerings price × pack size)
        $belowSet = ($belowSet ?? 0) + max(0, ($setPrice - $price) * $qty);

        $lineItems[] = [
            'item_type' => $isService ? 'Service' : 'Product',
            'product_id' => $catalogId,
            'service_name' => null,
            'unit' => !$isService ? $found['unit'] : null,
            'quantity' => $qty,
            'unit_price' => $price,
            'line_total' => $lineTotal,
            'pack_label' => $packLabel,
            'pack_size' => $packSize,
            'set_price' => $setPrice,
        ];
    }

    // NEW (Multi-branch): sales are recorded in the branch you are working in. A CLOSED or TEMPORARILY SUSPENDED branch cannot record new ones.
    require_once __DIR__ . '/../../includes/branch_helpers.php'; // NEW (Multi-branch)
    $brBranch = br_write_branch($conn);
    if (($brBlock = br_operation_block($conn, $brBranch, 'sales')) !== null) {
        $error = $brBlock;
    } elseif (!$validDate || $validDate->format('Y-m-d') !== $saleDate || !in_array($paymentMethod, ['Cash', 'Mobile Money', 'Bank Transfer', 'Credit', 'Digital Payment', 'Proforma'], true)) {
        $error = 'Please provide a valid sale date and payment method.';
    } elseif (empty($lineItems)) {
        $error = 'Add at least one item or service with a valid quantity.';
    } elseif ($lineError) {
        $error = $lineError;
    } elseif ($paymentMethod === 'Credit' && !$customerId) {
        // CHANGED: a Walk-in Customer used to skip the credit approval check entirely,
        // leaving an unpaid balance with nobody recorded to collect it from.
        $error = 'Credit sales need a registered customer. Please select a customer instead of Walk-in.';
    } elseif ($discountAmount < 0 || $discountAmount > $subtotal) {
        $error = 'Discount cannot be negative or greater than the subtotal.';
    } elseif ($isProforma && $pfConvertId) {
        $error = 'Choose how the customer is paying: a proforma is converted into a credit invoice or a paid invoice.';
    } elseif ($isProforma) {
        // NEW (Proforma): saved in its own tables. No stock, no cash / bank / MoMo, no sale, no income, no receivable, no fund.
        $pfValid = (string) ($_POST['valid_until'] ?? '');
        $pfName = mb_substr(trim((string) ($_POST['prospect_name'] ?? '')), 0, 150);
        $pfPhone = preg_replace('/[^0-9+]/', '', (string) ($_POST['prospect_phone'] ?? ''));
        $pfNotes = mb_substr(trim((string) ($_POST['proforma_notes'] ?? '')), 0, 2000);
        $vd = DateTime::createFromFormat('Y-m-d', $pfValid);
        if (!$vd || $vd->format('Y-m-d') !== $pfValid || $pfValid < $saleDate || $pfValid > date('Y-m-d', strtotime($saleDate . ' +180 days'))) {
            $error = 'Give the date until which the proforma prices are valid (from the proforma date, at most 180 days).';
        } elseif (!$customerId && $pfName === '') {
            $error = 'Choose the customer, or give the name of the person the proforma is for.';
        } else {
            try {
                mysqli_begin_transaction($conn);
                $pfId = pf_create($conn, $customerId, $customerId ? '' : $pfName, $customerId ? '' : $pfPhone, $saleDate, $pfValid, $subtotal, $discountAmount, $lineItems, $pfNotes, $brBranch, (int) current_user_id());
                mysqli_commit($conn);
                $sent = !empty($_POST['proforma_sms']) ? pf_sms($conn, $pfId, (int) current_user_id()) : false;
                $saleTokenDone('proformas.php?id=' . $pfId);
                header('Location: proformas.php?id=' . $pfId . '&success=' . urlencode('Proforma ' . pf_ref($pfId) . ' saved. It is not a sale: nothing was added to cash, income, receivables or stock.' . ($sent ? ' SMS sent to the customer.' : '')));
                exit;
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                error_log('proforma save failed: ' . $e->getMessage());
                $error = 'Unable to save the proforma. Nothing was saved.' . (current_user_role() === 'Admin' ? ' [' . $e->getMessage() . ']' : '');
            }
        }
    } elseif ($pfConvertId && !in_array($paymentMethod, ['Credit', 'Digital Payment'], true) && mb_strlen($pfPayRef) < 3) {
        // NEW (Proforma): a conversion into a PAID invoice needs the actual payment details.
        $error = 'Converting into a paid invoice: give the payment details (MoMo / bank reference, or who received the cash and the receipt number).';
    } elseif ($paymentMethod === 'Digital Payment' && ($digitalProblem = dp_validate_for_sale($conn, $digitalPaymentId, (int) current_user_id(), (float) $amountPaidInput)) !== null) {
        // NEW: a Digital Payment sale can only be recorded with a payment that XentriPay has CONFIRMED (and that was not used before).
        $error = $digitalProblem;
    } else {
        $totalAmount = $subtotal - $discountAmount;
        // NEW (Task 11 / 1.3): the charges the employee ticked (and only those, plus any charge management made required) and VAT
        // according to Tax Intelligence (never charged unless RISE MOTIVE is registered). The total payable includes them.
        $scCalc = sc_compute($conn, $lineItems, (float) $subtotal, (float) $discountAmount, (array) ($_POST['charge'] ?? []), isset($_POST['vat_mode']) ? (string) $_POST['vat_mode'] : null, $saleDate, (string) current_user_role());
        $totalAmount = $scCalc['total'];
        if ($scCalc['error']) { $error = $scCalc['error']; }
        elseif ($paymentMethod !== 'Credit' && $totalAmount > 0 && $amountPaidInput <= 0) {
            $error = 'Please enter the Amount Paid. It can only be zero when the payment method is Credit.';
        } elseif ($amountPaidInput < 0 || $amountPaidInput > $totalAmount + 0.01) {
            $error = 'Amount paid cannot be negative or greater than the total.';
        } elseif ($isInstallment && !$customerId) {
            $error = 'Installment payment needs a registered customer (choose the customer instead of Walk-in).';
        } elseif ($isInstallment && ($instProblem = inst_validate($instRows, (float) $totalAmount, $saleDate, (float) $amountPaidInput, $instFrequency)) !== null) {
            $error = $instProblem; // NEW (Installments): the agreement must add up exactly to the total payable
        } else {
            $userId = current_user_id();
            $role = current_user_role();

            // CHANGED (3.5): a unit price typed BELOW the set price needs the same approval as a discount (it used to go through).
            $belowSet = round($belowSet ?? 0, 2);
            $needsDiscountApproval = ($discountAmount > 0 || $belowSet > 0) && $role === 'Employee';
            // CHANGED (Task 12): every discount (and every price below the set price) needs a reason chosen from the list;
            // "Other" needs a written explanation. Employees' requests still wait for manager approval as before.
            $priceReason = ''; $reasonCode = null;
            if ($discountAmount > 0 || $belowSet > 0) {
                [$reasonCode, $priceReason, $reasonErr] = pa_reason_from_post($_POST);
                if ($reasonErr !== '') { $error = $reasonErr . ' (' . ($belowSet > 0 ? 'RWF ' . number_format($belowSet, 2) . ' below the set price' : 'discount RWF ' . number_format($discountAmount, 2)) . ')'; }
            }
        }
        if (empty($error) && isset($needsDiscountApproval)) {

            // Automatic Credit Eligibility: customers with fewer than 500
            // Loyalty Points cannot complete a Credit sale without
            // Manager/Admin approval (see approve_discount.php).
            $needsCreditApproval = false;
            if (($paymentMethod === 'Credit' || $isInstallment) && $customerId) { // CHANGED: an installment agreement is credit too
                $customerPointsStatement = mysqli_prepare($conn, 'SELECT loyalty_points FROM customers WHERE id = ?');
                mysqli_stmt_bind_param($customerPointsStatement, 'i', $customerId);
                mysqli_stmt_execute($customerPointsStatement);
                $customerPointsRow = mysqli_fetch_assoc(mysqli_stmt_get_result($customerPointsStatement));
                $customerLoyaltyPoints = $customerPointsRow ? (int) $customerPointsRow['loyalty_points'] : 0;
                $needsCreditApproval = customer_credit_status($customerLoyaltyPoints) === 'Not Allowed';
            }

            $needsApproval = $needsDiscountApproval || $needsCreditApproval;
            $status = $needsApproval ? 'Pending Discount Approval' : sales_compute_status($amountPaidInput, $totalAmount);
            $priced = $discountAmount > 0 || $belowSet > 0; // CHANGED (3.5): discount OR lines below the set price
            $discountRequestedBy = $priced ? $userId : null;
            $discountApprovedBy = ($priced && !$needsApproval) ? $userId : null;
            $discountApprovedAt = ($priced && !$needsApproval) ? date('Y-m-d H:i:s') : null;
            $needsCreditApprovalInt = (int) $needsCreditApproval;

            // CHANGED: the sale, its lines, the stock deduction, the income record and the fund
            // allocation are saved together. If any step fails, NOTHING is saved and the user
            // sees a clear message instead of a half-recorded sale.
            $saved = false;
            mysqli_begin_transaction($conn);
            try {
                $saleStatement = mysqli_prepare($conn, 'INSERT INTO sales
                    (customer_id, sale_date, subtotal, discount_amount, total_amount, amount_paid, payment_method, status, discount_requested_by, discount_approved_by, discount_approved_at, recorded_by, needs_credit_approval)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                mysqli_stmt_bind_param($saleStatement, 'isddddssiisii',
                    $customerId, $saleDate, $subtotal, $discountAmount, $totalAmount, $amountPaidInput, $paymentMethod, $status,
                    $discountRequestedBy, $discountApprovedBy, $discountApprovedAt, $userId, $needsCreditApprovalInt);
                mysqli_stmt_execute($saleStatement);
                $saleId = mysqli_insert_id($conn);
                br_stamp($conn, 'sales', (int) $saleId, $brBranch); // NEW (Multi-branch)
                if ($priced) { // NEW (3.5): reason of the below-set-price request
                    $pr = $priceReason !== '' ? $priceReason : null; $sid = (int) $saleId; $pa = mysqli_prepare($conn, 'UPDATE sales SET discount_reason = ?, discount_reason_code = ? WHERE id = ?'); mysqli_stmt_bind_param($pa, 'ssi', $pr, $reasonCode, $sid); mysqli_stmt_execute($pa);
                }

                sc_save($conn, (int) $saleId, $scCalc); // NEW (Task 11 / 1.3): a copy of each charge applied, and the VAT
                foreach ($lineItems as $item) {
                    $itemStatement = mysqli_prepare($conn, 'INSERT INTO sale_items (sale_id, item_type, product_id, service_name, quantity, unit, unit_price, line_total, pack_label, pack_size) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    mysqli_stmt_bind_param($itemStatement, 'isisssddsi', $saleId, $item['item_type'], $item['product_id'], $item['service_name'], $item['quantity'], $item['unit'], $item['unit_price'], $item['line_total'], $item['pack_label'], $item['pack_size']);
                    mysqli_stmt_execute($itemStatement);
                    $siId = (int) mysqli_insert_id($conn); mysqli_query($conn, 'UPDATE sale_items SET set_price = ' . (float) $item['set_price'] . ' WHERE id = ' . $siId); // NEW (3.5)
                }

                if ($isInstallment) {
                    // NEW (Installments): the agreement, with the money paid now applied to the first installments.
                    inst_create($conn, (int) $saleId, $instFrequency, $instRows, mb_substr(trim((string) ($_POST['inst_notes'] ?? '')), 0, 500), $userId ? (int) $userId : null);
                }
                if ($pfConvertId) {
                    // NEW (Proforma): exactly once — if another person converted it meanwhile, this throws and NOTHING is saved.
                    pf_mark_converted($conn, $pfConvertId, (int) $saleId, $paymentMethod === 'Credit' ? 'credit' : 'paid', (int) $userId);
                    $pfDiff = round($totalAmount - (float) $pfConvert['total_amount'], 2);
                    pf_event($conn, $pfConvertId, 'conversion_details', 'Payment method ' . $paymentMethod . ($pfPayRef !== '' ? ' · payment details: ' . $pfPayRef : '') . ' · amount paid RWF ' . number_format((float) $amountPaidInput, 2)
                        . (abs($pfDiff) >= 0.01 ? ' · invoice total RWF ' . number_format($totalAmount, 2) . ' differs from the proforma by RWF ' . number_format($pfDiff, 2) : ' · same total as the proforma'), (int) $userId);
                }
                if ($paymentMethod === 'Digital Payment') {
                    // NEW: attach the CONFIRMED digital payment to this sale, once. If it was already used, nothing is saved.
                    dp_consume_for_sale($conn, $digitalPaymentId, (int) $saleId, (int) $userId, (float) $amountPaidInput);
                }

                if (!$needsApproval) {
                    // CHANGED: passes the user. A fully paid sale allocates its profit to the Funds here.
                    sales_finalize($conn, $saleId, $userId ? (int) $userId : null);
                }

                mysqli_commit($conn);
                $saved = true;
            } catch (mysqli_sql_exception $e) {
                mysqli_rollback($conn);
                error_log('new_sale failed: ' . $e->getMessage());
                $error = 'Unable to record the sale. Nothing was saved. Please try again.';
                // NEW: an Admin also sees the technical cause (e.g. a missing column), so problems on
                // the live server can be fixed without access to its error log.
                if (current_user_role() === 'Admin') { $error .= ' [Technical detail for Admin: ' . $e->getMessage() . ']'; }
            } catch (RuntimeException $e) {
                mysqli_rollback($conn);
                $error = $e->getMessage() . ' Nothing was saved.';
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                error_log('new_sale failed: ' . $e->getMessage());
                $error = 'Unable to record the sale. Nothing was saved. Please try again.';
                if (current_user_role() === 'Admin') {
                    $error .= ' [Technical detail for Admin: ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ' line ' . $e->getLine() . ']';
                }
            }

            if ($saved) {
                // NEW: receipt (paid) or credit SMS to the customer, only once the sale is saved and
                // completed. A sale waiting for approval gets its SMS when it is approved.
                if (!$needsApproval) {
                    sms_notify_sale_created($conn, (int) $saleId, $userId ? (int) $userId : null);
                }

                $successMessage = $pfConvertId ? 'Proforma ' . pf_ref($pfConvertId) . ' converted into invoice RM' . str_pad((string) $saleId, 6, '0', STR_PAD_LEFT) . '.' : 'Sale recorded successfully.';
                // NEW (Phase 5): services set to need an agreement get one, filled from this sale (generated when an approved template is active).
                try { if (is_file(__DIR__ . '/../../includes/sa_helpers.php')) { require_once __DIR__ . '/../../includes/sa_helpers.php'; $saNums = sa_on_sale($conn, (int) $saleId, $userId ? (int) $userId : null);
                    if ($saNums) { $successMessage .= ' Service agreement ' . implode(', ', $saNums) . ' prepared: check the project details and send it for signature (Service Agreements).'; } } } catch (Throwable $e) { error_log('sa_on_sale: ' . $e->getMessage()); }
                if ($needsApproval) {
                    if ($needsDiscountApproval && $needsCreditApproval) {
                        $successMessage = 'Sale saved. Waiting for manager approval — this customer has fewer than 500 Loyalty Points and a discount was requested.';
                    } elseif ($needsCreditApproval) {
                        $successMessage = 'Sale saved. This customer has fewer than 500 Loyalty Points, so the Credit sale needs manager approval before it is completed.';
                    } else {
                        $successMessage = 'Sale saved. Waiting for manager approval of the price below the set price before invoicing.';
                    }
                }

                // NEW (Delegations): a line that only an RM Tasker can provide goes straight to choosing the Tasker.
                if (in_array('External Only', array_map(function ($li) use ($dlFulfil) { return $dlFulfil[(int) $li['product_id']] ?? 'Internal'; }, $lineItems), true)) {
                    $saleTokenDone('invoice.php?id=' . $saleId);
                    header('Location: ../delegations/new.php?sale=' . $saleId . '&success=' . urlencode($successMessage . ' Now choose the RM Tasker for the external service.'));
                    exit;
                }
                $saleTokenDone('invoice.php?id=' . $saleId);
                header('Location: invoice.php?id=' . $saleId . '&success=' . urlencode($successMessage));
                exit;
            }
        }
    }
}

include '../../includes/header.php'; include '../../includes/sidebar.php';
?>

<style>
.rm-searchable { position: relative; }
.rm-searchable-dropdown {
    display: none;
    position: absolute;
    z-index: 30;
    top: calc(100% + 4px);
    left: 0;
    right: 0;
    background: #fff;
    border: 1px solid #E2E5EF;
    border-radius: 10px;
    max-height: 230px;
    overflow-y: auto;
    box-shadow: 0 10px 30px rgba(30,35,51,.10);
    padding: 4px;
}
.rm-searchable-option {
    padding: 8px 10px;
    border-radius: 7px;
    cursor: pointer;
    font-size: 14px;
    display: flex;
    justify-content: space-between;
    gap: 8px;
}
.rm-searchable-option:hover,
.rm-searchable-option.active {
    background: #EEF1FE;
}
.rm-searchable-option .opt-meta {
    color: #8A90A3;
    font-size: 12px;
    white-space: nowrap;
}
.rm-searchable-empty {
    padding: 10px;
    font-size: 13px;
    color: #8A90A3;
    text-align: center;
}
</style>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2><?= $pfConvert ? 'Convert proforma ' . pf_e($pfConvert['ref']) . ' into an invoice' : 'New Sale'; ?></h2>
    <a href="index.php" class="rm-btn rm-btn-light">Back to Sales</a>
</div>

<?php if (isset($error)) { ?>
<div class="alert alert-danger d-flex align-items-center gap-2 mb-3" style="border-radius:10px; border:none; background:var(--accent-red-bg); color:var(--accent-red); font-size:13px; padding:10px 14px;">
    <i class="bi bi-exclamation-circle-fill"></i>
    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
</div>
<?php } ?>

<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <form method="POST" id="saleForm">
            <input type="hidden" name="sale_token" value="<?= htmlspecialchars(bin2hex(random_bytes(16)), ENT_QUOTES, 'UTF-8'); ?>"><?php /* NEW (spec 22): one sale per form */ ?>
            <input type="hidden" name="digital_payment_id" id="digitalPaymentId" value=""><!-- NEW: set when the customer has paid by Digital Payment -->
            <?php if ($pfConvert) { ?>
            <input type="hidden" name="from_proforma" value="<?= (int) $pfConvert['id']; ?>">
            <div class="alert py-2 small mb-3" style="background:#EEF1FD;color:#1E2FE0;border:none;border-radius:10px"><i class="bi bi-file-earmark-arrow-up me-1"></i>
                Converting <b><?= pf_e($pfConvert['ref']); ?></b> (<?= pf_e($pfConvert['display_name']); ?>, RWF <?= number_format((float) $pfConvert['total_amount'], 2); ?>, issued <?= pf_e(date('d M Y', strtotime($pfConvert['issue_date']))); ?><?= $pfConvert['status'] === 'Expired' ? ', <b>validity passed</b> – confirm the prices with the customer' : ''; ?>).
                Choose <b>Credit</b> for a credit invoice (the customer pays later) or the method the customer <b>already paid</b> with. The sale, payment or receivable and stock are recorded once; the proforma stays linked to the invoice.</div>
            <?php } ?>
            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label class="form-label small fw-semibold text-muted">Customer</label>
                    <div class="rm-searchable" id="customerField"></div>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold text-muted">Sale Date</label>
                    <input type="date" name="sale_date" class="form-control rm-input" value="<?= date('Y-m-d'); ?>" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold text-muted">Payment Method</label>
                    <select name="payment_method" class="form-select rm-input" required>
                        <?php if ($pfConvert) { ?><option value="" selected disabled>Choose: credit or how it was paid</option><?php } ?>
                        <option value="Cash">Cash</option>
                        <option value="Mobile Money">Mobile Money</option>
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="Credit">Credit</option>
                        <?php // Digital Payment provider: PawaPay (current) or XentriPay (earlier). The option is offered only when the provider is set up.
                        $dpReady = false; foreach (['pawapay_configured', 'xentripay_configured'] as $dpFn) { if (function_exists($dpFn)) { try { $dpReady = (bool) $dpFn(); } catch (Throwable $e) { $dpReady = false; } break; } } ?>
                        <option value="Digital Payment"<?= $dpReady ? '' : ' disabled'; ?>>Digital Payment<?= $dpReady ? '' : ' (not set up yet)'; ?></option>
                        <?php if (!$pfConvert) { ?><option value="Proforma"<?= ($_POST['payment_method'] ?? '') === 'Proforma' ? ' selected' : ''; ?>>Proforma (quotation only)</option><?php } ?><!-- NEW (Proforma) -->
                    </select>
                </div>
            </div>
            <!-- NEW (Proforma): only for a proforma. It is a quotation: no stock, payment, income or receivable. -->
            <div id="proformaBox" class="p-3 mb-3" style="display:none;background:#F5F7FF;border:1px solid #DCE2FB;border-radius:10px">
                <div class="small mb-2" style="color:#1E2FE0"><i class="bi bi-info-circle me-1"></i><b>Proforma</b>: a quotation for the customer to decide. It is not a sale and not a debt: nothing is added to cash, income, receivables or stock until it is converted into an invoice.</div>
                <div class="row g-2">
                    <div class="col-md-3"><label class="form-label small fw-semibold text-muted mb-0">Prices valid until</label><input type="date" name="valid_until" class="form-control rm-input" value="<?= pf_e($_POST['valid_until'] ?? date('Y-m-d', strtotime('+' . PF_DEFAULT_VALID_DAYS . ' days'))); ?>"></div>
                    <div class="col-md-3 pf-prospect"><label class="form-label small fw-semibold text-muted mb-0">Name (if not a registered customer)</label><input name="prospect_name" maxlength="150" class="form-control rm-input" value="<?= pf_e($_POST['prospect_name'] ?? ''); ?>"></div>
                    <div class="col-md-2 pf-prospect"><label class="form-label small fw-semibold text-muted mb-0">Phone</label><input name="prospect_phone" maxlength="30" class="form-control rm-input" value="<?= pf_e($_POST['prospect_phone'] ?? ''); ?>"></div>
                    <div class="col-md-4"><label class="form-label small fw-semibold text-muted mb-0">Specific terms or notes for this proforma (optional)</label><input name="proforma_notes" maxlength="2000" class="form-control rm-input" value="<?= pf_e($_POST['proforma_notes'] ?? ''); ?>" placeholder="e.g. delivery in 5 days after confirmation"></div>
                </div>
                <label class="small mt-2 d-block"><input type="checkbox" name="proforma_sms" value="1" checked> Send the proforma SMS to the customer</label>
            </div>
            <?php if ($pfConvert) { ?><div id="payRefBox" class="mb-3" style="display:none"><label class="form-label small fw-semibold text-muted mb-0">Payment details (paid invoice)</label>
                <input name="payment_reference" maxlength="120" class="form-control rm-input" value="<?= pf_e($_POST['payment_reference'] ?? ''); ?>" placeholder="MoMo / bank reference, or cash receipt number and who received it"></div><?php } ?>

            <label class="form-label small fw-semibold text-muted">Items</label>
            <table class="table table-bordered bg-white align-middle" id="itemsTable">
                <thead>
                    <tr>
                        <th style="width:100px;">Type</th>
                        <th style="min-width:170px;">Item / Service</th>
                        <th style="width:140px;">Sold As</th>
                        <th style="width:80px;">Qty</th>
                        <th style="width:120px;">Price / Unit Sold</th>
                        <th style="width:110px;">Line Total</th>
                        <th style="width:40px;"></th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
            <button type="button" id="addRow" class="rm-btn rm-btn-outline-primary rm-btn-sm mb-4"><i class="bi bi-plus-circle me-1"></i>Add Item</button>

            <div class="row g-3 mb-4 justify-content-end">
                <div class="col-md-4">
                    <label class="form-label small fw-semibold text-muted">Discount (RWF)</label>
                    <input type="number" name="discount_amount" id="discountInput" class="form-control rm-input" min="0" step="0.01" value="0">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold text-muted">Amount Paid (RWF)</label>
                   <input type="number" name="amount_paid" id="amountPaidInput" class="form-control rm-input" min="0.01" step="0.01" placeholder="Enter amount received" required>
                </div>
            </div>
            <div class="d-flex justify-content-end"><?= pa_reason_field($_POST); // NEW (Task 12): reason for a discount, from the list ?></div>

            <!-- NEW (Installments): Full payment or an installment agreement with its schedule -->
            <div class="mb-3" id="payOptionRow">
                <label class="form-label small fw-semibold text-muted mb-0">Payment option</label>
                <select name="payment_option" id="payOption" class="form-select rm-input" style="max-width:260px">
                    <option value="full">Full payment</option>
                    <option value="installment"<?= ($_POST['payment_option'] ?? '') === 'installment' ? ' selected' : ''; ?>>Installment payment</option>
                </select>
            </div>
            <div id="instBox" class="p-3 mb-3" style="display:none;background:#F4FBF7;border:1px solid #CDEBDC;border-radius:10px">
                <div class="small mb-2" style="color:#0A6B43"><i class="bi bi-calendar-check me-1"></i><b>Installment agreement.</b> Any amount paid now goes to the first installment(s). Each installment has its own due date; the overdue charge (1% a day) applies to an installment only after ITS due date, on what is unpaid of it.</div>
                <div class="row g-2 align-items-end mb-2">
                    <div class="col-6 col-md-3"><label class="form-label small text-muted mb-0">Frequency</label><select name="inst_frequency" id="instFreq" class="form-select form-select-sm"><?php foreach (INST_FREQUENCIES as $f) { ?><option <?= ($_POST['inst_frequency'] ?? 'Monthly') === $f ? 'selected' : ''; ?>><?= $f; ?></option><?php } ?></select></div>
                    <div class="col-6 col-md-2"><label class="form-label small text-muted mb-0">Installments</label><input type="number" id="instCount" min="2" max="<?= INST_MAX; ?>" value="<?= (int) ($_POST['inst_count'] ?? 2); ?>" name="inst_count" class="form-control form-control-sm"></div>
                    <div class="col-6 col-md-3"><label class="form-label small text-muted mb-0">First due date</label><input type="date" id="instFirst" value="<?= htmlspecialchars((string) ($_POST['inst_first'] ?? date('Y-m-d', strtotime('+1 month'))), ENT_QUOTES, 'UTF-8'); ?>" name="inst_first" class="form-control form-control-sm"></div>
                    <div class="col-6 col-md-2"><button type="button" id="instBuild" class="btn btn-success btn-sm w-100">Build schedule</button></div>
                </div>
                <table class="table table-sm bg-white mb-1" style="font-size:13px"><thead><tr><th style="width:40px">#</th><th>Due date</th><th style="width:120px">% of total</th><th style="width:160px">Amount (RWF)</th></tr></thead><tbody id="instRows"></tbody></table>
                <div class="small" id="instCheck"></div>
                <input name="inst_notes" maxlength="500" class="form-control form-control-sm mt-2" placeholder="Agreement notes (optional)" value="<?= htmlspecialchars((string) ($_POST['inst_notes'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
            </div>

            <!-- NEW (3.5): selling below the set price — visible, with the reason, and approval for Employees -->
            <div id="belowSetBox" class="alert alert-warning small py-2 mb-3" style="display:none; border-radius:10px;">
                <div><i class="bi bi-shield-exclamation me-1"></i><strong>Below the set price.</strong> Set price <strong id="bsSet"></strong> · proposed <strong id="bsProp"></strong> · difference <strong id="bsDiff" class="text-danger"></strong></div>
                <?php if (current_user_role() === 'Employee') { ?><div class="mt-1">This sale will wait for <strong>manager approval</strong> before the invoice is released. Choose the discount reason above.</div>
                <?php } else { ?><div class="mt-1 text-muted">As <?= htmlspecialchars(current_user_role(), ENT_QUOTES, 'UTF-8'); ?>, you may approve it yourself; the discount reason above is recorded.</div><?php } // CHANGED (Task 12): reason from the list ?>
            </div>

            <?= sc_form($conn, (string) ($_POST['sale_date'] ?? date('Y-m-d')), (string) current_user_role(), $_POST); // NEW (Task 11 / 1.3) ?>
            <div class="text-end mb-4" style="font-size:14px;">
                <div>Subtotal: <strong id="subtotalDisplay">RWF 0.00</strong></div>
                <div id="scLineDisc" style="display:none">Discount: <strong id="discDisplay">− RWF 0.00</strong></div>
                <div id="scLineCharges" style="display:none">Additional charges: <strong id="chargesDisplay">RWF 0.00</strong></div>
                <div id="scLineVat" style="display:none"><span id="vatLabel">VAT</span>: <strong id="vatDisplay">RWF 0.00</strong></div>
                <div>Total payable: <strong id="totalDisplay" style="font-size:18px; color:var(--accent-blue);">RWF 0.00</strong></div>
            </div>

            <div class="d-grid gap-2 d-md-flex justify-content-end">
                <button type="submit" name="save" id="saveBtn" class="rm-btn rm-btn-primary"><i class="bi bi-check-circle-fill me-2"></i><?= $pfConvert ? 'Convert into invoice' : 'Record Sale'; ?></button>
                <a href="index.php" class="rm-btn rm-btn-secondary">
                    <i class="bi bi-x-circle-fill me-2"></i>Cancel
                </a>
            </div>
        </form>
    </div>
</div>

<script>
// CHANGED: escape any text before it is placed into the page with innerHTML, so product,
// customer or unit names containing < > " ' & cannot break the page or run script.
function escapeHtml(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}

const CATALOG = <?= json_encode(array_map(function ($p) {
    return ['id' => (int) $p['id'], 'type' => $p['item_type'], 'name' => $p['product_name'], 'code' => $p['product_code'], 'price' => (float) $p['selling_price'], 'stock' => (int) $p['quantity'], 'unit' => $p['unit'], 'ff' => $GLOBALS['dlFulfil'][(int) $p['id']] ?? 'Internal']; // ff: NEW (Delegations)
}, $catalogList), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

const CUSTOMERS = <?= json_encode(array_map(function ($c) {
    return ['id' => (int) $c['id'], 'name' => $c['name'], 'phone' => $c['phone'] ?? ''];
}, $customerList), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

const UNITS_MAP = <?= json_encode($unitsMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>; // { productId: [ {unit_name, pack_size, is_base}, ... ] }, Items only

const PF_CONVERT = <?= $pfConvert ? json_encode(['customer_id' => $pfConvert['customer_id'] ? (int) $pfConvert['customer_id'] : null, 'customer_name' => $pfConvert['customer_name'], 'discount' => (float) $pfConvert['discount_amount'],
    'lines' => array_map(function ($i) { return ['type' => $i['item_type'] === 'Service' ? 'Service' : 'Item', 'product_id' => (int) $i['product_id'], 'unit' => $i['pack_label'], 'qty' => (float) $i['quantity'], 'price' => (float) $i['unit_price']]; }, $pfConvertItems)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : 'null'; ?>; // NEW (Proforma conversion)
const itemsBody = document.querySelector('#itemsTable tbody');
const discountInput = document.getElementById('discountInput');
const amountPaidInput = document.getElementById('amountPaidInput');
const paymentMethodSelect = document.querySelector('[name="payment_method"]');
let currentTotal = 0;

// Credit may be left empty; every other method needs an amount above zero.
function syncAmountPaidRule() {
    const isCredit = paymentMethodSelect.value === 'Credit';
    // NEW (Proforma): a proforma takes no payment
    const isPf = paymentMethodSelect.value === 'Proforma';
    const pfBox = document.getElementById('proformaBox'); if (pfBox) { pfBox.style.display = isPf ? '' : 'none'; }
    amountPaidInput.closest('.col-md-4').style.display = isPf ? 'none' : '';
    if (isPf) { amountPaidInput.value = ''; amountPaidInput.required = false; amountPaidInput.min = '0'; }
    const sb = document.getElementById('saveBtn'); if (sb && !PF_CONVERT) { sb.innerHTML = isPf ? '<i class="bi bi-file-earmark-text me-2"></i>Save proforma' : '<i class="bi bi-check-circle-fill me-2"></i>Record Sale'; }
    const prb = document.getElementById('payRefBox'); if (prb) { const paid = paymentMethodSelect.value && !isCredit && paymentMethodSelect.value !== 'Digital Payment'; prb.style.display = paid ? '' : 'none'; prb.querySelector('input').required = paid; }
    if (isPf) { return; }
    const mustPay = !isCredit && currentTotal > 0;
    amountPaidInput.required = mustPay;
    amountPaidInput.min = mustPay ? '0.01' : '0';
    amountPaidInput.placeholder = isCredit ? '0 (optional on credit)' : 'Enter amount received';
}
paymentMethodSelect.addEventListener('change', syncAmountPaidRule);

/**
 * Small reusable "type to filter" dropdown.
 * Renders a text input + hidden input (for form submission) + a filtered list.
 */
function createSearchable(wrapper, options) {
    const {
        items,               // array of { id, label, meta, ...extra }
        hiddenName,          // name attribute for the posted hidden input
        placeholder,
        initialLabel,        // text shown before anything is picked
        initialValue,        // value for the hidden input before anything is picked
        onSelect,             // called with the chosen item (or null when cleared)
    } = options;

    // CHANGED: all values escaped.
    wrapper.innerHTML =
        '<input type="text" class="form-control rm-input rs-input" autocomplete="off" placeholder="' + escapeHtml(placeholder) + '" value="' + escapeHtml(initialLabel || '') + '">' +
        '<input type="hidden" name="' + escapeHtml(hiddenName) + '" value="' + escapeHtml(initialValue !== undefined ? initialValue : '') + '">';

    const input = wrapper.querySelector('.rs-input');
    const hidden = wrapper.querySelector('input[type=hidden]');
    let currentItems = items;

    const dropdown = document.createElement('div');
    dropdown.className = 'rm-searchable-dropdown';
    dropdown.style.position = 'fixed';
    dropdown.style.display = 'none';
    document.body.appendChild(dropdown);

    function positionDropdown() {
        const rect = input.getBoundingClientRect();
        dropdown.style.left = rect.left + 'px';
        dropdown.style.top = (rect.bottom + 4) + 'px';
        dropdown.style.width = rect.width + 'px';
    }

    function renderList(filterText) {
        const f = (filterText || '').trim().toLowerCase();
        const filtered = f === '' ? currentItems : currentItems.filter(function (it) {
            return it.label.toLowerCase().includes(f);
        });

        if (filtered.length === 0) {
            dropdown.innerHTML = '<div class="rm-searchable-empty">No matches found</div>';
        } else {
            // CHANGED: id, label and meta escaped.
            dropdown.innerHTML = filtered.map(function (it) {
                const meta = it.meta ? '<span class="opt-meta">' + escapeHtml(it.meta) + '</span>' : '';
                return '<div class="rm-searchable-option" data-id="' + escapeHtml(it.id) + '"><span>' + escapeHtml(it.label) + '</span>' + meta + '</div>';
            }).join('');
        }
        positionDropdown();
        dropdown.style.display = 'block';
    }

    input.addEventListener('focus', function () { renderList(input.value === (initialLabel || '') ? '' : input.value); });
    input.addEventListener('input', function () {
        hidden.value = '';
        if (onSelect) { onSelect(null); }
        renderList(input.value);
    });

    dropdown.addEventListener('mousedown', function (e) {
        const optEl = e.target.closest('.rm-searchable-option');
        if (!optEl) { return; }
        const id = optEl.getAttribute('data-id');
        const item = currentItems.find(function (it) { return String(it.id) === String(id); });
        if (!item) { return; }
        input.value = item.label;
        hidden.value = item.id;
        dropdown.style.display = 'none';
        if (onSelect) { onSelect(item); }
    });

    document.addEventListener('click', function (e) {
        if (!wrapper.contains(e.target) && !dropdown.contains(e.target)) { dropdown.style.display = 'none'; }
    });
    window.addEventListener('scroll', function () {
        if (dropdown.style.display === 'block') { positionDropdown(); }
    }, true);
    window.addEventListener('resize', function () {
        if (dropdown.style.display === 'block') { positionDropdown(); }
    });

    return {
        setItems: function (newItems) { currentItems = newItems; },
        reset: function (label, value) {
            input.value = label || '';
            hidden.value = value !== undefined ? value : '';
        },
        destroy: function () { dropdown.remove(); },
    };
}

// --- Customer field ---
const customerWidget = createSearchable(document.getElementById('customerField'), {
    items: [{ id: '', label: 'Walk-in Customer' }].concat(CUSTOMERS.map(function (c) { return { id: c.id, label: c.name }; })),
    hiddenName: 'customer_id',
    placeholder: 'Search or select customer',
    initialLabel: 'Walk-in Customer',
    initialValue: '',
});

// --- Item / Service rows ---
function catalogItemsFor(itemType) {
    return CATALOG.filter(function (p) { return p.type === itemType; }).map(function (p) {
        return {
            id: p.id,
            label: p.name + ' (' + p.code + ')',
            meta: itemType === 'Item' ? (p.stock + ' ' + p.unit + ' in stock') : '',
            price: p.price,
            stock: p.stock,
            unit: p.unit,
        };
    });
}

function buildRow() {
    const tr = document.createElement('tr');
    tr.className = 'item-row';
    tr.innerHTML =
        '<td>' +
            '<select class="form-select rm-input type-select">' +
                '<option value="Item">Item</option>' +
                '<option value="Service">Service</option>' +
            '</select>' +
        '</td>' +
        '<td class="target-cell"><div class="rm-searchable catalog-field"></div></td>' +
        '<td class="unit-cell"><span class="text-muted small">N/A</span></td>' +
        '<td><input type="number" class="form-control rm-input qty-input" name="quantity[]" min="1" value="1" required></td>' +
        '<td><input type="number" class="form-control rm-input price-input" name="unit_price[]" min="0" step="0.01" value="0.00"><div class="small set-hint" style="font-size:11px"></div></td>' +
        '<td><span class="line-total">0.00</span></td>' +
        '<td><button type="button" class="btn btn-outline-danger btn-sm remove-row">&times;</button></td>';
    return tr;
}

function bindRow(row) {
    const typeSelect = row.querySelector('.type-select');
    const catalogFieldEl = row.querySelector('.catalog-field');
    const unitCell = row.querySelector('.unit-cell');
    const qty = row.querySelector('.qty-input');
    const priceInput = row.querySelector('.price-input');
    const lineTotalEl = row.querySelector('.line-total');
    const removeBtn = row.querySelector('.remove-row');

    let catalogWidget = null;
    let basePrice = 0; // per-base-unit selling price for the currently selected Item

    function populateUnitCell(productId) {
        const units = UNITS_MAP[productId] || [{ unit_name: 'Piece', pack_size: 1, is_base: true }];
        const select = document.createElement('select');
        select.className = 'form-select rm-input';
        select.name = 'unit_choice[]';
        // CHANGED: unit names escaped (value and visible text).
        select.innerHTML = units.map(function (u) {
            return '<option value="' + escapeHtml(u.unit_name) + '" data-pack-size="' + escapeHtml(u.pack_size) + '">'
                + escapeHtml(u.unit_name) + (u.pack_size > 1 ? ' (' + escapeHtml(u.pack_size) + ' each)' : '') + '</option>';
        }).join('');
        unitCell.innerHTML = '';
        unitCell.appendChild(select);
        select.addEventListener('change', function () {
            const selected = select.options[select.selectedIndex];
            const packSize = selected ? parseInt(selected.getAttribute('data-pack-size') || 1) : 1;
            priceInput.value = (basePrice * packSize).toFixed(2);
            updateTotal();
        });
        // Trigger the price prefill for the default (first) unit selected.
        select.dispatchEvent(new Event('change'));
    }

    function handleSelect(item) {
        const price = item ? item.price : 0;
        // NEW (Delegations): say how the offering is fulfilled.
        let ffNote = row.querySelector('.dl-ff');
        if (!ffNote) { ffNote = document.createElement('div'); ffNote.className = 'dl-ff small mt-1'; catalogFieldEl.parentNode.appendChild(ffNote); }
        const ff = item ? (item.ff || 'Internal') : 'Internal';
        ffNote.innerHTML = ff === 'External Only' ? '<span style="color:#8A5A00">RISE MOTIVE cannot currently provide this service internally, but you may serve the customer through an available RM Tasker. Check the recommended providers before turning the customer away. You choose the Tasker right after saving.</span>'
            : ff === 'Delegatable' ? '<span style="color:#1E2FE0">Can be delegated to an RM Tasker after saving (Sales → Delegate).</span>'
            : ff === 'Not Available' ? '<span class="text-danger">Not available now: record it as an unavailable request instead.</span>' : '';
        basePrice = price;
        if (typeSelect.value === 'Item' && item) {
            populateUnitCell(item.id);
        } else if (typeSelect.value === 'Service') {
            priceInput.value = price.toFixed(2);
        } else {
            unitCell.innerHTML = '<span class="text-muted small">Select item</span>';
            priceInput.value = '0.00';
        }
        updateTotal();
    }

    function initCatalogField() {
        if (catalogWidget) { catalogWidget.destroy(); }
        catalogWidget = createSearchable(catalogFieldEl, {
            items: catalogItemsFor(typeSelect.value),
            hiddenName: 'catalog_id[]',
            placeholder: 'Select ' + (typeSelect.value === 'Service' ? 'service' : 'item'),
            initialLabel: '',
            initialValue: '',
            onSelect: handleSelect,
        });
        priceInput.value = '0.00';
        unitCell.innerHTML = typeSelect.value === 'Service'
            ? '<span class="text-muted small">N/A</span>'
            : '<span class="text-muted small">Select item</span>';
        updateTotal();
    }

    function updateTotal() {
        const price = parseFloat(priceInput.value || 0);
        const q = parseInt(qty.value || 0);
        lineTotalEl.textContent = (price * q).toFixed(2);
        // NEW (3.5): set price of the line (selling price × pack size) and whether the price is below it
        const us = unitCell.querySelector('select'); const pk = us && us.selectedIndex >= 0 ? parseInt(us.options[us.selectedIndex].getAttribute('data-pack-size') || 1) : 1;
        const setP = basePrice * (typeSelect.value === 'Item' ? pk : 1); row.dataset.set = (setP * q).toFixed(2);
        const hint = row.querySelector('.set-hint'); if (hint) { hint.innerHTML = setP > 0 ? (price < setP - 0.004 ? '<span class="text-danger">set ' + setP.toFixed(2) + ' ↓</span>' : '<span class="text-muted">set ' + setP.toFixed(2) + '</span>') : ''; }
        recalcTotals();
    }

    typeSelect.addEventListener('change', initCatalogField);
    qty.addEventListener('input', updateTotal);
    priceInput.addEventListener('input', updateTotal);
    removeBtn.addEventListener('click', function () {
        if (itemsBody.querySelectorAll('.item-row').length > 1) {
            if (catalogWidget) { catalogWidget.destroy(); }
            row.remove();
            recalcTotals();
        }
    });

    initCatalogField();

    // NEW (Proforma conversion): fill this row from a proforma line.
    row._prefill = function (l) {
        typeSelect.value = l.type; initCatalogField();
        const it = catalogItemsFor(l.type).find(function (x) { return x.id === l.product_id; });
        if (!it) { return false; }
        catalogWidget.reset(it.label, it.id); handleSelect(it);
        const us = unitCell.querySelector('select');
        if (us && l.unit) { for (let k = 0; k < us.options.length; k++) { if (us.options[k].value === l.unit) { us.selectedIndex = k; } } us.dispatchEvent(new Event('change')); }
        qty.value = l.qty; priceInput.value = Number(l.price).toFixed(2); updateTotal();
        return true;
    };
}

function recalcTotals() {
    let subtotal = 0;
    itemsBody.querySelectorAll('.item-row').forEach(function (row) {
        subtotal += parseFloat(row.querySelector('.line-total').textContent || 0);
    });
    const discount = parseFloat(discountInput.value || 0);
    const net = Math.max(0, subtotal - discount);
    // NEW (Task 11 / 1.3): optional charges and VAT, calculated the same way as on the server
    const lines = []; itemsBody.querySelectorAll('.item-row').forEach(function (row) { const t = row.querySelector('.type-select'), c = row.querySelector('input[name="catalog_id[]"]'); lines.push({ type: t ? t.value : '', pid: c ? parseInt(c.value || 0, 10) : 0, total: parseFloat(row.querySelector('.line-total').textContent || 0) }); });
    let charges = 0, taxableCharges = 0;
    document.querySelectorAll('#scTable .sc-row').forEach(function (r) {
        const ids = (r.dataset.ids || '').split(',').map(function (x) { return parseInt(x, 10); });
        const match = function (l) { return r.dataset.applies === 'all' || (r.dataset.applies === 'services' && l.type === 'Service') || (r.dataset.applies === 'products' && l.type !== 'Service') || (r.dataset.applies === 'selected' && ids.indexOf(l.pid) >= 0); };
        const concerns = r.dataset.applies === 'all' || lines.some(match);
        r.querySelector('.sc-na').style.display = concerns ? 'none' : ''; const chk = r.querySelector('.sc-chk'); chk.disabled = !concerns || chk.hasAttribute('data-req');
        let base = r.dataset.base === 'net' && r.dataset.applies === 'all' ? net : lines.filter(match).reduce(function (s, l) { return s + l.total; }, 0);
        if (r.dataset.base === 'net' && r.dataset.applies !== 'all' && subtotal > 0) { base = base * net / subtotal; }
        const amt = r.dataset.method === 'percent' ? Math.round(base * parseFloat(r.dataset.rate) ) / 100 : parseFloat(r.dataset.amount);
        const on = concerns && chk.checked;
        r.querySelector('.sc-amt').textContent = on ? amt.toFixed(2) : '0.00'; r.style.opacity = on ? 1 : 0.6;
        if (on) { charges += amt; if (r.dataset.taxable === '1') { taxableCharges += amt; } }
    });
    let vat = 0, vatAdd = 0, vatLabel = 'VAT';
    const vm = document.getElementById('scVatMode');
    if (window.SC_VAT && vm) {
        const rate = window.SC_VAT.rate, base = net + taxableCharges;
        if (vm.value === 'inclusive') { vat = Math.round(base * rate / (100 + rate) * 100) / 100; vatLabel = 'VAT ' + rate + '% (included)'; }
        else if (vm.value === 'exclusive') { vat = Math.round(base * rate) / 100; vatAdd = vat; vatLabel = 'VAT ' + rate + '%'; }
        else { vatLabel = vm.value === 'zero' ? 'VAT zero-rated' : 'VAT exempt'; }
        document.getElementById('scVat').textContent = vat.toFixed(2);
    }
    const total = Math.round((net + charges + vatAdd) * 100) / 100;
    document.getElementById('scLineDisc').style.display = discount > 0 ? '' : 'none'; document.getElementById('discDisplay').textContent = '− RWF ' + discount.toFixed(2);
    document.getElementById('scLineCharges').style.display = charges > 0 ? '' : 'none'; document.getElementById('chargesDisplay').textContent = 'RWF ' + charges.toFixed(2);
    document.getElementById('scLineVat').style.display = (window.SC_VAT && vm) ? '' : 'none'; document.getElementById('vatLabel').textContent = vatLabel; document.getElementById('vatDisplay').textContent = 'RWF ' + vat.toFixed(2);
    let setTotal = 0; itemsBody.querySelectorAll('.item-row').forEach(function (row) { setTotal += parseFloat(row.dataset.set || 0); });
    const box = document.getElementById('belowSetBox'), below = setTotal - net; // NEW (3.5) (charges and VAT are not part of the price)
    if (box) { box.style.display = below > 0.004 ? '' : 'none'; document.getElementById('bsSet').textContent = 'RWF ' + setTotal.toFixed(2); document.getElementById('bsProp').textContent = 'RWF ' + net.toFixed(2); document.getElementById('bsDiff').textContent = '− RWF ' + below.toFixed(2);
    }
    const rb = document.getElementById('discReasonBox'), rs = document.getElementById('discReason'), ro = document.getElementById('discReasonOther'); // NEW (Task 12)
    if (rb) { const need = discount > 0.004 || below > 0.004; rb.style.display = need ? '' : 'none'; rs.required = need; ro.required = need && rs.value === 'other'; ro.style.display = rs.value === 'other' ? 'block' : 'none'; }
    document.getElementById('subtotalDisplay').textContent = 'RWF ' + subtotal.toFixed(2);
    document.getElementById('totalDisplay').textContent = 'RWF ' + total.toFixed(2);
    amountPaidInput.max = total;
    currentTotal = total;
    syncAmountPaidRule();
}

document.getElementById('addRow').addEventListener('click', function () {
    const row = buildRow();
    itemsBody.appendChild(row);
    bindRow(row);
});

discountInput.addEventListener('input', recalcTotals);
document.querySelectorAll('#scTable .sc-chk').forEach(function (c) { if (c.disabled) { c.setAttribute('data-req', '1'); } c.addEventListener('change', recalcTotals); }); // NEW (Task 11)
if (document.getElementById('scVatMode')) { document.getElementById('scVatMode').addEventListener('change', recalcTotals); }
if (document.getElementById('discReason')) { document.getElementById('discReason').addEventListener('change', recalcTotals); } // NEW (Task 12)

// Start with one row.
document.getElementById('addRow').click();
// NEW (Installments): schedule builder. Amount = percentage × total; editing either keeps the other in step.
(function () {
    const opt = document.getElementById('payOption'), box = document.getElementById('instBox'), body = document.getElementById('instRows'), chk = document.getElementById('instCheck');
    const freq = document.getElementById('instFreq'), cnt = document.getElementById('instCount'), first = document.getElementById('instFirst');
    const fmt = function (v) { return Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    const addDue = function (d0, i, f) {
        const d = new Date(d0 + 'T00:00:00');
        if (f === 'Weekly') { d.setDate(d.getDate() + 7 * i); }
        else if (f === 'Annually') { d.setFullYear(d.getFullYear() + i); }
        else { const day = d.getDate(); d.setDate(1); d.setMonth(d.getMonth() + i); const last = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate(); d.setDate(Math.min(day, last)); }
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    };
    function check() {
        let sa = 0, sp = 0; body.querySelectorAll('tr').forEach(function (tr) { sa += parseFloat(tr.querySelector('.ia').value || 0); sp += parseFloat(tr.querySelector('.ip').value || 0); });
        const ok = Math.abs(sa - currentTotal) < 0.01 && Math.abs(sp - 100) < 0.1;
        chk.innerHTML = body.children.length ? (ok ? '<span style="color:#0A6B43">✓ ' + body.children.length + ' installments add up to the total payable RWF ' + fmt(currentTotal) + ' (100%).</span>'
            : '<span class="text-danger">Installments: RWF ' + fmt(sa) + ' (' + sp.toFixed(2) + '%) — total payable RWF ' + fmt(currentTotal) + '. Adjust so they match.</span>') : '';
    }
    function amountFromPct(tr) { tr.querySelector('.ia').value = (Math.round(currentTotal * parseFloat(tr.querySelector('.ip').value || 0)) / 100).toFixed(2); }
    function build() {
        const n = Math.max(2, Math.min(<?= INST_MAX; ?>, parseInt(cnt.value || 2))); cnt.value = n;
        const base = Math.floor(10000 / n) / 100; body.innerHTML = '';
        let used = 0, usedA = 0;
        for (let i = 0; i < n; i++) {
            const pct = i === n - 1 ? Math.round((100 - used) * 100) / 100 : base; used += pct;
            const tr = document.createElement('tr');
            tr.innerHTML = '<td>' + (i + 1) + '</td><td><input type="date" name="inst_due[]" class="form-control form-control-sm id" value="' + addDue(first.value, i, freq.value) + '"' + (freq.value === 'Custom' ? '' : '') + ' required></td>'
                + '<td><input type="number" step="0.01" min="0.01" max="100" name="inst_pct[]" class="form-control form-control-sm ip" value="' + pct.toFixed(2) + '"></td>'
                + '<td><input type="number" step="0.01" min="0.01" name="inst_amount[]" class="form-control form-control-sm ia"></td>';
            body.appendChild(tr);
            if (i === n - 1) { tr.querySelector('.ia').value = (Math.round((currentTotal - usedA) * 100) / 100).toFixed(2); } else { amountFromPct(tr); usedA += parseFloat(tr.querySelector('.ia').value); }
            tr.querySelector('.ip').addEventListener('input', function () { amountFromPct(tr); check(); });
            tr.querySelector('.ia').addEventListener('input', function () { tr.querySelector('.ip').value = currentTotal > 0 ? (parseFloat(this.value || 0) / currentTotal * 100).toFixed(2) : '0'; check(); });
            tr.querySelector('.id').addEventListener('change', check);
        }
        check();
    }
    function sync() {
        const on = opt.value === 'installment' && paymentMethodSelect.value !== 'Proforma';
        box.style.display = on ? '' : 'none';
        document.getElementById('payOptionRow').style.display = paymentMethodSelect.value === 'Proforma' ? 'none' : '';
        body.querySelectorAll('input').forEach(function (i) { i.disabled = !on; });
        if (on && !body.children.length) { build(); }
        if (on) { // with Credit nothing is paid now; with another method, the amount paid now goes to the first installment(s)
            const cr = paymentMethodSelect.value === 'Credit';
            amountPaidInput.required = !cr; amountPaidInput.min = cr ? '0' : '0.01'; amountPaidInput.placeholder = cr ? '0 (nothing paid now)' : 'Paid now (goes to installment 1)';
        }
    }
    document.getElementById('instBuild').addEventListener('click', build);
    opt.addEventListener('change', sync); paymentMethodSelect.addEventListener('change', sync);
    // when the total changes, the amounts follow the percentages
    const tdisp = document.getElementById('totalDisplay'); new MutationObserver(function () { if (opt.value === 'installment') { body.querySelectorAll('tr').forEach(amountFromPct); const rows = body.querySelectorAll('tr'); if (rows.length) { let s = 0; rows.forEach(function (tr, i) { if (i < rows.length - 1) { s += parseFloat(tr.querySelector('.ia').value); } }); rows[rows.length - 1].querySelector('.ia').value = (Math.round((currentTotal - s) * 100) / 100).toFixed(2); } check(); } sync(); }).observe(tdisp, { childList: true });
    sync();
})();
// NEW (Proforma): the customer / prospect fields; and a conversion starts with the proforma's customer, lines and discount.
(function () {
    const cust = document.querySelector('[name="customer_id"]');
    const syncProspect = function () { document.querySelectorAll('.pf-prospect').forEach(function (el) { el.style.display = cust && cust.value ? 'none' : ''; }); };
    if (cust) { document.getElementById('customerField').addEventListener('mousedown', function () { setTimeout(syncProspect, 50); }); }
    syncProspect(); setInterval(syncProspect, 800);
    if (!PF_CONVERT) { syncAmountPaidRule(); return; }
    if (PF_CONVERT.customer_id) { customerWidget.reset(PF_CONVERT.customer_name, PF_CONVERT.customer_id); }
    let first = true;
    PF_CONVERT.lines.forEach(function (l) {
        let row = itemsBody.querySelector('.item-row');
        if (!first) { document.getElementById('addRow').click(); const rows = itemsBody.querySelectorAll('.item-row'); row = rows[rows.length - 1]; }
        first = false;
        row._prefill(l);
    });
    discountInput.value = PF_CONVERT.discount; recalcTotals();
})();
</script>
<?php include '../../includes/digital_payment_ui.php'; ?>
<script>
// NEW: Digital Payment (MTN MoMo through XentriPay) for a new sale.
// With any other payment method nothing here does anything. With Digital Payment, pressing Record Sale opens the pop-up
// (amount + the customer's MTN MoMo number), waits for the customer to approve on their phone, and ONLY THEN saves the sale.
(function () {
    const form = document.getElementById('saleForm');
    const idField = document.getElementById('digitalPaymentId');
    const saveButton = form.querySelector('button[name="save"]');
    const UNRECORDED = <?= json_encode(dp_unrecorded_for_user($conn, (int) current_user_id()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    const isDigital = function () { return paymentMethodSelect.value === 'Digital Payment'; };
    const customerId = function () { const f = form.querySelector('input[name="customer_id"]'); return f ? f.value : ''; };
    const customerPhone = function () { const c = CUSTOMERS.find(function (x) { return String(x.id) === String(customerId()); }); return c ? c.phone : ''; };

    // The amount is asked in the pop-up, so the Amount Paid box must not stop the button first.
    saveButton.addEventListener('click', function () {
        if (isDigital() && !idField.value) { amountPaidInput.required = false; amountPaidInput.min = '0'; }
    });
    // Changing the payment method forgets a confirmed payment that has not been used (it stays in the list of received payments).
    paymentMethodSelect.addEventListener('change', function () { idField.value = ''; });

    form.addEventListener('submit', function (e) {
        if (!isDigital() || idField.value) { return; }
        e.preventDefault();
        if (!(currentTotal > 0)) { alert('Add at least one item with a price before taking a Digital Payment.'); syncAmountPaidRule(); return; }
        DigitalPay.pay({
            purpose: 'sale',
            amount: parseFloat(amountPaidInput.value) || currentTotal,
            maxAmount: currentTotal,
            phone: customerPhone(),
            customerId: customerId(),
            resume: UNRECORDED,
            onClose: function () { syncAmountPaidRule(); },
            onSuccess: function (attempt) {
                // XentriPay has CONFIRMED the payment: now the sale is recorded, with exactly that amount.
                idField.value = attempt.id;
                amountPaidInput.value = attempt.amount;
                const save = document.createElement('input'); save.type = 'hidden'; save.name = 'save'; save.value = '1';
                form.appendChild(save);
                form.submit();
            }
        });
    });
})();
</script>

<script>
/* NEW (spec 22): after a sale is saved its invoice opens. Coming back to this form with the browser's Back button
   leads to the Sales list instead of a filled form that could be saved a second time. */
(function () {
    var KEY = 'rm_sale_form_sent', nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || {};
    function back() { try { return sessionStorage.getItem(KEY) === '1'; } catch (e) { return false; } }
    function toList() { try { sessionStorage.removeItem(KEY); } catch (e) {} location.replace('index.php?info=' + encodeURIComponent('The sale was recorded: it is in the list below.')); }
    if (nav.type === 'back_forward' && back()) { toList(); return; }
    try { sessionStorage.removeItem(KEY); } catch (e) {}
    window.addEventListener('pageshow', function (e) { if (e.persisted && back()) { toList(); } });
    var f = document.getElementById('saleForm');
    if (f) { f.addEventListener('submit', function () { try { sessionStorage.setItem(KEY, '1'); } catch (e) {} }); }
})();
</script>
<?php include '../../includes/footer.php'; ?>