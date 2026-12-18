<?php
declare(strict_types=1);

/**
 * C4 interior issue banner (dark ink-night title band) for public pages.
 *
 * Page templates render it with $this->render('partials/page_hero', [...]):
 *   issueNo    — short label in the amber issue cell (e.g. "§1960")
 *   issueMeta  — recap-yellow caption next to it
 *   heading    — page <h1> text
 *   dek        — optional plain-text subtitle
 *   crumbs     — optional list of ['label' => ..., 'href' => ...]; last item is "here"
 *   variant    — '' (Sharpie display title) or 'case' (long Technor title for case files)
 *   plate      — optional ['tag' => ..., 'mark' => ...] typographic art plate
 *   tagsHtml   — optional pre-escaped HTML (badges) shown under the title
 *   actionsHtml — optional pre-escaped HTML (buttons) shown at the bottom
 */
$e = static fn (mixed $v): string => \Project1960\View::e($v);
$issueNo = (string) ($issueNo ?? '§1960');
$issueMeta = (string) ($issueMeta ?? 'Project 1960');
$heading = (string) ($heading ?? 'Project 1960');
$dek = (string) ($dek ?? '');
$crumbs = $crumbs ?? [];
$variant = (string) ($variant ?? '');
$plate = $plate ?? null;
$tagsHtml = (string) ($tagsHtml ?? '');
$actionsHtml = (string) ($actionsHtml ?? '');
$gridClass = is_array($plate) ? 'page-hero-grid' : 'page-hero-grid no-art';
?>
<section class="page-hero<?= $variant !== '' ? ' page-hero--' . $e($variant) : '' ?>" aria-labelledby="page-title">
    <div class="container <?= $gridClass ?>">
        <div class="page-hero-copy">
            <p class="issue-box"><span class="issue-no"><?= $e($issueNo) ?></span><span class="issue-meta"><?= $e($issueMeta) ?></span></p>
            <h1 class="page-title" id="page-title"><?= $e($heading) ?></h1>
            <?php if ($tagsHtml !== ''): ?>
                <div class="hero-tags"><?= $tagsHtml ?></div>
            <?php endif; ?>
            <?php if ($dek !== ''): ?>
                <p class="page-dek"><?= $e($dek) ?></p>
            <?php endif; ?>
            <?php if ($crumbs !== []): ?>
                <nav aria-label="Breadcrumb">
                    <ol class="hero-crumbs">
                        <?php foreach ($crumbs as $i => $crumb): ?>
                            <?php if (!empty($crumb['href']) && $i < count($crumbs) - 1): ?>
                                <li><a href="<?= $e($crumb['href']) ?>"><?= $e($crumb['label'] ?? '') ?></a></li>
                            <?php else: ?>
                                <li class="here" aria-current="page"><?= $e($crumb['label'] ?? '') ?></li>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </ol>
                </nav>
            <?php endif; ?>
            <?php if ($actionsHtml !== ''): ?>
                <div class="page-actions"><?= $actionsHtml ?></div>
            <?php endif; ?>
        </div>
        <?php if (is_array($plate)): ?>
            <div class="page-hero-art" aria-hidden="true">
                <div class="hero-plate">
                    <span class="plate-tag"><?= $e($plate['tag'] ?? '18 U.S.C.') ?></span>
                    <span class="plate-mark"><?= $e($plate['mark'] ?? '§1960') ?></span>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
