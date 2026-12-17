<?php
// MIS Helpdesk - Shared Services Equipment Issuance
session_start();
date_default_timezone_set('Asia/Manila');

if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../DB_connection.php';
if (!isset($conn) || !($conn instanceof PDO)) {
    exit('DB_connection.php must provide a PDO connection named $conn.');
}
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$userId = (int) $_SESSION['user_id'];
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Load companies directly from the master companies table.
$companyStmt = $conn->query("SELECT comp_id, comp_name, comp_short_name FROM companies ORDER BY comp_short_name, comp_name");
$companies = $companyStmt->fetchAll();
$companyIds = array_map(static fn($company) => (int)$company['comp_id'], $companies);
$error = '';
$success = isset($_GET['saved']) ? 'Equipment issuance saved successfully.' : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Security token expired. Refresh the page and try again.';
    } else {
        $companyId = (int)($_POST['comp_id'] ?? 0);
        $refNo = trim($_POST['ref_no'] ?? '');
        $date = trim($_POST['issuance_date'] ?? '');
        $requester = trim($_POST['requester'] ?? '');
        $purpose = trim($_POST['purpose'] ?? '');
        $remarks = trim($_POST['remarks'] ?? '');
        $releasedBy = trim($_POST['released_by'] ?? '');
        $poNo = trim($_POST['po_no'] ?? '');
        $cashAmount = trim($_POST['cash_amount'] ?? '');
        $ciNo = trim($_POST['ci_no'] ?? '');
        $siNo = trim($_POST['si_no'] ?? '');
        $bank = trim($_POST['bank'] ?? '');
        $chequeNo = trim($_POST['cheque_no'] ?? '');

        if (!in_array($companyId, $companyIds, true) || $refNo === '') {
            $error = 'Please select a company and enter the reference number.';
        } else {
            $descriptions = $_POST['description'] ?? [];
            $suppliers = $_POST['supplier_seller'] ?? [];
            $units = $_POST['unit'] ?? [];
            $models = $_POST['model'] ?? [];
            $brands = $_POST['brand'] ?? [];
            $itemRemarks = $_POST['item_remarks'] ?? [];
            $serials = $_POST['serial_no'] ?? [];
            $prices = $_POST['unit_price'] ?? [];
            $quantities = $_POST['quantity'] ?? [];

            $items = [];
            $rowCount = max(count($descriptions), count($serials), count($suppliers), count($units), count($models), count($brands), count($itemRemarks), count($prices), count($quantities));
            for ($i = 0; $i < $rowCount; $i++) {
                $item = [
                    'description' => trim($descriptions[$i] ?? ''),
                    'supplier_seller' => trim($suppliers[$i] ?? ''),
                    'serial_no' => trim($serials[$i] ?? ''),
                    'unit' => trim($units[$i] ?? ''),
                    'model' => trim($models[$i] ?? ''),
                    'brand' => trim($brands[$i] ?? ''),
                    'item_remarks' => trim($itemRemarks[$i] ?? ''),
                    'quantity' => trim($quantities[$i] ?? '1'),
                    'unit_price' => trim($prices[$i] ?? '')
                ];
                $hasItemData = $item['description'] !== '' || $item['supplier_seller'] !== '' ||
                    $item['serial_no'] !== '' || $item['unit'] !== '' || $item['model'] !== '' ||
                    $item['brand'] !== '' || $item['item_remarks'] !== '' || $item['unit_price'] !== '';
                if ($hasItemData) {
                    $quantityValue = filter_var($item['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($quantityValue === false) {
                        $error = 'Quantity must be a whole number greater than zero for every equipment item.';
                        break;
                    }
                    $item['quantity'] = $quantityValue;
                    if ($item['unit_price'] !== '' && (!is_numeric($item['unit_price']) || (float)$item['unit_price'] < 0)) {
                        $error = 'Unit Price must be a valid amount equal to or greater than zero.';
                        break;
                    }
                    $items[] = $item;
                }
            }

            if ($error !== '') {
                // Keep the form from saving invalid item quantities or prices.
            } elseif (!$items) {
                $error = 'Please enter at least one equipment item.';
            } else {
                try {
                    $conn->beginTransaction();
                    $head = $conn->prepare("INSERT INTO shared_equipment_issuances
                        (comp_id, ref_no, issuance_date, requester, purpose, remarks, released_by,
                         po_no, cash_amount, ci_no, si_no, bank, cheque_no, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $head->execute([
                        $companyId, $refNo, $date !== '' ? $date : null,
                        $requester ?: null, $purpose ?: null, $remarks ?: null,
                        $releasedBy ?: null, $poNo ?: null,
                        $cashAmount !== '' ? $cashAmount : null,
                        $ciNo ?: null, $siNo ?: null, $bank ?: null, $chequeNo ?: null,
                        $userId
                    ]);
                    $issuanceId = (int)$conn->lastInsertId();

                    $line = $conn->prepare("INSERT INTO shared_equipment_issuance_items
                        (issuance_id, description, supplier_seller, serial_no, unit, model, brand, item_remarks, quantity, unit_price, item_order)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $tagUpdate = $conn->prepare("UPDATE shared_equipment_issuance_items SET tag_no = ? WHERE item_id = ?");
                    foreach ($items as $index => $item) {
                        $line->execute([
                            $issuanceId,
                            $item['description'] ?: null,
                            $item['supplier_seller'] ?: null,
                            $item['serial_no'] ?: null,
                            $item['unit'] ?: null,
                            $item['model'] ?: null,
                            $item['brand'] ?: null,
                            $item['item_remarks'] ?: null,
                            $item['quantity'],
                            $item['unit_price'] !== '' ? $item['unit_price'] : null,
                            $index + 1
                        ]);
                        $itemId = (int)$conn->lastInsertId();
                        $tagUpdate->execute(['TAG-' . str_pad((string)$itemId, 6, '0', STR_PAD_LEFT), $itemId]);
                    }
                    $conn->commit();
                    header('Location: shared-equipment-issuance.php?saved=1');
                    exit;
                } catch (Throwable $e) {
                    if ($conn->inTransaction()) $conn->rollBack();
                    error_log('Shared equipment issuance save error: ' . $e->getMessage());
                    $error = 'Unable to save. Check that shared-equipment-issuance.sql was imported and that this company/reference number is not duplicated.';
                }
            }
        }
    }
}

// Load the latest 300 records once. Search and company filtering happen live in the browser.
$sql = "SELECT h.*, c.comp_short_name, c.comp_name, COUNT(i.item_id) AS item_count,
        COALESCE(SUM(COALESCE(i.quantity,1) * COALESCE(i.unit_price,0)),0) AS total_value
        FROM shared_equipment_issuances h
        LEFT JOIN companies c ON c.comp_id = h.comp_id
        LEFT JOIN shared_equipment_issuance_items i ON i.issuance_id = h.issuance_id
        GROUP BY h.issuance_id ORDER BY h.issuance_date DESC, h.issuance_id DESC LIMIT 300";

try {
    $stmt = $conn->query($sql);
    $records = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Shared equipment issuance load error: ' . $e->getMessage());
    exit('Issuance tables are not ready. Import shared-equipment-issuance.sql first.');
}

// Load all item details for the displayed issuance records so each row can open a full detail modal.
$recordDetails = [];
if ($records) {
    $issuanceIds = array_map(static fn($record) => (int)$record['issuance_id'], $records);
    $placeholders = implode(',', array_fill(0, count($issuanceIds), '?'));
    $detailStmt = $conn->prepare("SELECT * FROM shared_equipment_issuance_items WHERE issuance_id IN ($placeholders) ORDER BY issuance_id, item_order, item_id");
    $detailStmt->execute($issuanceIds);
    foreach ($detailStmt->fetchAll() as $item) {
        $recordDetails[(int)$item['issuance_id']][] = $item;
    }
}

$layoutRole = 'user';
$currentPage = 'shared-equipment-issuance';
$portalLabel = 'MIS Helpdesk';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Equipment Issuance | MIS Helpdesk</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="../css/admin-dashboard.css">
<style>
.issuance-content{padding:22px 20px 32px}.page-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:20px}
.page-heading h2{font-size:23px;font-weight:800;margin:0}.page-heading p{font-size:13px;color:#64748b;margin:5px 0 0}
.panel{background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden}.panel-head{padding:15px 18px;border-bottom:1px solid #e2e8f0}
.field-label{font-size:12px;font-weight:700;color:#475569;margin-bottom:5px}.form-control,.form-select{font-size:13px}
.item-table{min-width:1900px}.item-table th{font-size:10px;text-transform:uppercase;white-space:nowrap;background:#f4f7fc}.item-table td{min-width:145px}
.item-table td:first-child{min-width:55px}.records-table{min-width:950px}.records-table th{font-size:10px;text-transform:uppercase;background:#f4f7fc}.issuance-record-row{cursor:pointer}.issuance-record-row:hover{background:#eef5ff!important}.issuance-record-row:focus{outline:2px solid #86b7fe;outline-offset:-2px}
@media(max-width:700px){.issuance-content{padding:14px 10px}.page-heading{align-items:flex-start;flex-direction:column}}
</style>
</head>
<body>
<div class="app-shell">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="main-area">
<?php require __DIR__ . '/../includes/header.php'; ?>
<section class="issuance-content">
<div class="page-heading">
 <div><h2><i class="bi bi-box-seam me-2 text-primary"></i>Shared Services – Equipment Issuance</h2><p>Centralized equipment issuance records for all nine companies.</p></div>
 <button class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#entryForm"><i class="bi bi-plus-lg me-1"></i> New Issuance</button>
</div>
<?php if ($success): ?><div class="alert alert-success"><?= h($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>

<section class="panel collapse show mb-4" id="entryForm">
 <div class="panel-head"><strong>Issuance Entry Form</strong><div class="small text-secondary">One reference number can contain multiple equipment items.</div></div>
 <form method="post" class="p-3">
 <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
 <div class="row g-3 mb-3">
  <div class="col-md-3"><label class="field-label">Company / Worksheet *</label><select class="form-select" name="comp_id" required><option value="">Select company</option><?php foreach($companies as $c): ?><option value="<?= (int)$c['comp_id'] ?>"><?= h($c['comp_short_name'] ?: $c['comp_name']) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-3"><label class="field-label">Ref. No. *</label><input class="form-control" name="ref_no" required maxlength="100" placeholder="e.g. 25-001"></div>
  <div class="col-md-3"><label class="field-label">Date of Issuance</label><input class="form-control" type="date" name="issuance_date"></div>
  <div class="col-md-3"><label class="field-label">Requester</label><input class="form-control" name="requester"></div>
  <div class="col-md-6"><label class="field-label">Purpose</label><textarea class="form-control" name="purpose" rows="2"></textarea></div>
  <div class="col-md-3"><label class="field-label">Remarks</label><textarea class="form-control" name="remarks" rows="2"></textarea></div>
  <div class="col-md-3"><label class="field-label">Released By</label><input class="form-control" name="released_by"></div>
 </div>

 <div class="border rounded p-3 mb-3 bg-light">
  <div class="fw-bold small mb-3">Payment / Reference Details</div>
  <div class="row g-3">
   <div class="col-md-2"><label class="field-label">P.O. No.</label><input class="form-control" name="po_no" maxlength="100"></div>
   <div class="col-md-2"><label class="field-label">Cash</label><input class="form-control" type="number" step="0.01" min="0" name="cash_amount"></div>
   <div class="col-md-2"><label class="field-label">CI No.</label><input class="form-control" name="ci_no" maxlength="100"></div>
   <div class="col-md-2"><label class="field-label">SI No.</label><input class="form-control" name="si_no" maxlength="100"></div>
   <div class="col-md-2"><label class="field-label">Bank</label><input class="form-control" name="bank" maxlength="150"></div>
   <div class="col-md-2"><label class="field-label">Cheque No.</label><input class="form-control" name="cheque_no" maxlength="100"></div>
  </div>
 </div>

 <div class="d-flex justify-content-between align-items-center mb-2"><strong class="small">Equipment Items</strong><button type="button" class="btn btn-outline-primary btn-sm" id="addItem"><i class="bi bi-plus"></i> Add Item</button></div>
 <div class="table-responsive border rounded">
 <table class="table table-sm align-middle item-table mb-0">
 <thead><tr><th>#</th><th>Tag ID (Auto)</th><th>Description</th><th>Brand</th><th>Model</th><th>Supplier / Seller</th><th>Serial No.</th><th>Unit</th><th>Qty</th><th>Unit Price</th><th>Amount</th><th>Remarks</th><th></th></tr></thead>
 <tbody id="itemRows">
 <tr>
  <td class="row-number">1</td>
  <td><span class="badge text-bg-light">Generated on save</span></td>
  <td><textarea class="form-control form-control-sm" name="description[]" rows="2"></textarea></td>
  <td><input class="form-control form-control-sm" name="brand[]"></td>
  <td><input class="form-control form-control-sm" name="model[]"></td>
  <td><input class="form-control form-control-sm" name="supplier_seller[]"></td>
  <td><input class="form-control form-control-sm" name="serial_no[]"></td>
  <td><input class="form-control form-control-sm" name="unit[]" placeholder="PC / Set"></td>
  <td><input class="form-control form-control-sm quantity-input" type="number" min="1" step="1" name="quantity[]" value="1"></td>
  <td><input class="form-control form-control-sm unit-price-input" type="number" step="0.01" min="0" name="unit_price[]" placeholder="0.00"></td>
  <td class="text-end fw-semibold item-amount">0.00</td>
  <td><textarea class="form-control form-control-sm" name="item_remarks[]" rows="2"></textarea></td>
  <td><button type="button" class="btn btn-outline-danger btn-sm remove-row" title="Remove item"><i class="bi bi-trash"></i></button></td>
 </tr>
 </tbody></table></div>
 <div class="d-flex justify-content-end align-items-center gap-3 mt-3"><div class="text-end"><div class="small text-secondary">Grand Total</div><div class="fs-5 fw-bold text-primary" id="grandTotal">₱0.00</div></div></div>
 <div class="d-flex justify-content-end gap-2 mt-3"><button type="reset" class="btn btn-light btn-sm">Clear</button><button class="btn btn-primary btn-sm"><i class="bi bi-save me-1"></i> Save Issuance</button></div>
 </form>
</section>

<section class="panel">
 <div class="panel-head d-flex justify-content-between align-items-center flex-wrap gap-2"><div><strong>Issuance Records</strong><div class="small text-secondary">Latest 300 transactions</div></div>
 <div class="d-flex gap-2 flex-wrap"><input type="search" id="recordSearch" class="form-control form-control-sm" placeholder="Search records as you type..." autocomplete="off" style="width:250px"><select id="companyFilter" class="form-select form-select-sm" style="width:180px"><option value="0">All companies</option><?php foreach($companies as $c): ?><option value="<?= (int)$c['comp_id'] ?>"><?= h($c['comp_short_name'] ?: $c['comp_name']) ?></option><?php endforeach; ?></select><button type="button" id="clearRecordFilters" class="btn btn-outline-secondary btn-sm">Clear</button></div></div>
 <div class="table-responsive"><table class="table table-hover records-table mb-0"><thead><tr><th>Company</th><th>Ref. No.</th><th>Issuance Date</th><th>Requester</th><th>Purpose</th><th>Items</th><th>Total Amount</th><th>Released By</th></tr></thead><tbody id="issuanceRecordsBody">
 <?php if (!$records): ?><tr class="no-records-row"><td colspan="8" class="text-center text-secondary p-4">No issuance records found.</td></tr><?php endif; ?>
 <?php foreach($records as $r):
  $recordPayload = [
   'company' => $r['comp_short_name'] ?: ($r['comp_name'] ?: 'Legacy record'),
   'ref_no' => $r['ref_no'], 'issuance_date' => $r['issuance_date'],
   'requester' => $r['requester'], 'purpose' => $r['purpose'],
   'remarks' => $r['remarks'], 'released_by' => $r['released_by'],
   'po_no' => $r['po_no'] ?? '', 'cash_amount' => $r['cash_amount'] ?? '',
   'ci_no' => $r['ci_no'] ?? '', 'si_no' => $r['si_no'] ?? '',
   'bank' => $r['bank'] ?? '', 'cheque_no' => $r['cheque_no'] ?? '',
   'items' => array_map(static function($item) {
    return [
     'tag_no' => $item['tag_no'] ?? '', 'description' => $item['description'] ?? '',
     'brand' => $item['brand'] ?? '', 'model' => $item['model'] ?? '',
     'supplier_seller' => $item['supplier_seller'] ?? '', 'serial_no' => $item['serial_no'] ?? '',
     'unit' => $item['unit'] ?? '', 'quantity' => $item['quantity'] ?? 1, 'unit_price' => $item['unit_price'] ?? '',
     'item_remarks' => $item['item_remarks'] ?? ''
    ];
   }, $recordDetails[(int)$r['issuance_id']] ?? [])
  ];
  $recordJson = json_encode($recordPayload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
 ?>
 <tr class="issuance-record-row" role="button" tabindex="0" data-company-id="<?= (int)$r['comp_id'] ?>" data-record="<?= h($recordJson) ?>" aria-label="View issuance <?= h($r['ref_no']) ?>">
  <td><span class="badge text-bg-light"><?= h($r['comp_short_name'] ?: ($r['comp_name'] ?: 'Legacy record')) ?></span></td>
  <td class="fw-bold text-primary"><?= h($r['ref_no']) ?> <i class="bi bi-box-arrow-up-right small ms-1"></i></td>
  <td><?= h($r['issuance_date']) ?></td><td><?= h($r['requester']) ?></td><td><?= h($r['purpose']) ?></td>
  <td><?= (int)$r['item_count'] ?></td><td><?= number_format((float)$r['total_value'],2) ?></td><td><?= h($r['released_by']) ?></td>
 </tr>
 <?php endforeach; ?>
 </tbody></table></div>
</section>

<div class="modal fade" id="recordModal" tabindex="-1" aria-labelledby="recordModalTitle" aria-hidden="true">
 <div class="modal-dialog modal-xl modal-dialog-scrollable">
  <div class="modal-content">
   <div class="modal-header">
    <div><h5 class="modal-title fw-bold" id="recordModalTitle">Issuance Details</h5><div class="small text-secondary" id="detailCompany"></div></div>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
   </div>
   <div class="modal-body">
    <h6 class="fw-bold">Issuance Information</h6>
    <div class="row g-3 mb-4" id="issuanceInfo"></div>
    <h6 class="fw-bold">Payment / Reference Details</h6>
    <div class="row g-3 mb-4" id="paymentInfo"></div>
    <div class="d-flex justify-content-between align-items-center mb-2"><h6 class="fw-bold mb-0">Equipment Items</h6><span class="badge text-bg-light" id="detailItemCount"></span></div>
    <div class="table-responsive border rounded">
     <table class="table table-sm table-striped align-middle mb-0">
      <thead class="table-light"><tr><th>Tag ID</th><th>Description</th><th>Brand</th><th>Model</th><th>Supplier / Seller</th><th>Serial No.</th><th>Unit</th><th class="text-end">Qty</th><th class="text-end">Unit Price</th><th class="text-end">Amount</th><th>Remarks</th></tr></thead>
      <tbody id="detailItems"></tbody>
     </table>
    </div>
   </div>
   <div class="modal-footer"><button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button></div>
  </div>
 </div>
</div>
</section>
</main></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>

(() => {
 const modal = document.getElementById('recordModal');
 const title = document.getElementById('recordModalTitle');
 const company = document.getElementById('detailCompany');
 const issuanceInfo = document.getElementById('issuanceInfo');
 const paymentInfo = document.getElementById('paymentInfo');
 const itemsBody = document.getElementById('detailItems');
 const itemCount = document.getElementById('detailItemCount');
 const escapeText = value => value === null || value === undefined || value === '' ? '—' : String(value);
 function addInfo(container, label, value, extraClass = 'col-md-3') {
  const col = document.createElement('div'); col.className = extraClass;
  const small = document.createElement('div'); small.className = 'small text-secondary'; small.textContent = label;
  const valueEl = document.createElement('div'); valueEl.className = 'fw-semibold'; valueEl.textContent = escapeText(value);
  col.append(small, valueEl); container.appendChild(col);
 }
 function showRecord(row) {
  let data;
  try { data = JSON.parse(row.dataset.record); } catch (error) { return; }
  title.textContent = 'Issuance Details — ' + escapeText(data.ref_no);
  company.textContent = data.company || '';
  issuanceInfo.replaceChildren(); paymentInfo.replaceChildren(); itemsBody.replaceChildren();
  addInfo(issuanceInfo, 'Reference No.', data.ref_no);
  addInfo(issuanceInfo, 'Date of Issuance', data.issuance_date);
  addInfo(issuanceInfo, 'Requester', data.requester);
  addInfo(issuanceInfo, 'Released By', data.released_by);
  addInfo(issuanceInfo, 'Purpose', data.purpose, 'col-md-6');
  addInfo(issuanceInfo, 'Issuance Remarks', data.remarks, 'col-md-6');
  addInfo(paymentInfo, 'P.O. No.', data.po_no);
  addInfo(paymentInfo, 'Cash', data.cash_amount);
  addInfo(paymentInfo, 'CI No.', data.ci_no);
  addInfo(paymentInfo, 'SI No.', data.si_no);
  addInfo(paymentInfo, 'Bank', data.bank);
  addInfo(paymentInfo, 'Cheque No.', data.cheque_no);
  const items = Array.isArray(data.items) ? data.items : [];
  itemCount.textContent = items.length + (items.length === 1 ? ' item' : ' items');
  if (!items.length) {
   const tr = document.createElement('tr'); const td = document.createElement('td');
   td.colSpan = 11; td.className = 'text-center text-secondary p-3'; td.textContent = 'No equipment item details found.';
   tr.appendChild(td); itemsBody.appendChild(tr);
  }
  items.forEach(item => {
   const tr = document.createElement('tr');
   const quantity = Math.max(1, parseInt(item.quantity || 1, 10));
   const unitPrice = Number(item.unit_price || 0);
   const amount = quantity * unitPrice;
   [item.tag_no, item.description, item.brand, item.model, item.supplier_seller, item.serial_no, item.unit,
    quantity.toLocaleString(), unitPrice.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}),
    amount.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}), item.item_remarks]
    .forEach((value, index) => { const td = document.createElement('td'); td.textContent = escapeText(value); if(index >= 7 && index <= 9) td.className = 'text-end'; tr.appendChild(td); });
   itemsBody.appendChild(tr);
  });
  const recordTotal = items.reduce((sum, item) => sum + (Math.max(1, parseInt(item.quantity || 1, 10)) * Number(item.unit_price || 0)), 0);
  const totalRow = document.createElement('tr');
  const totalLabel = document.createElement('td'); totalLabel.colSpan = 9; totalLabel.className = 'text-end fw-bold'; totalLabel.textContent = 'Grand Total';
  const totalValue = document.createElement('td'); totalValue.colSpan = 2; totalValue.className = 'text-end fw-bold'; totalValue.textContent = recordTotal.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
  totalRow.append(totalLabel, totalValue); itemsBody.appendChild(totalRow);
  bootstrap.Modal.getOrCreateInstance(modal).show();
 }
 document.querySelectorAll('.issuance-record-row').forEach(row => {
  row.addEventListener('click', () => showRecord(row));
  row.addEventListener('keydown', event => { if(event.key === 'Enter' || event.key === ' ') { event.preventDefault(); showRecord(row); } });
 });
})();
(() => {
 const searchInput = document.getElementById('recordSearch');
 const companySelect = document.getElementById('companyFilter');
 const clearButton = document.getElementById('clearRecordFilters');
 const tableBody = document.getElementById('issuanceRecordsBody');
 const rows = [...tableBody.querySelectorAll('.issuance-record-row')];
 const noResults = document.createElement('tr');
 noResults.innerHTML = '<td colspan="8" class="text-center text-secondary p-4">No matching issuance records found.</td>';
 noResults.hidden = true;
 tableBody.appendChild(noResults);
 function filterRecords() {
  const term = searchInput.value.trim().toLocaleLowerCase();
  const selectedCompany = companySelect.value;
  let visible = 0;
  rows.forEach(row => {
   let searchable = row.innerText.toLocaleLowerCase();
   try { searchable += ' ' + JSON.stringify(JSON.parse(row.dataset.record)).toLocaleLowerCase(); } catch (e) {}
   const matchesText = term === '' || searchable.includes(term);
   const matchesCompany = selectedCompany === '0' || row.dataset.companyId === selectedCompany;
   const show = matchesText && matchesCompany;
   row.hidden = !show;
   if (show) visible++;
  });
  noResults.hidden = visible !== 0;
 }
 searchInput.addEventListener('input', filterRecords);
 companySelect.addEventListener('change', filterRecords);
 clearButton.addEventListener('click', () => {
  searchInput.value = '';
  companySelect.value = '0';
  filterRecords();
  searchInput.focus();
 });
})();
(() => {
 const body = document.getElementById('itemRows');
 const add = document.getElementById('addItem');
 const grandTotal = document.getElementById('grandTotal');
 const money = value => Number(value || 0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
 function recalculate(){
  let total = 0;
  body.querySelectorAll('tr').forEach(row => {
   const qty = Math.max(0, Number(row.querySelector('.quantity-input')?.value || 0));
   const price = Math.max(0, Number(row.querySelector('.unit-price-input')?.value || 0));
   const amount = qty * price; total += amount;
   row.querySelector('.item-amount').textContent = money(amount);
  });
  grandTotal.textContent = '₱' + money(total);
 }
 function renumber(){ [...body.querySelectorAll('tr')].forEach((tr,i)=>tr.querySelector('.row-number').textContent=i+1); recalculate(); }
 add.addEventListener('click', () => {
  const row = body.querySelector('tr').cloneNode(true);
  row.querySelectorAll('input,textarea').forEach(el=>el.value='');
  row.querySelector('.quantity-input').value = '1';
  body.appendChild(row); renumber();
 });
 body.addEventListener('click', e => {
  const btn=e.target.closest('.remove-row');
  if(!btn) return;
  if(body.querySelectorAll('tr').length===1){
   body.querySelectorAll('input,textarea').forEach(el=>el.value='');
   body.querySelector('.quantity-input').value = '1';
  } else { btn.closest('tr').remove(); }
  renumber();
 });
 body.addEventListener('input', e => { if(e.target.matches('.quantity-input, .unit-price-input')) recalculate(); });
 recalculate();
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
</body></html>
