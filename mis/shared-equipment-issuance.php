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

$companies = ['BC', 'CSP', 'ECAB', 'DALAN', 'MOC', 'HCGS', 'MINCORN', 'MTC', 'PRB'];
$error = '';
$success = isset($_GET['saved']) ? 'Equipment issuance saved successfully.' : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Security token expired. Refresh the page and try again.';
    } else {
        $company = strtoupper(trim($_POST['company_code'] ?? ''));
        $refNo = trim($_POST['ref_no'] ?? '');
        $date = trim($_POST['issuance_date'] ?? '');
        $requester = trim($_POST['requester'] ?? '');
        $purpose = trim($_POST['purpose'] ?? '');
        $remarks = trim($_POST['remarks'] ?? '');
        $releasedBy = trim($_POST['released_by'] ?? '');

        if (!in_array($company, $companies, true) || $refNo === '') {
            $error = 'Please select a company and enter the reference number.';
        } else {
            $tags = $_POST['tag_no'] ?? [];
            $descriptions = $_POST['description'] ?? [];
            $suppliers = $_POST['supplier_seller'] ?? [];
            $serials = $_POST['serial_no'] ?? [];
            $prices = $_POST['unit_price'] ?? [];
            $pos = $_POST['po_no'] ?? [];
            $cash = $_POST['cash_amount'] ?? [];
            $cis = $_POST['ci_no'] ?? [];
            $sis = $_POST['si_no'] ?? [];
            $banks = $_POST['bank'] ?? [];
            $cheques = $_POST['cheque_no'] ?? [];

            $items = [];
            $rowCount = max(count($descriptions), count($tags), count($serials));
            for ($i = 0; $i < $rowCount; $i++) {
                $item = [
                    'tag_no' => trim($tags[$i] ?? ''),
                    'description' => trim($descriptions[$i] ?? ''),
                    'supplier_seller' => trim($suppliers[$i] ?? ''),
                    'serial_no' => trim($serials[$i] ?? ''),
                    'unit_price' => trim($prices[$i] ?? ''),
                    'po_no' => trim($pos[$i] ?? ''),
                    'cash_amount' => trim($cash[$i] ?? ''),
                    'ci_no' => trim($cis[$i] ?? ''),
                    'si_no' => trim($sis[$i] ?? ''),
                    'bank' => trim($banks[$i] ?? ''),
                    'cheque_no' => trim($cheques[$i] ?? '')
                ];
                if (implode('', $item) !== '') {
                    $items[] = $item;
                }
            }

            if (!$items) {
                $error = 'Please enter at least one equipment item.';
            } else {
                try {
                    $conn->beginTransaction();
                    $head = $conn->prepare("INSERT INTO shared_equipment_issuances
                        (company_code, ref_no, issuance_date, requester, purpose, remarks, released_by, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $head->execute([
                        $company, $refNo, $date !== '' ? $date : null,
                        $requester ?: null, $purpose ?: null, $remarks ?: null,
                        $releasedBy ?: null, $userId
                    ]);
                    $issuanceId = (int)$conn->lastInsertId();

                    $line = $conn->prepare("INSERT INTO shared_equipment_issuance_items
                        (issuance_id, tag_no, description, supplier_seller, serial_no, unit_price,
                         po_no, cash_amount, ci_no, si_no, bank, cheque_no, item_order)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    foreach ($items as $index => $item) {
                        $line->execute([
                            $issuanceId,
                            $item['tag_no'] ?: null,
                            $item['description'] ?: null,
                            $item['supplier_seller'] ?: null,
                            $item['serial_no'] ?: null,
                            $item['unit_price'] !== '' ? $item['unit_price'] : null,
                            $item['po_no'] ?: null,
                            $item['cash_amount'] !== '' ? $item['cash_amount'] : null,
                            $item['ci_no'] ?: null,
                            $item['si_no'] ?: null,
                            $item['bank'] ?: null,
                            $item['cheque_no'] ?: null,
                            $index + 1
                        ]);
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

$search = trim($_GET['search'] ?? '');
$companyFilter = strtoupper(trim($_GET['company'] ?? ''));
$sql = "SELECT h.*, COUNT(i.item_id) AS item_count,
        COALESCE(SUM(i.unit_price),0) AS total_value
        FROM shared_equipment_issuances h
        LEFT JOIN shared_equipment_issuance_items i ON i.issuance_id = h.issuance_id";
$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = "(h.ref_no LIKE ? OR h.requester LIKE ? OR h.purpose LIKE ? OR i.tag_no LIKE ? OR i.description LIKE ? OR i.serial_no LIKE ?)";
    for ($n = 0; $n < 6; $n++) $params[] = '%' . $search . '%';
}
if ($companyFilter !== '' && in_array($companyFilter, $companies, true)) {
    $conditions[] = "h.company_code = ?";
    $params[] = $companyFilter;
}
if ($conditions) $sql .= ' WHERE ' . implode(' AND ', $conditions);
$sql .= " GROUP BY h.issuance_id ORDER BY h.issuance_date DESC, h.issuance_id DESC LIMIT 300";

try {
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $records = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Shared equipment issuance load error: ' . $e->getMessage());
    exit('Issuance tables are not ready. Import shared-equipment-issuance.sql first.');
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
.item-table{min-width:1500px}.item-table th{font-size:10px;text-transform:uppercase;white-space:nowrap;background:#f4f7fc}.item-table td{min-width:145px}
.item-table td:first-child{min-width:55px}.records-table{min-width:950px}.records-table th{font-size:10px;text-transform:uppercase;background:#f4f7fc}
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
  <div class="col-md-3"><label class="field-label">Company / Worksheet *</label><select class="form-select" name="company_code" required><option value="">Select company</option><?php foreach($companies as $c): ?><option value="<?= h($c) ?>"><?= h($c) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-3"><label class="field-label">Ref. No. *</label><input class="form-control" name="ref_no" required maxlength="100" placeholder="e.g. 25-001"></div>
  <div class="col-md-3"><label class="field-label">Date of Issuance</label><input class="form-control" type="date" name="issuance_date"></div>
  <div class="col-md-3"><label class="field-label">Requester</label><input class="form-control" name="requester"></div>
  <div class="col-md-6"><label class="field-label">Purpose</label><textarea class="form-control" name="purpose" rows="2"></textarea></div>
  <div class="col-md-3"><label class="field-label">Remarks</label><textarea class="form-control" name="remarks" rows="2"></textarea></div>
  <div class="col-md-3"><label class="field-label">Released By</label><input class="form-control" name="released_by"></div>
 </div>
 <div class="d-flex justify-content-between align-items-center mb-2"><strong class="small">Equipment Items</strong><button type="button" class="btn btn-outline-primary btn-sm" id="addItem"><i class="bi bi-plus"></i> Add Item</button></div>
 <div class="table-responsive border rounded">
 <table class="table table-sm align-middle item-table mb-0">
 <thead><tr><th>#</th><th>Tag No.</th><th>Description</th><th>Supplier / Seller</th><th>Serial No.</th><th>Unit Price</th><th>P.O. No.</th><th>Cash</th><th>CI No.</th><th>SI No.</th><th>Bank</th><th>Cheque No.</th><th></th></tr></thead>
 <tbody id="itemRows">
 <tr>
  <td class="row-number">1</td>
  <td><input class="form-control form-control-sm" name="tag_no[]"></td>
  <td><textarea class="form-control form-control-sm" name="description[]" rows="2"></textarea></td>
  <td><input class="form-control form-control-sm" name="supplier_seller[]"></td>
  <td><input class="form-control form-control-sm" name="serial_no[]"></td>
  <td><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="unit_price[]"></td>
  <td><input class="form-control form-control-sm" name="po_no[]"></td>
  <td><input class="form-control form-control-sm" type="number" step="0.01" min="0" name="cash_amount[]"></td>
  <td><input class="form-control form-control-sm" name="ci_no[]"></td>
  <td><input class="form-control form-control-sm" name="si_no[]"></td>
  <td><input class="form-control form-control-sm" name="bank[]"></td>
  <td><input class="form-control form-control-sm" name="cheque_no[]"></td>
  <td><button type="button" class="btn btn-outline-danger btn-sm remove-row" title="Remove item"><i class="bi bi-trash"></i></button></td>
 </tr>
 </tbody></table></div>
 <div class="d-flex justify-content-end gap-2 mt-3"><button type="reset" class="btn btn-light btn-sm">Clear</button><button class="btn btn-primary btn-sm"><i class="bi bi-save me-1"></i> Save Issuance</button></div>
 </form>
</section>

<section class="panel">
 <div class="panel-head d-flex justify-content-between align-items-center flex-wrap gap-2"><div><strong>Issuance Records</strong><div class="small text-secondary">Latest 300 transactions</div></div>
 <form method="get" class="d-flex gap-2 flex-wrap"><input class="form-control form-control-sm" name="search" value="<?= h($search) ?>" placeholder="Search reference, tag, serial..." style="width:230px"><select class="form-select form-select-sm" name="company" style="width:145px"><option value="">All companies</option><?php foreach($companies as $c): ?><option value="<?= h($c) ?>" <?= $companyFilter===$c?'selected':'' ?>><?= h($c) ?></option><?php endforeach; ?></select><button class="btn btn-outline-primary btn-sm">Search</button></form></div>
 <div class="table-responsive"><table class="table table-hover records-table mb-0"><thead><tr><th>Company</th><th>Ref. No.</th><th>Issuance Date</th><th>Requester</th><th>Purpose</th><th>Items</th><th>Total Unit Price</th><th>Released By</th></tr></thead><tbody>
 <?php if (!$records): ?><tr><td colspan="8" class="text-center text-secondary p-4">No issuance records found.</td></tr><?php endif; ?>
 <?php foreach($records as $r): ?><tr><td><span class="badge text-bg-light"><?= h($r['company_code']) ?></span></td><td class="fw-bold"><?= h($r['ref_no']) ?></td><td><?= h($r['issuance_date']) ?></td><td><?= h($r['requester']) ?></td><td><?= h($r['purpose']) ?></td><td><?= (int)$r['item_count'] ?></td><td><?= number_format((float)$r['total_value'],2) ?></td><td><?= h($r['released_by']) ?></td></tr><?php endforeach; ?>
 </tbody></table></div>
</section>
</section>
</main></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(() => {
 const body = document.getElementById('itemRows');
 const add = document.getElementById('addItem');
 function renumber(){ [...body.querySelectorAll('tr')].forEach((tr,i)=>tr.querySelector('.row-number').textContent=i+1); }
 add.addEventListener('click', () => {
  const row = body.querySelector('tr').cloneNode(true);
  row.querySelectorAll('input,textarea').forEach(el=>el.value='');
  body.appendChild(row); renumber();
 });
 body.addEventListener('click', e => {
  const btn=e.target.closest('.remove-row');
  if(!btn) return;
  if(body.querySelectorAll('tr').length===1){
   body.querySelectorAll('input,textarea').forEach(el=>el.value='');
  } else { btn.closest('tr').remove(); }
  renumber();
 });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
</body></html>
