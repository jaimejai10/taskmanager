<?php
// Monthly MIS Service Request Report
// Save in the same MIS folder as user-dashboard.php.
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

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function getColumns(PDO $db, string $table): array {
    return array_column($db->query("SHOW COLUMNS FROM `$table`")->fetchAll(), 'Field');
}
function findColumn(array $columns, array $candidates): ?string {
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $columns, true)) return $candidate;
    }
    return null;
}

try {
    $taskCols = getColumns($conn, 'tasks');
    $userCols = getColumns($conn, 'users');
    $companyCols = getColumns($conn, 'companies');

    $dateCol = findColumn($taskCols, ['created_at', 'date_requested', 'request_date']);
    $reportCol = findColumn($taskCols, ['report_id', 'service_report_no']);
    $titleCol = findColumn($taskCols, ['title', 'task_title']);
    $categoryCol = findColumn($taskCols, ['category']);
    $requesterCol = findColumn($taskCols, ['requested_by']);
    $statusCol = findColumn($taskCols, ['status']);
    $companyFk = findColumn($taskCols, ['company_id', 'comp_id']);
    $companyPk = findColumn($companyCols, ['comp_id', 'company_id', 'id']);
    $companyNameCol = findColumn($companyCols, ['comp_name', 'company_name', 'name']);
    $assignedFk = findColumn($taskCols, ['assigned_to_id', 'assigned_id']);
    $userPk = findColumn($userCols, ['user_id', 'id']);
    $userNameCol = findColumn($userCols, ['fullname', 'full_name', 'name', 'username']);

    foreach (['task_id', 'status'] as $required) {
        if (!in_array($required, $taskCols, true)) throw new RuntimeException("tasks.$required column is required.");
    }
    if (!$dateCol) throw new RuntimeException('No request date column found. Expected created_at, date_requested, or request_date.');
    if (!$companyFk || !$companyPk || !$companyNameCol) throw new RuntimeException('Cannot detect the company relationship. Check tasks.company_id/comp_id and companies.comp_id/company name.');
    if (!$assignedFk || !$userPk || !$userNameCol) throw new RuntimeException('Cannot detect the assigned technician relationship.');

    $roleCol = findColumn($userCols, ['role']);
    if ($roleCol) {
        $roleStmt = $conn->prepare("SELECT `$roleCol` FROM users WHERE `$userPk` = ?");
        $roleStmt->execute([(int)$_SESSION['user_id']]);
        $role = strtolower((string)$roleStmt->fetchColumn());
        if (!$role) throw new RuntimeException('Logged-in user was not found.');
        if (!in_array($role, ['misuser', 'mishead', 'admin', 'administrator'], true)) {
            http_response_code(403);
            exit('Access denied.');
        }
    }

    $month = (int)($_GET['month'] ?? date('n'));
    $year = (int)($_GET['year'] ?? date('Y'));
    if ($month < 1 || $month > 12) $month = (int)date('n');
    if ($year < 2000 || $year > 2100) $year = (int)date('Y');
    $selectedCompany = trim((string)($_GET['company'] ?? ''));
    $startDate = sprintf('%04d-%02d-01', $year, $month);
    $endDate = date('Y-m-d', strtotime($startDate . ' +1 month'));

    $companies = $conn->query("SELECT `$companyPk` AS company_id, `$companyNameCol` AS company_name FROM companies ORDER BY `$companyNameCol`")->fetchAll();
    $join = " FROM tasks t
        LEFT JOIN companies c ON c.`$companyPk` = t.`$companyFk`
        LEFT JOIN users u ON u.`$userPk` = t.`$assignedFk`";
    $select = "SELECT t.task_id, t.`$statusCol` AS task_status,
        c.`$companyNameCol` AS company_name,
        u.`$userNameCol` AS assigned_name";
    $select .= $reportCol ? ", t.`$reportCol` AS report_no" : ', t.task_id AS report_no';
    $select .= $titleCol ? ", t.`$titleCol` AS request_title" : ", '' AS request_title";
    $select .= $categoryCol ? ", t.`$categoryCol` AS category" : ", '' AS category";
    $select .= $requesterCol ? ", t.`$requesterCol` AS requested_by" : ", '' AS requested_by";
    $select .= ", t.`$dateCol` AS requested_date";

    $where = ["t.`$dateCol` >= ?", "t.`$dateCol` < ?"];
    $params = [$startDate, $endDate];
    if ($selectedCompany !== '') {
        $where[] = "c.`$companyPk` = ?";
        $params[] = $selectedCompany;
    }
    $whereSql = ' WHERE ' . implode(' AND ', $where);

    $countSql = "SELECT COUNT(*)" . $join . $whereSql;
    $countStmt = $conn->prepare($countSql);
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $summarySql = "SELECT
        SUM(CASE WHEN LOWER(TRIM(t.`$statusCol`)) IN ('complete','completed') THEN 1 ELSE 0 END) AS completed,
        SUM(CASE WHEN LOWER(TRIM(t.`$statusCol`)) = 'pending' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN LOWER(TRIM(t.`$statusCol`)) IN ('in progress','in_progress') THEN 1 ELSE 0 END) AS in_progress,
        SUM(CASE WHEN LOWER(TRIM(t.`$statusCol`)) = 'on hold' THEN 1 ELSE 0 END) AS on_hold
        " . $join . $whereSql;
    $summaryStmt = $conn->prepare($summarySql);
    $summaryStmt->execute($params);
    $summary = $summaryStmt->fetch() ?: [];

    $dataStmt = $conn->prepare($select . $join . $whereSql . " ORDER BY t.`$dateCol` ASC, t.task_id ASC");
    $dataStmt->execute($params);
    $rows = $dataStmt->fetchAll();


} catch (Throwable $e) {
    error_log('MIS monthly report: ' . $e->getMessage());
    http_response_code(500);
    exit('Report setup error: ' . h($e->getMessage()));
}

