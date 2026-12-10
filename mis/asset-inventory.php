<?php
// MIS Helpdesk - IT Asset Inventory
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

$userId = (int)$_SESSION['user_id'];
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

function h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }

// All authenticated accounts can view and manage the asset inventory.
$canManage = true;
$error = '';
$success = isset($_GET['saved']) ? 'Asset record saved successfully.' : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Security token expired. Refresh the page and try again.';
    } elseif (!$canManage) {
        http_response_code(403);
        exit('Only MIS Head/Admin can register assets.');
    } else {
        $data = [
            'asset_tag' => trim($_POST['asset_tag'] ?? ''),
            'category' => trim($_POST['category'] ?? ''),
            'brand' => trim($_POST['brand'] ?? ''),
            'model' => trim($_POST['model'] ?? ''),
            'serial_number' => trim($_POST['serial_number'] ?? ''),
            'processor' => trim($_POST['processor'] ?? ''),
            'ram' => trim($_POST['ram'] ?? ''),
            'storage' => trim($_POST['storage'] ?? ''),
            'operating_system' => trim($_POST['operating_system'] ?? ''),
            'hostname' => trim($_POST['hostname'] ?? ''),
            'department' => trim($_POST['department'] ?? ''),
            'assigned_to' => trim($_POST['assigned_to'] ?? ''),
            'location' => trim($_POST['location'] ?? ''),
            'purchase_date' => trim($_POST['purchase_date'] ?? ''),
            'status' => trim($_POST['status'] ?? 'In Stock'),
            'remarks' => trim($_POST['remarks'] ?? '')
        ];
        $categories = ['Desktop Computer','Laptop','Monitor','Printer','Network Device','UPS','Other'];
        $statuses = ['In Stock','Issued','For Repair','Under Maintenance','Retired','Disposed'];

        if (!in_array($data['category'], $categories, true) || !in_array($data['status'], $statuses, true)) {
            $error = 'Please select a valid category and status.';
        } elseif ($data['brand'] === '' || $data['model'] === '') {
            $error = 'Brand and model are required.';
        } else {
            try {
                $conn->beginTransaction();
                $insert = $conn->prepare("INSERT INTO assets
                    (asset_tag,category,brand,model,serial_number,processor,ram,storage,operating_system,
                     hostname,department,assigned_to,location,purchase_date,status,remarks,created_by)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $insert->execute([
                    $data['asset_tag'] !== '' ? $data['asset_tag'] : null,
                    $data['category'],$data['brand'],$data['model'],
                    $data['serial_number'] !== '' ? $data['serial_number'] : null,
                    $data['processor'] ?: null,$data['ram'] ?: null,$data['storage'] ?: null,
                    $data['operating_system'] ?: null,$data['hostname'] ?: null,
                    $data['department'] ?: null,$data['assigned_to'] ?: null,$data['location'] ?: null,
                    $data['purchase_date'] ?: null,$data['status'],$data['remarks'] ?: null,$userId
                ]);
                $newId = (int)$conn->lastInsertId();
                if ($data['asset_tag'] === '') {
                    $tag = 'AST-' . str_pad((string)$newId, 6, '0', STR_PAD_LEFT);
                    $tagUpdate = $conn->prepare("UPDATE assets SET asset_tag = ? WHERE asset_id = ?");
                    $tagUpdate->execute([$tag, $newId]);
                }
                $conn->commit();
                header('Location: asset-inventory.php?saved=1');
                exit;
            } catch (Throwable $e) {
                if ($conn->inTransaction()) $conn->rollBack();
                error_log('Asset inventory save error: ' . $e->getMessage());
                $error = 'Unable to save. Check that asset-inventory.sql was imported and the tag/serial number is not duplicated.';
            }
        }
    }
}

$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(asset_tag LIKE ? OR serial_number LIKE ? OR brand LIKE ? OR model LIKE ? OR hostname LIKE ? OR assigned_to LIKE ? OR department LIKE ?)';
    for ($i=0; $i<7; $i++) $params[] = '%' . $search . '%';
}
if ($statusFilter !== '') { $where[] = 'status = ?'; $params[] = $statusFilter; }
$sql = 'SELECT * FROM assets' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY asset_id DESC LIMIT 300';

