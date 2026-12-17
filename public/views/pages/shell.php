<?php
declare(strict_types=1);
/** @var string $heading */
/** @var string $blurb */
$heading = $heading ?? 'Page';
$blurb = $blurb ?? '';
?>
<?= $this->render('partials/page_hero', [
    'issueNo' => '§1960',
    'issueMeta' => 'Project 1960',
    'heading' => $heading,
    'dek' => $blurb,
]) ?>
