<?php
declare(strict_types=1);

/** @var string $q */
/** @var list<array<string, mixed>> $results */
/** @var list<array<string, mixed>> $multi */
$q = $q ?? '';
$results = $results ?? [];
$multi = $multi ?? [];
$e = static fn (mixed $v): string => \Project1960\View::e($v);
?>
<?= $this->render('partials/page_hero', [
    'issueNo' => 'Network',
    'issueMeta' => 'People across §1960 cases',
    'heading' => 'Person / network patterns',
    'dek' => 'Search a person linked across §1960 cases, or browse multi-case names.',
    'crumbs' => [['label' => 'Dashboard', 'href' => '/'], ['label' => 'Patterns']],
]) ?>

<div class="container page-body">
<section class="card filter-bar mb-4" aria-labelledby="pattern-search-heading">
    <div class="card-header"><h2 id="pattern-search-heading">Search the network</h2></div>
    <div class="card-body">
        <form class="row g-3" method="get" action="/patterns">
            <div class="col-12 col-md-8">
                <label for="pattern-q" class="form-label">Person name</label>
                <input type="search" class="form-control" id="pattern-q" name="q" value="<?= $e($q) ?>"
                       placeholder="Person name (e.g. counsel or defendant)">
            </div>
            <div class="col-12 col-md-4 filter-actions align-self-end">
                <button type="submit" class="btn btn-primary">Search</button>
            </div>
        </form>
    </div>
</section>

<?php if ($q !== ''): ?>
<section class="card mb-4" aria-labelledby="pattern-results-heading">
    <div class="card-header"><h2 id="pattern-results-heading">Results for “<?= $e($q) ?>”</h2></div>
    <div class="card-body">
    <?php if ($results === []): ?>
        <p class="text-muted mb-0">No linked cases.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm">
                <thead><tr><th>Person</th><th>Role</th><th>Case</th></tr></thead>
                <tbody>
                <?php foreach ($results as $row): ?>
                    <tr>
                        <td><?= $e($row['display_name'] ?? '') ?></td>
                        <td><?= $e($row['role'] ?? '') ?></td>
                        <td><a href="/case/<?= $e(rawurlencode((string) ($row['case_id'] ?? ''))) ?>"><?= $e($row['case_id'] ?? '') ?></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<section class="card" aria-labelledby="pattern-multi-heading">
    <div class="card-header"><h2 id="pattern-multi-heading">People in multiple cases</h2></div>
    <div class="card-body">
<?php if ($multi === []): ?>
    <p class="text-muted mb-0">No multi-case links yet.</p>
<?php else: ?>
    <div class="table-responsive">
        <table class="table table-sm">
            <thead><tr><th>Name</th><th>Role</th><th># cases</th><th>Cases</th></tr></thead>
            <tbody>
            <?php foreach ($multi as $row): ?>
                <tr>
                    <td><?= $e($row['display_name'] ?? '') ?></td>
                    <td><?= $e($row['role'] ?? '') ?></td>
                    <td class="num"><?= $e($row['case_count'] ?? '') ?></td>
                    <td>
                        <?php foreach (($row['case_ids'] ?? []) as $cid): ?>
                            <a class="me-1" href="/case/<?= $e(rawurlencode((string) $cid)) ?>"><?= $e($cid) ?></a>
                        <?php endforeach; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
    </div>
</section>
</div>
