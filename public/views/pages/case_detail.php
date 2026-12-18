<?php
declare(strict_types=1);

/** @var array<string, mixed> $case */
/** @var array<string, mixed> $enrichment */
$case = $case ?? [];
$enrichment = $enrichment ?? [];
$e = static fn (mixed $v): string => \Project1960\View::e($v);
$meta = $enrichment['metadata'] ?? null;
?>
<?php
$heroTags = '';
if (!empty($case['mentions_1960'])) {
    $heroTags .= '<span class="badge bg-primary">Mentions 1960</span>';
}
if (!empty($case['mentions_crypto'])) {
    $heroTags .= '<span class="badge bg-success">Crypto</span>';
}
if (isset($case['verified_1960']) && (string) $case['verified_1960'] === '1') {
    $heroTags .= '<span class="badge bg-info">Verified 1960</span>';
}
$heroActions = '<a href="/cases" class="btn btn-hero-ghost btn-sm">&larr; Back to cases</a>';
if (!empty($case['url'])) {
    $heroActions .= '<a class="btn btn-primary btn-sm" href="' . $e($case['url']) . '" target="_blank" rel="noopener">Press release</a>';
}
?>
<?= $this->render('partials/page_hero', [
    'issueNo' => 'Case file',
    'issueMeta' => \Project1960\View::humanDate($case['date'] ?? null),
    'heading' => (string) ($case['title'] ?? 'Case'),
    'variant' => 'case',
    'tagsHtml' => $heroTags,
    'crumbs' => [['label' => 'Cases', 'href' => '/cases'], ['label' => 'Case file']],
    'actionsHtml' => $heroActions,
]) ?>

