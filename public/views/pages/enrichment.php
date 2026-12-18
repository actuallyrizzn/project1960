<?php
declare(strict_types=1);

/** @var array<string, mixed> $stats */
/** @var list<array<string, mixed>> $activity_log */
/** @var list<array<string, mixed>> $cards */
$stats = $stats ?? [];
$activity_log = $activity_log ?? [];
$cards = $cards ?? [];
$e = static fn (mixed $v): string => \Project1960\View::e($v);

$formatTs = static function (string $ts): string {
    $ts = str_replace('T', ' ', $ts);

    return strlen($ts) >= 19 ? substr($ts, 0, 19) : $ts;
};
?>
<?php
$kpis = [
    ['label' => 'Total Cases', 'value' => $stats['total_cases'] ?? 0, 'tone' => 'plain'],
    ['label' => 'Mentions 18 USC 1960', 'value' => $stats['mentions_1960'] ?? 0, 'tone' => 'gold'],
    ['label' => 'Mentions Cryptocurrency', 'value' => $stats['mentions_crypto'] ?? 0, 'tone' => 'tan'],
    ['label' => 'Verified 1960 Violations', 'value' => $stats['verified_yes'] ?? 0, 'tone' => 'ink'],
];
?>
<?= $this->render('partials/page_hero', [
    'issueNo' => 'Pipeline',
    'issueMeta' => 'AI extraction + CourtListener',
    'heading' => 'Data Enrichment Progress',
    'dek' => 'Progress of AI-powered extraction for verified 18 U.S.C. § 1960 cases, plus the CourtListener pipeline (match, document ingest, OCR, people extract). The activity feed below covers every stage — not enrichment alone.',
    'crumbs' => [['label' => 'Dashboard', 'href' => '/'], ['label' => 'Enrichment']],
]) ?>

<div class="container page-body">
<section class="row g-3 g-lg-4 mb-4 kpi-row" aria-label="Enrichment totals">
    <?php foreach ($kpis as $kpi): ?>
        <div class="col-6 col-lg-3">
            <div class="kpi kpi--<?= $e($kpi['tone']) ?> h-100">
                <p class="kpi-label"><?= $e($kpi['label']) ?></p>
                <p class="kpi-value"><?= $e($kpi['value']) ?></p>
            </div>
        </div>
    <?php endforeach; ?>
</section>

<div class="row mb-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h2><i class="bi bi-table me-2" aria-hidden="true"></i>Enrichment Tables Progress</h2>
            </div>
            <div class="card-body">
                <div class="row g-3 g-lg-4">
                    <?php foreach ($cards as $card): ?>
                        <div class="col-md-6 col-lg-4">
                            <div class="card progress-card h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <h3 class="card-title mb-0">
                                            <i class="bi <?= $e($card['icon'] ?? '') ?> me-2" aria-hidden="true"></i>
                                            <?= $e($card['label'] ?? '') ?>
                                        </h3>
                                        <span class="badge <?= $e($card['badge'] ?? 'bg-secondary') ?>"><?= $e($card['count'] ?? 0) ?></span>
                                    </div>
                                    <p class="card-text small text-muted"><?= $e($card['blurb'] ?? '') ?></p>
                                    <div class="progress" role="progressbar" aria-label="<?= $e($card['label'] ?? '') ?> progress" aria-valuenow="<?= $e($card['percent'] ?? 0) ?>" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-bar <?= $e($card['bar'] ?? 'bg-primary') ?>"
                                             style="width: <?= $e($card['percent'] ?? 0) ?>%"></div>
                                    </div>
                                    <small class="progress-note"><?= $e($card['percent'] ?? 0) ?>% complete</small>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h2><i class="bi bi-clipboard-data me-2" aria-hidden="true"></i>Recent Pipeline Activity</h2>
                <small class="card-header-note">CourtListener match / ingest / OCR / extract plus Venice enrichment — click a Case ID for details</small>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 activity-table">
                        <thead>
                            <tr>
                                <th scope="col">Timestamp (UTC)</th>
                                <th scope="col">Case ID</th>
                                <th scope="col">Stage</th>
                                <th scope="col">Status</th>
                                <th scope="col">Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($activity_log === []): ?>
                                <tr><td colspan="5" class="text-center text-muted py-3">No recent activity.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($activity_log as $log): ?>
                                <?php
                                $status = (string) ($log['status'] ?? '');
                                $badge = match ($status) {
                                    'success' => 'bg-success',
                                    'weak_accept' => 'bg-warning text-dark',
                                    'skipped' => 'bg-secondary',
                                    default => 'bg-danger',
                                };
                                $label = match ($status) {
                                    'success' => 'Success',
                                    'weak_accept' => 'Weak accept',
                                    'skipped' => 'Skipped',
                                    default => 'Error',
                                };
                                $caseId = (string) ($log['case_id'] ?? '');
                                $stage = (string) ($log['table_name'] ?? '');
                                ?>
                                <tr>
                                    <td class="text-nowrap"><?= $e($formatTs((string) ($log['timestamp'] ?? ''))) ?></td>
                                    <td class="font-monospace small">
                                        <?php if ($caseId !== ''): ?>
                                            <a href="/case.php?id=<?= $e(rawurlencode($caseId)) ?>" class="text-primary fw-bold text-decoration-none">
                                                <?= $e($caseId) ?>
                                                <i class="bi bi-box-arrow-up-right ms-1 opacity-75"></i>
                                            </a>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-secondary"><?= $e($stage) ?></span></td>
                                    <td><span class="badge <?= $e($badge) ?>"><?= $e($label) ?></span></td>
                                    <td class="small"><?= $e($log['notes'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
</div>
