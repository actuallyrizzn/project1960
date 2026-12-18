<?php
declare(strict_types=1);

/** @var array<string, mixed> $stats */
$stats = $stats ?? [
    'total_cases' => 0,
    'mentions_1960' => 0,
    'mentions_crypto' => 0,
    'verified_yes' => 0,
    'verified_no' => 0,
    'unprocessed_1960' => 0,
    'enrichment' => [],
];
$e = static fn (mixed $v): string => \Project1960\View::e($v);

$kpis = [
    ['label' => 'Total Cases', 'value' => $stats['total_cases'], 'tone' => 'plain'],
    ['label' => 'Verified 1960', 'value' => $stats['verified_yes'], 'tone' => 'gold'],
    ['label' => 'Not 1960', 'value' => $stats['verified_no'], 'tone' => 'tan'],
    ['label' => 'Unprocessed 1960', 'value' => $stats['unprocessed_1960'], 'tone' => 'ink'],
];
?>
<?= $this->render('partials/page_hero', [
    'issueNo' => '§1960',
    'issueMeta' => 'DOJ press-release docket',
    'heading' => 'Project 1960 Dashboard',
    'dek' => 'Explore and analyze Department of Justice press releases for 18 USC 1960 violations',
    'plate' => ['tag' => '18 U.S.C.', 'mark' => '§1960'],
    'actionsHtml' => '<a class="btn btn-primary" href="/cases">Browse cases</a>'
        . '<a class="btn btn-hero-ghost" href="/patterns">Network patterns</a>',
]) ?>

<div class="container page-body">
    <section class="row g-3 g-lg-4 mb-4 kpi-row" aria-label="Case totals">
        <?php foreach ($kpis as $kpi): ?>
            <div class="col-6 col-lg-3">
                <div class="kpi kpi--<?= $e($kpi['tone']) ?> h-100">
                    <p class="kpi-label"><?= $e($kpi['label']) ?></p>
                    <p class="kpi-value"><?= $e($kpi['value']) ?></p>
                </div>
            </div>
        <?php endforeach; ?>
    </section>

    <div class="row g-3 g-lg-4 mb-4">
        <div class="col-md-6">
            <section class="card h-100" aria-labelledby="mentions-heading">
                <div class="card-header"><h2 id="mentions-heading">Mentions Analysis</h2></div>
                <div class="card-body">
                    <div class="row g-3 stat-pairs">
                        <div class="col-6">
                            <p class="stat-pair-value"><?= $e($stats['mentions_1960']) ?></p>
                            <p class="stat-pair-label">Mention 18 USC 1960</p>
                        </div>
                        <div class="col-6">
                            <p class="stat-pair-value"><?= $e($stats['mentions_crypto']) ?></p>
                            <p class="stat-pair-label">Mention Cryptocurrency</p>
                        </div>
                    </div>
                </div>
            </section>
        </div>
        <div class="col-md-6">
            <section class="card h-100" aria-labelledby="enrichment-heading">
                <div class="card-header"><h2 id="enrichment-heading">Enrichment Progress</h2></div>
                <div class="card-body">
                    <ul class="tally-list">
                        <?php foreach (($stats['enrichment'] ?? []) as $table => $count): ?>
                            <li>
                                <span><?= $e($table) ?></span>
                                <strong><?= $e($count) ?></strong>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </section>
        </div>
    </div>
</div>