try {
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $assets = $stmt->fetchAll();
    $summary = $conn->query("SELECT COUNT(*) total,
        SUM(status='In Stock') in_stock, SUM(status='Issued') issued,
        SUM(status IN ('For Repair','Under Maintenance')) maintenance FROM assets")->fetch() ?: [];
} catch (Throwable $e) {
    error_log('Asset inventory load error: ' . $e->getMessage());
    exit('Asset inventory table is not ready. Import asset-inventory.sql first.');
}

$layoutRole = 'user';
$currentPage = 'asset-inventory';
$roleLabel = 'ALL ACCOUNTS';
$portalLabel = 'MIS Helpdesk';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>IT Asset Inventory | MIS Helpdesk</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="../css/admin-dashboard.css">
<style>
.asset-content{padding:22px 20px 32px}.asset-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:20px}
.asset-heading h2{font-size:23px;font-weight:800;margin:0;color:var(--ink)}.asset-heading p{font-size:13px;color:var(--muted);margin:5px 0 0}
.asset-stat,.asset-panel{background:#fff;border:1px solid var(--line);border-radius:12px;box-shadow:0 3px 12px #1d355710}
.asset-stat{padding:16px}.asset-stat .number{font-size:25px;font-weight:800}.asset-stat .caption{font-size:12px;color:var(--muted);font-weight:700}
.asset-panel{overflow:hidden}.asset-panel-head{padding:16px 18px;border-bottom:1px solid var(--line);display:flex;justify-content:space-between;align-items:center;gap:12px}
.asset-panel-head h3{font-size:16px;font-weight:800;margin:0}.asset-panel .table{min-width:1050px}
.asset-panel thead th{font-size:10px;text-transform:uppercase;letter-spacing:.05em;color:#64748b;background:#f4f7fc;white-space:nowrap}
.asset-panel tbody td{font-size:12px;vertical-align:middle}.asset-content .form-control,.asset-content .form-select{font-size:13px;border-radius:8px;padding:9px 10px;border-color:#dce4ee}
.asset-label{font-size:12px;font-weight:700;color:#475569;margin-bottom:6px}.asset-section{font-size:12px;font-weight:800;color:#334155;text-transform:uppercase;letter-spacing:.06em;margin:8px 0 12px}
.status-pill{display:inline-block;border-radius:20px;padding:5px 9px;background:#eef2f7;color:#475569;font-size:10px;font-weight:800}
@media(max-width:700px){.asset-content{padding:14px 10px}.asset-heading{align-items:flex-start;flex-direction:column}}
</style>
</head>
<body>
<div class="app-shell">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="main-area">
<?php require __DIR__ . '/../includes/header.php'; ?>
<section class="asset-content">
<div class="asset-heading"><div><h2><i class="bi bi-pc-display-horizontal me-2 text-primary"></i>IT Asset Inventory</h2><p>Register and monitor company computers and IT equipment.</p></div>
<?php if ($canManage): ?><button class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#assetFormPanel"><i class="bi bi-plus-lg me-1"></i> Register New Asset</button><?php endif; ?></div>
<?php if ($success): ?><div class="alert alert-success"><?= h($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>
<div class="row g-3 mb-4">
<div class="col-6 col-xl-3"><div class="asset-stat"><div class="number"><?= (int)($summary['total'] ?? 0) ?></div><div class="caption">Total Assets</div></div></div>
<div class="col-6 col-xl-3"><div class="asset-stat"><div class="number"><?= (int)($summary['in_stock'] ?? 0) ?></div><div class="caption">In Stock</div></div></div>
<div class="col-6 col-xl-3"><div class="asset-stat"><div class="number"><?= (int)($summary['issued'] ?? 0) ?></div><div class="caption">Issued</div></div></div>
<div class="col-6 col-xl-3"><div class="asset-stat"><div class="number"><?= (int)($summary['maintenance'] ?? 0) ?></div><div class="caption">For Repair / Maintenance</div></div></div>
</div>
<?php if ($canManage): ?>
<section class="collapse show mb-4" id="assetFormPanel">
<div class="asset-panel"><div class="asset-panel-head"><div><h3><i class="bi bi-clipboard-plus me-2 text-primary"></i>Asset Registration Form</h3><small class="text-secondary">Asset tag is generated automatically when left blank.</small></div></div>
<form method="post" class="p-3 p-lg-4">
<input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
<div class="asset-section">1. Asset Identification</div><div class="row g-3">
<div class="col-md-4"><label class="asset-label">Asset Tag (optional)</label><input class="form-control" name="asset_tag" maxlength="50" placeholder="Auto-generate"></div>
<div class="col-md-4"><label class="asset-label">Category *</label><select class="form-select" name="category" required><option value="">Select category</option><?php foreach (['Desktop Computer','Laptop','Monitor','Printer','Network Device','UPS','Other'] as $v): ?><option><?= h($v) ?></option><?php endforeach; ?></select></div>
<div class="col-md-4"><label class="asset-label">Status *</label><select class="form-select" name="status" required><?php foreach (['In Stock','Issued','For Repair','Under Maintenance','Retired','Disposed'] as $v): ?><option <?= $v==='In Stock'?'selected':'' ?>><?= h($v) ?></option><?php endforeach; ?></select></div>
<div class="col-md-4"><label class="asset-label">Brand *</label><input class="form-control" name="brand" required placeholder="Dell, HP, Lenovo"></div>
<div class="col-md-4"><label class="asset-label">Model *</label><input class="form-control" name="model" required></div>
<div class="col-md-4"><label class="asset-label">Serial Number</label><input class="form-control" name="serial_number"></div></div>
<div class="asset-section mt-4">2. Technical Specifications</div><div class="row g-3">
<div class="col-md-4"><label class="asset-label">Processor</label><input class="form-control" name="processor" placeholder="Intel Core i5"></div>
<div class="col-md-4"><label class="asset-label">RAM</label><input class="form-control" name="ram" placeholder="16 GB"></div>
<div class="col-md-4"><label class="asset-label">Storage</label><input class="form-control" name="storage" placeholder="512 GB SSD"></div>
<div class="col-md-6"><label class="asset-label">Operating System</label><input class="form-control" name="operating_system" placeholder="Windows 11 Pro"></div>
<div class="col-md-6"><label class="asset-label">Computer Hostname</label><input class="form-control" name="hostname"></div></div>
<div class="asset-section mt-4">3. Assignment and Location</div><div class="row g-3">
<div class="col-md-4"><label class="asset-label">Department</label><input class="form-control" name="department"></div>
<div class="col-md-4"><label class="asset-label">Assigned Employee / Custodian</label><input class="form-control" name="assigned_to"></div>
<div class="col-md-4"><label class="asset-label">Office / Location</label><input class="form-control" name="location"></div>
<div class="col-md-4"><label class="asset-label">Purchase Date</label><input class="form-control" type="date" name="purchase_date"></div>
<div class="col-md-8"><label class="asset-label">Remarks</label><input class="form-control" name="remarks" maxlength="1000"></div></div>
<div class="d-flex justify-content-end gap-2 mt-4"><button type="reset" class="btn btn-light btn-sm">Clear Form</button><button class="btn btn-primary btn-sm"><i class="bi bi-save me-1"></i> Save Asset</button></div>
</form></div></section>
<?php endif; ?>
<section class="asset-panel"><div class="asset-panel-head"><div><h3><i class="bi bi-list-ul me-2 text-primary"></i>Registered Assets</h3><small class="text-secondary">Latest 300 records</small></div>
<form method="get" class="d-flex gap-2 flex-wrap"><input class="form-control form-control-sm" name="search" value="<?= h($search) ?>" placeholder="Search asset..." style="max-width:220px">
<select class="form-select form-select-sm" name="status" style="max-width:170px"><option value="">All statuses</option><?php foreach (['In Stock','Issued','For Repair','Under Maintenance','Retired','Disposed'] as $v): ?><option value="<?= h($v) ?>" <?= $statusFilter===$v?'selected':'' ?>><?= h($v) ?></option><?php endforeach; ?></select><button class="btn btn-outline-primary btn-sm">Filter</button></form></div>
<div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Asset Tag</th><th>Category</th><th>Brand / Model</th><th>Serial Number</th><th>Department</th><th>Assigned To</th><th>Location</th><th>Status</th></tr></thead><tbody>
<?php if (!$assets): ?><tr><td colspan="8" class="text-center text-secondary p-4">No asset records found.</td></tr><?php endif; ?>
<?php foreach ($assets as $a): ?><tr><td class="fw-bold"><?= h($a['asset_tag']) ?></td><td><?= h($a['category']) ?></td><td><?= h($a['brand'].' '.$a['model']) ?></td><td><?= h($a['serial_number'] ?: '—') ?></td><td><?= h($a['department'] ?: '—') ?></td><td><?= h($a['assigned_to'] ?: '—') ?></td><td><?= h($a['location'] ?: '—') ?></td><td><span class="status-pill"><?= h($a['status']) ?></span></td></tr><?php endforeach; ?>
</tbody></table></div></section>
</section></main></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
</body></html>