<div class="container page-body">
<?php if (!empty($case['teaser'])): ?>
    <?php
    $teaserPlain = html_entity_decode(strip_tags((string) $case['teaser']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $teaserPlain = trim(preg_replace('/\s+/u', ' ', $teaserPlain) ?? '');
    ?>
    <?php if ($teaserPlain !== ''): ?>
        <div class="recap-box mb-4">
            <p class="recap-tag">Summary</p>
            <p class="mb-0"><?= $e($teaserPlain) ?></p>
        </div>
    <?php endif; ?>
<?php endif; ?>

<section class="card mb-4" aria-labelledby="release-heading">
    <div class="card-header"><h2 id="release-heading">Press release</h2></div>
    <div class="card-body">
        <div class="press-release-body"><?= \Project1960\PressReleaseHtml::render(isset($case['body']) ? (string) $case['body'] : null) ?></div>
    </div>
</section>

<h2 class="section-title">Enrichment</h2>

<?php
$sections = [
    'metadata' => 'Case metadata',
    'participants' => 'Participants',
    'agencies' => 'Agencies',
    'charges' => 'Charges',
    'financial_actions' => 'Financial actions',
    'victims' => 'Victims',
    'quotes' => 'Quotes',
    'themes' => 'Themes',
];
foreach ($sections as $key => $label):
    $data = $enrichment[$key] ?? ($key === 'metadata' ? null : []);
    $isEmpty = $key === 'metadata' ? ($data === null) : ($data === [] || $data === null);
    ?>
    <div class="card enrich-card mb-3">
        <div class="card-header">
            <button class="btn btn-link section-toggle" type="button"
                    data-bs-toggle="collapse" data-bs-target="#section-<?= $e($key) ?>"
                    aria-controls="section-<?= $e($key) ?>"
                    aria-expanded="<?= $isEmpty ? 'false' : 'true' ?>">
                <?= $e($label) ?>
            </button>
        </div>
        <div id="section-<?= $e($key) ?>" class="collapse<?= $isEmpty ? '' : ' show' ?>">
            <div class="card-body">
                <?php if ($isEmpty): ?>
                    <p class="text-muted mb-0">No data.</p>
                <?php elseif ($key === 'metadata' && is_array($data)): ?>
                    <dl class="row mb-0 meta-list">
                        <?php foreach ($data as $mk => $mv): ?>
                            <?php if ($mk === 'case_id') {
                                continue;
                            } ?>
                            <dt class="col-sm-3"><?= $e((string) $mk) ?></dt>
                            <dd class="col-sm-9"><?= $e(is_scalar($mv) || $mv === null ? (string) $mv : json_encode($mv)) ?></dd>
                        <?php endforeach; ?>
                    </dl>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <?php foreach (array_keys($data[0] ?? []) as $col): ?>
                                        <?php if ($col === 'case_id') {
                                            continue;
                                        } ?>
                                        <th><?= $e((string) $col) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($data as $row): ?>
                                    <tr>
                                        <?php foreach ($row as $col => $val): ?>
                                            <?php if ($col === 'case_id') {
                                                continue;
                                            } ?>
                                            <td><?= $e(is_scalar($val) || $val === null ? (string) $val : json_encode($val)) ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<?php
$cl = $courtlistener ?? [
    'dockets' => [],
    'documents' => [],
    'people' => [],
    'charges' => [],
    'outcomes' => [],
];
$clEmpty = ($cl['dockets'] ?? []) === []
    && ($cl['documents'] ?? []) === []
    && ($cl['people'] ?? []) === [];
?>
<div class="card cl-panel mb-4" id="courtlistener-panel">
    <div class="card-header">
        <h2>CourtListener / RECAP</h2>
    </div>
    <div class="card-body">
        <?php if ($clEmpty): ?>
            <p class="text-muted mb-0">No linked CourtListener docket yet.</p>
        <?php else: ?>
            <h3 class="cl-subhead">Linked dockets</h3>
            <?php if (($cl['dockets'] ?? []) === []): ?>
                <p class="text-muted">None.</p>
            <?php else: ?>
                <ul class="list-unstyled cl-dockets">
                    <?php foreach ($cl['dockets'] as $d): ?>
                        <?php
                        $clId = (int) ($d['cl_docket_id'] ?? 0);
                        $clName = (string) ($d['cl_case_name'] ?? $d['case_name'] ?? '');
                        $clHref = $clId > 0
                            ? \Project1960\CourtListener\CourtListenerUrl::docket($clId, $clName !== '' ? $clName : null)
                            : '';
                        $label = trim((string) ($d['docket_number'] ?? $clName));
                        ?>
                        <li>
                            <?php if ($clHref !== ''): ?>
                                <a href="<?= $e($clHref) ?>" target="_blank" rel="noopener noreferrer">CL #<?= $e((string) $clId) ?></a>
                            <?php else: ?>
                                CL #<?= $e($d['cl_docket_id'] ?? '') ?>
                            <?php endif; ?>
                            <?php if ($label !== ''): ?>
                                <?= $e($label) ?>
                            <?php endif; ?>
                            <?php if (!empty($d['court_id'])): ?>
                                <span class="text-muted">(<?= $e($d['court_id']) ?>)</span>
                            <?php endif; ?>
                            <?php if (($d['match_method'] ?? '') === 'weak_accept'): ?>
                                <span class="badge text-bg-warning" title="Linked for document pull; fact-pattern review before trusting extracts">Weak match</span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <h3 class="cl-subhead">Documents</h3>
            <?php if (($cl['documents'] ?? []) === []): ?>
                <p class="text-muted">None ingested.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Entry</th><th>Description</th><th>OCR</th><th>Download</th></tr></thead>
                        <tbody>
                        <?php foreach ($cl['documents'] as $doc): ?>
                            <tr>
                                <td>
                                    <?php
                                    $entryNo = trim((string) ($doc['entry_number'] ?? ''));
                                    $docId = (int) ($doc['cl_document_id'] ?? 0);
                                    $noFile = $docId < 0 || trim((string) ($doc['filepath_or_url'] ?? '')) === '';
                                    if ($entryNo !== '') {
                                        echo $e('#' . $entryNo);
                                    } elseif ($docId < 0) {
                                        echo $e('entry');
                                    } else {
                                        echo $e((string) $docId);
                                    }
                                    if ($noFile): ?>
                                        <span class="badge text-bg-secondary" title="Docket-entry description only — no RECAP file on CourtListener">desc</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= $e($doc['description'] ?? '') ?></td>
                                <td><?= $e($doc['ocr_status'] ?? '') ?></td>
                                <td><?= $e($doc['download_status'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <h3 class="cl-subhead">Extracted people</h3>
            <?php if (($cl['people'] ?? []) === []): ?>
                <p class="text-muted mb-0">None yet.</p>
            <?php else: ?>
                <ul class="cl-people mb-0">
                    <?php foreach ($cl['people'] as $p): ?>
                        <li>
                            <?= $e($p['display_name'] ?? '') ?>
                            <span class="badge bg-secondary"><?= $e($p['role'] ?? '') ?></span>
                            <?php if (!empty($p['organization'])): ?>
                                — <?= $e($p['organization']) ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if (($cl['charges'] ?? []) !== []): ?>
                <h3 class="cl-subhead">CL charges</h3>
                <ul>
                    <?php foreach ($cl['charges'] as $ch): ?>
                        <li><?= $e($ch['charge_description'] ?? '') ?>
                            <?php if (!empty($ch['statute'])): ?>(<?= $e($ch['statute']) ?>)<?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
</div>