$monthName = date('F Y', strtotime($startDate));
$completedCount = (int)($summary['completed'] ?? 0);
$pendingActiveCount = (int)($summary['pending'] ?? 0) + (int)($summary['in_progress'] ?? 0) + (int)($summary['on_hold'] ?? 0);
$periodStartLabel = date('d', strtotime($startDate));
$periodEndLabel = date('t', strtotime($startDate));
$companyLabel = 'All Companies';
foreach ($companies as $company) {
    if ((string)$company['company_id'] === $selectedCompany) {
        $companyLabel = $company['company_name'];
        break;
    }
}

if (($_GET['export'] ?? '') === 'excel') {
    $filename = 'MIS_Monthly_Report_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $companyLabel) . '_' . $year . '_' . sprintf('%02d', $month) . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [$companyLabel === 'All Companies' ? 'ALL COMPANIES' : strtoupper($companyLabel)]);
    fputcsv($out, ['MONTHLY MIS SERVICE REQUEST REPORT | ' . strtoupper($monthName)]);
    fputcsv($out, []);
    fputcsv($out, ['TOTAL REQUESTS', $total, 'COMPLETED', $completedCount, 'PENDING / ACTIVE', $pendingActiveCount]);
    fputcsv($out, []);
    fputcsv($out, ['Date Requested', 'Service Report No.', 'Request / Issue', 'Category', 'Requested By', 'Status', 'Assigned To']);
    foreach ($rows as $row) {
        $dateValue = $row['requested_date'] ? date('Y-m-d', strtotime($row['requested_date'])) : '';
        fputcsv($out, [$dateValue, $row['report_no'] ?: $row['task_id'], $row['request_title'], $row['category'], $row['requested_by'], $row['task_status'], $row['assigned_name']]);
    }
    fputcsv($out, []);
    fputcsv($out, ['Prepared by: MIS Department | Report period: ' . $periodStartLabel . '–' . $periodEndLabel . ' ' . $monthName]);
    fclose($out);
    exit;
}
$query = $_GET;
$query['export'] = 'excel';
$excelUrl = '?' . http_build_query($query);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Monthly MIS Service Request Report | MIS Helpdesk</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="../css/admin-dashboard.css">
<style>
:root{--sheet-blue:#d9e2f3;--sheet-grid:#a6a6a6;--sheet-text:#222}
.report-content{padding:24px 20px 34px}.report-wrap{max-width:1420px;margin:0 auto}
.report-sheet{background:#fff;border:1px solid #d0d7de;padding:26px 28px;box-shadow:0 2px 10px #0f172a0a}
.report-company{font-size:18px;font-weight:800;letter-spacing:.02em;color:#000;margin:0 0 5px;text-transform:uppercase}
.report-main-title{font-size:14px;font-weight:700;color:#000;margin:0}
.report-kpis{display:grid;grid-template-columns:repeat(6,max-content);align-items:center;gap:0;margin:22px 0 18px;border:1px solid var(--sheet-grid);width:max-content;max-width:100%}
.report-kpi{display:contents}.report-kpi-label,.report-kpi-value{padding:9px 13px;font-size:12px;font-weight:700;color:#000;border-right:1px solid var(--sheet-grid);white-space:nowrap}
.report-kpi-label{background:#f2f2f2;text-transform:uppercase}.report-kpi-value{font-size:14px;min-width:58px;text-align:center}.report-kpi:last-child .report-kpi-value{border-right:0}
.report-table{width:100%;border-collapse:collapse;table-layout:fixed}.report-table th{background:var(--sheet-blue);color:#000;font-size:11px;font-weight:700;text-align:left;padding:9px 8px;border:1px solid var(--sheet-grid);white-space:normal}
.report-table td{font-size:11px;color:var(--sheet-text);padding:8px;border:1px solid var(--sheet-grid);vertical-align:middle;overflow-wrap:anywhere}.report-table tbody tr:nth-child(even){background:#f8f9fb}
.report-table .date-col{width:13%}.report-table .sr-col{width:14%}.report-table .issue-col{width:23%}.report-table .category-col{width:13%}.report-table .requester-col{width:15%}.report-table .status-col{width:11%}.report-table .assigned-col{width:15%}
.report-footer{margin-top:18px;padding-top:9px;font-size:11px;color:#000;display:flex;justify-content:flex-start;gap:30px;flex-wrap:wrap}
.report-filters{background:#fff;border:1px solid #dce3ec;border-radius:6px;padding:14px;margin-bottom:14px}.report-actions{display:flex;gap:8px;flex-wrap:wrap}
@media(max-width:760px){.report-content{padding:14px 9px}.report-sheet{padding:16px 12px}.report-kpis{width:100%;grid-template-columns:repeat(3,1fr)}.report-kpi-label,.report-kpi-value{white-space:normal;text-align:center;padding:8px 5px}.report-table{min-width:900px}.report-company{font-size:16px}}
@media print{body{background:#fff!important}.sidebar,.topbar,.header,.no-print{display:none!important}.app-shell,.main-area{display:block!important;width:100%!important;margin:0!important;padding:0!important}.report-content{padding:0!important}.report-wrap{max-width:none}.report-sheet{border:0;box-shadow:none;padding:0}.report-table th{background:var(--sheet-blue)!important;print-color-adjust:exact;-webkit-print-color-adjust:exact}.report-kpi-label{background:#f2f2f2!important;print-color-adjust:exact;-webkit-print-color-adjust:exact}.report-table th,.report-table td{padding:6px}@page{size:A4 landscape;margin:10mm}}
</style>
</head>
<body>
<?php
$layoutRole = 'user';
$currentPage = 'monthly-report';
$roleLabel = 'MIS USER';
$portalLabel = 'User Portal';
?>
<div class="app-shell">
<?php require __DIR__ . '/../includes/sidebar.php'; ?>
<main class="main-area">
<?php require __DIR__ . '/../includes/header.php'; ?>
<section class="report-content">
<div class="report-wrap">
  <form class="report-filters no-print" method="get">
    <div class="row g-2 align-items-end">
      <div class="col-lg-5 col-md-5"><label class="form-label small fw-bold">Company</label><select class="form-select form-select-sm" name="company"><option value="">All Companies</option><?php foreach($companies as $company): ?><option value="<?= h($company['company_id']) ?>" <?= $selectedCompany !== '' && (string)$company['company_id'] === $selectedCompany ? 'selected' : '' ?>><?= h($company['company_name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-lg-3 col-md-3"><label class="form-label small fw-bold">Month</label><select class="form-select form-select-sm" name="month"><?php for($m=1;$m<=12;$m++): ?><option value="<?= $m ?>" <?= $month === $m ? 'selected' : '' ?>><?= h(date('F', mktime(0,0,0,$m,1))) ?></option><?php endfor; ?></select></div>
      <div class="col-lg-2 col-md-2"><label class="form-label small fw-bold">Year</label><select class="form-select form-select-sm" name="year"><?php for($y=(int)date('Y');$y>=2020;$y--): ?><option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></div>
      <div class="col-lg-2 col-md-2"><button class="btn btn-primary btn-sm w-100"><i class="bi bi-filter me-1"></i>Generate</button></div>
    </div>
  </form>
  <article class="report-sheet">
    <header class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
      <div>
        <h1 class="report-company"><?= h(strtoupper($companyLabel === 'All Companies' ? 'ALL COMPANIES' : $companyLabel)) ?></h1>
        <h2 class="report-main-title">MONTHLY MIS SERVICE REQUEST REPORT | <?= h(strtoupper($monthName)) ?></h2>
      </div>
      <div class="report-actions no-print">
        <a class="btn btn-success btn-sm" href="<?= h($excelUrl) ?>"><i class="bi bi-file-earmark-excel me-1"></i>Export Excel</a>
        <button class="btn btn-outline-primary btn-sm" type="button" onclick="window.print()"> <i class="bi bi-printer me-1"></i>Print / Save PDF</button>
      </div>
    </header>
    <div class="report-kpis">
      <div class="report-kpi"><div class="report-kpi-label">TOTAL REQUESTS</div><div class="report-kpi-value"><?= number_format($total) ?></div></div>
      <div class="report-kpi"><div class="report-kpi-label">COMPLETED</div><div class="report-kpi-value"><?= number_format($completedCount) ?></div></div>
      <div class="report-kpi"><div class="report-kpi-label">PENDING / ACTIVE</div><div class="report-kpi-value"><?= number_format($pendingActiveCount) ?></div></div>
    </div>
    <div class="d-flex justify-content-between align-items-center mb-2"><h3 class="report-section-title">SERVICE REQUEST DETAILS</h3><span class="small text-secondary"><?= number_format($total) ?> record(s)</span></div>
    <div class="table-responsive">
      <table class="report-table">
        <thead><tr><th class="date-col">Date Requested</th><th class="sr-col">Service Report No.</th><th class="issue-col">Request / Issue</th><th class="category-col">Category</th><th class="requester-col">Requested By</th><th class="status-col">Status</th><th class="assigned-col">Assigned To</th></tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="7" class="text-center py-4 text-secondary">No service requests found for the selected company and month.</td></tr><?php else: foreach($rows as $row): ?><tr>
          <td><?= $row['requested_date'] ? h(date('Y-m-d', strtotime($row['requested_date']))) : '—' ?></td>
          <td><?= h($row['report_no'] ?: $row['task_id']) ?></td>
          <td><?= h($row['request_title'] ?: '—') ?></td>
          <td><?= h($row['category'] ?: '—') ?></td>
          <td><?= h($row['requested_by'] ?: '—') ?></td>
          <td><span class="report-status"><?= h($row['task_status'] ?: '—') ?></span></td>
          <td><?= h($row['assigned_name'] ?: 'Unassigned') ?></td>
        </tr><?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <footer class="report-footer"><span>Prepared by: MIS Department</span><span>Report period: <?= h($periodStartLabel . '–' . $periodEndLabel . ' ' . $monthName) ?></span></footer>
  </article>
</div>
</section>
</main>
</div>
</body>
</html>
